<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\Dian\CompanyConfig;
use App\Services\Dian\DianApiClient;
use App\Services\Dian\ReceivedDocumentImporter;
use App\Services\Dian\ReceivedDocumentXmlReader;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Trae de la DIAN las facturas que nos emitieron, en segundo plano.
 *
 * ---------------------------------------------------------------------
 * POR QUÉ UN JOB Y NO UNA LLAMADA DESDE LA PANTALLA
 * ---------------------------------------------------------------------
 *
 * El proveedor consulta la DIAN una vez por documento, así que un mes entero
 * tarda minutos. Hacerlo en la petición de Livewire significa que el usuario
 * mira una pantalla congelada y que cualquier proxy con límite de tiempo la
 * corta a medias.
 *
 * Y hay una razón de peso más, que es la trampa de este API:
 *
 *   **Cada consulta del job AVANZA el proceso.** Su manual lo dice: procesa
 *   5 documentos por llamada, y sin polling el job no progresa.
 *
 * O sea que alguien tiene que seguir preguntando hasta el final. Si eso lo
 * hiciera el navegador, cerrar la pestaña dejaría la extracción congelada a
 * mitad —y el usuario no tendría forma de saberlo—. Aquí el polling lo hace
 * el servidor y termina pase lo que pase en la pantalla.
 *
 * El avance se publica en caché para que la pantalla lo muestre sin tener
 * que hablar con el proveedor.
 */
class ExtraerDocumentosDian implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Sin reintentos.
     *
     * Reintentar una extracción no es gratis: vuelve a recorrer la DIAN
     * entera y el enlace de autenticación que pegó el usuario caduca. Si
     * falla, es mejor que lo vuelva a lanzar una persona con un enlace
     * fresco que que el worker lo repita tres veces contra un token muerto.
     */
    public int $tries = 1;

    /** Una extracción grande tarda; por encima de esto algo se colgó. */
    public int $timeout = 1800;

    /** Una extracción a la vez por empresa: dos a la vez se pisan en la DIAN. */
    public int $uniqueFor = 1800;

    /** Tope de vueltas de polling. A 5 documentos por vuelta, cubre 2.000 documentos. */
    protected const MAX_VUELTAS = 400;

    public function __construct(
        public int $companyId,
        public string $urlDian,
        public string $desde,
        public string $hasta,
        public string $tipo = 'Received',
        public ?int $lanzadoPor = null,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->companyId;
    }

    /** La clave donde la pantalla lee el avance. */
    public static function claveDeAvance(int $companyId): string
    {
        return "dian.extraccion.{$companyId}";
    }

    /** @return array<string, mixed>|null */
    public static function avance(int $companyId): ?array
    {
        return Cache::get(self::claveDeAvance($companyId));
    }

    public function handle(ReceivedDocumentImporter $importador): void
    {
        $empresa = Company::find($this->companyId);

        if (! $empresa) {
            return;
        }

        $config = CompanyConfig::query()->where('company_id', $this->companyId)->first();

        if (! $config || ! $config->api_token) {
            $this->publicar('error', 'La empresa no tiene la facturación electrónica configurada.');

            return;
        }

        $cliente = new DianApiClient($config);

        $this->publicar('running', 'Pidiéndole a la DIAN la lista de documentos…');

        $inicio = $cliente->iniciarExtraccion($this->urlDian, $this->desde, $this->hasta, $this->tipo);

        if (! $inicio['ok'] || empty($inicio['data']['jobId'])) {
            // Su API responde 502 —no 422— a un cuerpo inválido, así que lo
            // más probable es el formato de las fechas o un enlace caducado.
            $this->publicar('error', $inicio['error']
                ?: 'No se pudo iniciar la extracción. Revisa el enlace de la DIAN y las fechas.');

            return;
        }

        $jobId = (string) $inicio['data']['jobId'];
        $documentos = $this->esperarElResultado($cliente, $jobId);

        if ($documentos === null) {
            return;   // ya publicó el motivo
        }

        $this->publicar('running', 'Guardando los documentos y completando su detalle…');

        $resumen = $importador->importar(
            $empresa, $documentos, $this->ambienteDe($config), new ReceivedDocumentXmlReader($config),
        );

        $this->publicar('done', $this->resumenLegible($resumen), $resumen);

        Log::info('Extracción DIAN terminada', [
            'company_id' => $this->companyId,
            'rango' => [$this->desde, $this->hasta],
            'resumen' => $resumen,
        ]);
    }

    /**
     * Pregunta por el job hasta que termine.
     *
     * Cada vuelta avanza 5 documentos del lado del proveedor, así que esto
     * no es «esperar»: es empujar el proceso.
     *
     * @return array<int, array<string, mixed>>|null
     */
    protected function esperarElResultado(DianApiClient $cliente, string $jobId): ?array
    {
        for ($vuelta = 0; $vuelta < self::MAX_VUELTAS; $vuelta++) {
            $estado = $cliente->consultarExtraccion($jobId);

            if (! $estado['ok']) {
                $this->publicar('error', $estado['error'] ?: 'Se perdió el avance de la extracción.');

                return null;
            }

            $datos = $estado['data'];
            $situacion = (string) ($datos['status'] ?? 'running');

            if ($situacion === 'error') {
                $this->publicar('error', (string) ($datos['message'] ?? 'La extracción falló en el proveedor.'));

                return null;
            }

            if ($situacion === 'done') {
                $documentos = $datos['data'] ?? [];

                return is_array($documentos) ? $documentos : [];
            }

            $this->publicar('running', sprintf(
                'Consultando la DIAN: %d de %d documentos…',
                (int) ($datos['processed'] ?? 0),
                (int) ($datos['total'] ?? 0),
            ), [
                'procesados' => (int) ($datos['processed'] ?? 0),
                'total' => (int) ($datos['total'] ?? 0),
            ]);

            // Su manual pide 3-5 s entre consultas. Menos no acelera nada
            // —el proveedor procesa 5 por llamada igual— y lo castiga.
            sleep(3);
        }

        $this->publicar('error', 'La extracción dio demasiadas vueltas sin terminar. Prueba con un rango más corto.');

        return null;
    }

    /**
     * El ambiente, en palabras.
     *
     * `dian_company_configs.environment` es un número (1 producción, 2
     * pruebas) porque así lo pide la DIAN. Guardarlo así también en los
     * documentos recibidos obligaría a recordar el código cada vez que
     * alguien mire por qué una consulta no encuentra nada —y esa es
     * justamente la primera pregunta cuando un CUFE «no existe»—.
     */
    protected function ambienteDe(CompanyConfig $config): string
    {
        return (int) $config->environment === CompanyConfig::ENV_TEST
            ? 'habilitacion'
            : 'production';
    }

    public function failed(\Throwable $e): void
    {
        $this->publicar('error', 'La extracción falló: '.$e->getMessage());
    }

    /** @param  array<string, mixed>  $extra */
    protected function publicar(string $estado, string $mensaje, array $extra = []): void
    {
        Cache::put(self::claveDeAvance($this->companyId), array_merge([
            'estado' => $estado,
            'mensaje' => $mensaje,
            'actualizado' => now()->toDateTimeString(),
            'lanzado_por' => $this->lanzadoPor,
        ], $extra), now()->addHours(2));
    }

    /** @param  array{guardados:int, repetidos:int, ajenos:int, invalidos:int, completados:int, sin_detalle:int}  $r */
    protected function resumenLegible(array $r): string
    {
        $partes = [$r['guardados'].' documento(s) nuevo(s)'];

        if ($r['repetidos'] > 0) {
            $partes[] = $r['repetidos'].' que ya estaban';
        }

        if ($r['ajenos'] > 0) {
            $partes[] = $r['ajenos'].' de otra empresa (descartados)';
        }

        if ($r['invalidos'] > 0) {
            $partes[] = $r['invalidos'].' sin CUFE (descartados)';
        }

        if ($r['completados'] > 0) {
            $partes[] = $r['completados'].' completado(s) con su detalle';
        }

        if ($r['sin_detalle'] > 0) {
            $partes[] = '⚠️ '.$r['sin_detalle'].' SIN valores ni renglones: la DIAN no entregó el detalle. '
                .'Vuelve a extraer el mismo rango para completarlos';
        }

        return implode(' · ', $partes);
    }
}
