<?php

namespace App\Services\Dian;

use App\Models\Dian\CompanyConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP para apidian.emprenddi.com (UBL 2.1, DIAN Colombia).
 *
 * Cada empresa tiene su propio api_token (lo entrega Tecmax al activar la empresa
 * en su panel) y se persiste en dian_company_configs. El api_url default es
 * https://apidian.emprenddi.com pero se puede sobreescribir por empresa
 * (útil para staging).
 *
 * Todos los métodos retornan ['ok' => bool, 'data' => array, 'status' => int,
 *   'error' => ?string] — nunca lanzan excepciones para que la UI pueda mostrar
 * el error de DIAN sin que se rompa la página.
 */
class DianApiClient
{
    public function __construct(
        protected CompanyConfig $config,
    ) {}

    /**
     * Tab 1 — Datos de la empresa.
     * Registra/actualiza la empresa contra el API. La URL incluye NIT y DV en path.
     *
     * No lleva token propio: el token per-empresa NACE de esta llamada y se
     * persiste para todos los demás endpoints (Software, Certificado,
     * Resoluciones, Pruebas). Por eso mismo apidian protege esta ruta con una
     * llave de ADMINISTRACIÓN de la instancia, en el header `X-Admin-Token`:
     * si no, cualquiera podría dar de alta empresas en el API.
     *
     * Antes la ruta era abierta y aquí no se mandaba nada. El proveedor la
     * cerró y el registro empezó a responder 403 con un mensaje que hablaba
     * de un header que este código nunca había enviado.
     *
     * @param  string  $document  NIT sin DV ni separadores
     * @param  string|int  $dv  Dígito de verificación
     */
    public function registerCompany(string $document, string|int $dv, array $payload): array
    {
        if (! $this->adminToken()) {
            // Se corta antes de llamar: el 403 del proveedor habla de un
            // header, no de lo que al operador le falta hacer, y quien lee
            // ese mensaje en pantalla se queda sin saber qué tocar.
            return [
                'ok' => false,
                'status' => 0,
                'data' => [],
                'error' => 'Falta la llave de administración de apidian. Configura '
                    .'DIAN_ADMIN_TOKEN en el .env del servidor (la entrega el proveedor '
                    .'del API) y reinicia la aplicación. Sin ella, el API no deja '
                    .'registrar empresas nuevas.',
            ];
        }

        return $this->request(
            'post',
            "/api/ubl2.1/config/{$document}/{$dv}",
            $payload,
            authenticated: false,
            adminToken: true,
        );
    }

    /**
     * La llave de administración de la instancia de apidian.
     *
     * Vive en el entorno y no en `dian_company_configs` a propósito: es de la
     * instalación, no de cada empresa. Guardarla por empresa significaría
     * copiarla en cada fila y enseñársela, en la pantalla de configuración, a
     * un administrador que no tiene por qué ver la llave con la que se dan de
     * alta todas las demás.
     */
    protected function adminToken(): ?string
    {
        $token = trim((string) config('services.dian.admin_token'));

        return $token !== '' ? $token : null;
    }

    /**
     * Tab 2 — Software DIAN (id + pin entregados por DIAN al habilitar).
     */
    public function saveSoftware(array $payload): array
    {
        return $this->request('put', '/api/ubl2.1/config/software', $payload);
    }

    /**
     * Software de nomina electronica. Es OTRO software ante la DIAN, con su
     * propio id y pin, aunque la empresa ya tenga configurado el de
     * facturacion.
     */
    public function saveSoftwarePayroll(string $idPayroll, string|int $pinPayroll): array
    {
        return $this->request('put', '/api/ubl2.1/config/softwarepayroll', [
            'idpayroll' => $idPayroll,
            'pinpayroll' => (int) $pinPayroll,
        ]);
    }

    /**
     * Tab 3 — Certificado .p12 (base64-encoded).
     */
    public function uploadCertificate(array $payload): array
    {
        return $this->request('put', '/api/ubl2.1/config/certificate', $payload);
    }

    /**
     * Tab 4 — Resolución de numeración DIAN.
     */
    public function saveResolution(array $payload): array
    {
        return $this->request('put', '/api/ubl2.1/config/resolution', $payload);
    }

    /**
     * Tab 4 — Consulta rangos de numeración existentes en DIAN.
     */
    public function getNumberRanges(array $payload = []): array
    {
        return $this->request('post', '/api/ubl2.1/numbering-range', $payload);
    }

    /**
     * Envía una factura electrónica real (no de prueba) a DIAN vía apidian.
     * Endpoint /api/ubl2.1/invoice — devuelve CUFE + ResponseDian con el
     * resultado de la validación de DIAN.
     *
     * @param  array  $payload  construido por SaleInvoiceUblBuilder
     */
    public function sendInvoice(array $payload): array
    {
        return $this->request('post', '/api/ubl2.1/invoice', $payload);
    }

    /**
     * Envía una Nota Crédito a DIAN. Endpoint distinto al de invoice.
     */
    public function sendCreditNote(array $payload): array
    {
        return $this->request('post', '/api/ubl2.1/credit-note', $payload);
    }

    /**
     * Envía una Nota Débito a DIAN.
     */
    public function sendDebitNote(array $payload): array
    {
        return $this->request('post', '/api/ubl2.1/debit-note', $payload);
    }

    /** Envía un documento soporte en adquisiciones a no obligados a facturar. */
    public function sendSupportDocument(array $payload): array
    {
        return $this->request('post', '/api/ubl2.1/support-document', $payload);
    }

    /** Envía una nota de ajuste a un documento soporte. */
    public function sendSupportDocumentNote(array $payload): array
    {
        return $this->request('post', '/api/ubl2.1/sd-credit-note', $payload);
    }

    /** Software del documento soporte. Ver SupportDocumentActivator: las URL no son opcionales. */
    public function saveSupportDocumentSoftware(array $payload): array
    {
        return $this->request('put', '/api/ubl2.1/config/softwaresupportdocument', $payload);
    }

    /** Ambiente del documento soporte, sin tocar los demás. */
    public function setSupportDocumentEnvironment(int $environment): array
    {
        return $this->request('put', '/api/ubl2.1/config/environment', [
            'support_document_type_environment_id' => $environment,
        ]);
    }

    /**
     * Trae el catalogo maestro de apidian: municipios, tipos de contrato,
     * tipos de trabajador, deducciones de ley y demas.
     *
     * Es lectura: sirve para confirmar los ids que van en los payloads en vez
     * de adivinarlos. La ruta se puede cambiar porque no todas las
     * instalaciones la exponen en el mismo sitio.
     */
    public function masterDatabase(string $endpoint = '/reports/master/database'): array
    {
        return $this->request('post', $endpoint, []);
    }

    /**
     * Envia una nomina electronica individual.
     *
     * En habilitacion el endpoint lleva el testSetId al final, igual que las
     * facturas: /api/ubl2.1/payroll/{testSetId}. En produccion va sin el.
     */
    public function sendPayroll(array $payload, ?string $testSetId = null): array
    {
        $ruta = '/api/ubl2.1/payroll'.($testSetId ? '/'.$testSetId : '');

        return $this->request('post', $ruta, $payload);
    }

    /**
     * Nota de ajuste de nomina: reemplaza un documento ya enviado.
     *
     * El payload es el mismo de la nomina pero con novelty.novelty = true y el
     * CUNE del documento que se corrige en novelty.uuidnov.
     */
    public function sendPayrollReplacementNote(array $payload, ?string $testSetId = null): array
    {
        $ruta = '/api/ubl2.1/payroll-adjust-note'.($testSetId ? '/'.$testSetId : '');

        return $this->request('post', $ruta, $payload);
    }

    /**
     * Nota de ajuste de nomina: elimina un documento ya enviado.
     */
    public function sendPayrollDeletionNote(array $payload, ?string $testSetId = null): array
    {
        $ruta = '/api/ubl2.1/payroll-delete-note'.($testSetId ? '/'.$testSetId : '');

        return $this->request('post', $ruta, $payload);
    }

    /**
     * Consulta el estado de un documento ya emitido, por CUFE/UUID.
     *
     * OJO: la respuesta trae GetStatusZipResponse (no SendBillSyncResponse) y
     * un `success: true` solo dice que la consulta corrió — el estado real ante
     * DIAN lo mandan IsValid y StatusCode dentro de ResponseDian.
     *
     * @param  string  $uuidCufe  CUFE del documento (campo cufe / uuid_dian)
     */
    public function checkDocumentStatus(string $uuidCufe, array $options = []): array
    {
        return $this->request('post', "/api/ubl2.1/status/document/{$uuidCufe}", [
            'sendmail' => (bool) ($options['sendmail'] ?? false),
            'is_payroll' => (bool) ($options['is_payroll'] ?? false),
            'is_eqdoc' => (bool) ($options['is_eqdoc'] ?? false),
        ]);
    }

    /**
     * Reenvía el PDF + XML de un documento emitido a un correo alternativo.
     * No aplica para nómina.
     */
    public function sendDocumentEmail(array $payload): array
    {
        return $this->request('post', '/api/ubl2.1/send-email', $payload);
    }

    /**
     * Tab 5 — Cambiar entre Pruebas (2) y Producción (1).
     * El API requiere los 3 IDs de ambiente (factura, nómina, equivalentes).
     *
     * El de nomina va aparte porque su habilitacion es un tramite propio: una
     * empresa que ya factura en produccion puede estar todavia enviando su set
     * de pruebas de nomina. Igualar los tres dejaba la nomina en produccion y
     * la DIAN rechazaba el set entero con la regla NIE023, que valida
     * justamente ese atributo.
     *
     * @param  int|null  $payrollEnvironment  Ambiente de nomina. Si va null se
     *                                        usa el mismo de facturacion.
     */
    public function changeEnvironment(int $environment, ?int $payrollEnvironment = null): array
    {
        return $this->request('put', '/api/ubl2.1/config/environment', [
            'type_environment_id' => $environment,
            'payroll_type_environment_id' => $payrollEnvironment ?? $environment,
            'eqdocs_type_environment_id' => $environment,
            // Los eventos RADIAN tienen su propio ambiente y nacen en
            // habilitación. Sin mandarlo, la empresa factura en producción
            // pero sus eventos buscan la factura en el ambiente de pruebas y
            // vuelven con «Xml con CUFE … no encontrado».
            'event_type_environment_id' => $environment,
        ]);
    }

    /**
     * Tab 5 — Envía una factura del set de pruebas DIAN para habilitar producción.
     */
    public function sendTestInvoice(array $payload, string $testSetId): array
    {
        return $this->request('post', "/api/ubl2.1/invoice/{$testSetId}", $payload);
    }

    /**
     * Descarga un archivo ya generado de un documento emitido (PDF, XML o ZIP).
     *
     * El mismo endpoint sirve los tres formatos: lo que decide cuál es el
     * nombre del archivo, no un parámetro. `DianDocumentDownloader` arma ese
     * nombre.
     *
     * Ojo con dos cosas del API:
     *  - Cuando el archivo existe, la respuesta es el binario, no JSON. Parsearlo
     *    como JSON devuelve null y parece un error que no es.
     *  - Cuando NO existe, responde 200 igual, con un JSON `success: false`. El
     *    código HTTP no sirve para saber si salió bien.
     *
     * @return array{ok: bool, contents: ?string, error: ?string}
     */
    public function downloadFile(string $nit, string $filename): array
    {
        try {
            $response = $this->client()->get("/api/ubl2.1/download/{$nit}/{$filename}");

            $cuerpo = $response->body();

            if (! $response->successful()) {
                return [
                    'ok' => false,
                    'contents' => null,
                    'error' => "El proveedor respondió HTTP {$response->status()}.",
                ];
            }

            // Un JSON con success:false es «no lo encontré» disfrazado de 200.
            $comoJson = json_decode($cuerpo, true);

            if (is_array($comoJson) && ($comoJson['success'] ?? null) === false) {
                return [
                    'ok' => false,
                    'contents' => null,
                    'error' => $comoJson['message'] ?? 'El proveedor no encontró el archivo.',
                ];
            }

            if ($cuerpo === '') {
                return ['ok' => false, 'contents' => null, 'error' => 'El proveedor devolvió un archivo vacío.'];
            }

            return ['ok' => true, 'contents' => $cuerpo, 'error' => null];
        } catch (\Throwable $e) {
            Log::warning('DianApiClient download failed', [
                'filename' => $filename,
                'company_id' => $this->config->company_id,
                'message' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'contents' => null,
                'error' => 'No fue posible conectarse a apidian.emprenddi.com: '.$e->getMessage(),
            ];
        }
    }

    /* ================================================================
     *  Extractor de documentos recibidos (facturas de compra)
     * ================================================================
     *
     * Trae de la DIAN lo que OTROS nos emitieron. Es la cara de compras de
     * la facturación electrónica: todo lo demás de este cliente se ocupa de
     * lo que la empresa emite.
     *
     * Autentica con el token de la empresa, el mismo de siempre: el
     * extractor consulta a la DIAN con el certificado de esa empresa.
     */

    /**
     * Extracción completa en una sola llamada.
     *
     * Cómoda pero lenta: el proveedor consulta la DIAN una vez por cada
     * documento del rango, así que un mes entero puede tardar minutos. Por
     * eso lleva su propio timeout y no el de 60 s del resto —con el normal,
     * una extracción de verdad se corta siempre—.
     *
     * Para rangos grandes es mejor `iniciarExtraccion()` + `consultarJob()`:
     * un proxy con límite de tiempo corta esta llamada aunque aquí
     * esperemos.
     *
     * @param  string  $urlDian  El enlace User/AuthToken que emite el portal de la DIAN
     * @param  string  $tipo  'Received' (nos facturaron) | 'Sent' (facturamos)
     */
    public function extraerDocumentos(
        string $urlDian,
        string $desde,
        string $hasta,
        string $tipo = 'Received',
    ): array {
        return $this->request(
            'post',
            '/api/extractor/company/stream',
            $this->cuerpoDeExtraccion($urlDian, $desde, $hasta, $tipo),
            timeout: 900,
        );
    }

    /**
     * Arranca la extracción en segundo plano y devuelve un jobId al
     * instante.
     *
     * OJO con el 202: el proveedor responde «aceptado», no «hecho». Y un
     * cuerpo inválido devuelve 502, no 422 —lo dice su propio manual— así
     * que un error aquí casi siempre son las fechas mal formadas o un
     * `tipo` que no existe, no una caída del servicio.
     */
    public function iniciarExtraccion(
        string $urlDian,
        string $desde,
        string $hasta,
        string $tipo = 'Received',
    ): array {
        return $this->request(
            'post',
            '/api/extractor/company',
            $this->cuerpoDeExtraccion($urlDian, $desde, $hasta, $tipo),
        );
    }

    /**
     * Consulta el avance de una extracción.
     *
     * IMPORTANTE, y es lo más fácil de pasar por alto: según el manual del
     * proveedor, **cada consulta hace avanzar el proceso** (procesa 5
     * documentos por llamada). El job no progresa solo. Quien use esto
     * tiene que seguir preguntando hasta `done`, o la extracción se queda
     * parada para siempre y parece que el proveedor no responde.
     *
     * El job vive 2 horas; pasadas, responde 404.
     */
    public function consultarExtraccion(string $jobId): array
    {
        return $this->request('get', "/api/extractor/company/jobs/{$jobId}", []);
    }

    /**
     * El XML de un documento recibido, por CUFE.
     *
     * `is_event: true` es lo que lo manda por el endpoint de eventos, que es
     * el que sirve para los documentos que nos emitieron a nosotros.
     *
     * Devuelve el XML en base64 enterrado en la respuesta SOAP de la DIAN;
     * `xmlDelDocumento()` lo saca.
     */
    public function xmlDocumentoRecibido(string $cufe): array
    {
        return $this->request('post', "/api/ubl2.1/xml/document/{$cufe}", ['is_event' => true]);
    }

    /**
     * Saca el XML de la respuesta de la DIAN y lo decodifica.
     *
     * Viene en base64 a cinco niveles de profundidad dentro de un sobre
     * SOAP. Se usa `data_get` y no acceso directo porque cualquier eslabón
     * puede faltar cuando la DIAN rechaza la consulta, y ahí lo que
     * corresponde es devolver null, no reventar.
     */
    public static function xmlDelDocumento(array $respuesta): ?string
    {
        $base64 = data_get(
            $respuesta,
            'ResponseDian.Envelope.Body.GetXmlByDocumentKeyResponse.GetXmlByDocumentKeyResult.XmlBytesBase64',
        );

        if (! is_string($base64) || $base64 === '') {
            return null;
        }

        $xml = base64_decode($base64, true);

        return is_string($xml) && $xml !== '' ? $xml : null;
    }

    /**
     * Registra un evento RADIAN sobre una factura que nos emitieron.
     *
     * RADIAN es el registro de las facturas electrónicas que circulan como
     * título valor. Solo aplica a facturas a CRÉDITO: si la referenciada es
     * de contado, la DIAN responde con la regla LGC62.
     *
     * OJO con la respuesta: `success: true` NO quiere decir que la DIAN lo
     * aceptara, solo que el proveedor procesó la petición. Lo que decide es
     * `IsValid` dentro de `ResponseDian`. Quien lea esto sin saberlo da por
     * registrado un evento que la DIAN rechazó.
     *
     * @param  int  $eventId  Ver RadianEvents
     * @param  int|null  $motivoDeRechazo  Solo para el rechazo; null en el resto
     */
    public function enviarEventoRadian(
        string $cufe,
        int $eventId,
        ?int $motivoDeRechazo = null,
        bool $notificarAlProveedor = false,
    ): array {
        return $this->request('post', '/api/ubl2.1/send-event-data', [
            'event_id' => $eventId,
            // Va explícito aunque sea null: el manual del proveedor avisa de
            // que omitirlo da error de validación.
            'type_rejection_id' => $motivoDeRechazo,
            'sendmail' => $notificarAlProveedor,
            'document_reference' => ['cufe' => $cufe],
        ]);
    }

    /**
     * Lo que la DIAN contestó sobre el evento, ya desenterrado del sobre.
     *
     * @return array{aceptado: bool, codigo: ?string, mensaje: ?string,
     *               archivo: ?string, error: ?string}
     */
    public static function resultadoDelEvento(array $respuesta): array
    {
        $r = data_get($respuesta, 'ResponseDian.Envelope.Body.SendEventUpdateStatusResponse.SendEventUpdateStatusResult');

        $error = data_get($r, 'ErrorMessage.string');

        if (is_array($error)) {
            $error = implode(' · ', array_filter($error, 'is_string'));
        }

        return [
            // `IsValid` llega como la cadena "true"/"false", no como booleano.
            'aceptado' => filter_var(data_get($r, 'IsValid'), FILTER_VALIDATE_BOOLEAN),
            'codigo' => data_get($r, 'StatusCode'),
            'mensaje' => data_get($r, 'StatusMessage') ?: data_get($r, 'StatusDescription'),
            'archivo' => data_get($r, 'XmlFileName'),
            'error' => is_string($error) && $error !== '' ? $error : null,
        ];
    }

    /**
     * El código de evento que la DIAN dice haber registrado.
     *
     * Sale del nombre del ApplicationResponse, que empieza por «ar» + el
     * código: `ar033089020603400022FEVFEV568` es un 033. Es la única forma
     * de comprobar que se registró el evento que se pidió y no otro.
     */
    public static function codigoRegistrado(?string $xmlFileName): ?string
    {
        if (! $xmlFileName || ! preg_match('/^ar(\d{3})/i', $xmlFileName, $m)) {
            return null;
        }

        return $m[1];
    }

    /** @return array<string, string> */
    protected function cuerpoDeExtraccion(string $urlDian, string $desde, string $hasta, string $tipo): array
    {
        return [
            'url' => $urlDian,
            // El proveedor solo entiende estos dos valores, y mandarle otro
            // responde 502 con un mensaje que no lo dice.
            'tipo' => $tipo === 'Sent' ? 'Sent' : 'Received',
            'fechaDesde' => $desde,
            'fechaHasta' => $hasta,
        ];
    }

    protected function client(bool $authenticated = true, bool $adminToken = false): PendingRequest
    {
        $baseUrl = $this->config->api_url ?: config('services.dian.api_url');

        $client = Http::baseUrl(rtrim($baseUrl, '/'))
            ->acceptJson()
            ->timeout(60)
            ->connectTimeout(15);

        if ($authenticated && $this->config->api_token) {
            $client = $client->withToken($this->config->api_token);
        }

        // Solo en el registro de empresa: es la única ruta que la pide, y
        // mandarla en todas sería pasear la llave maestra por llamadas que no
        // la necesitan.
        if ($adminToken && $this->adminToken()) {
            $client = $client->withHeaders(['X-Admin-Token' => $this->adminToken()]);
        }

        return $client;
    }

    protected function request(
        string $method,
        string $endpoint,
        array $payload,
        bool $authenticated = true,
        bool $adminToken = false,
        ?int $timeout = null,
    ): array {
        try {
            $cliente = $this->client($authenticated, $adminToken);

            // La extracción de un mes entero tarda minutos: con el timeout
            // normal de 60 s se corta siempre y parece que el proveedor no
            // responde.
            if ($timeout !== null) {
                $cliente = $cliente->timeout($timeout);
            }

            /** @var Response $response */
            $response = $cliente->{$method}($endpoint, $payload);

            $data = $response->json() ?? [];

            // `message` no siempre es un string: el proveedor a veces manda una
            // estructura ahí. Dejarlo pasar tal cual hacía que la pantalla
            // reventara al mostrarlo, y el usuario perdía el motivo real.
            $mensaje = $data['message'] ?? null;

            if (is_array($mensaje)) {
                $mensaje = DianErrorReader::resumen($mensaje);
            }

            return [
                'ok' => $response->successful(),
                'status' => $response->status(),
                'data' => $data,
                'error' => $response->successful() ? null : ($mensaje ?: "HTTP {$response->status()}"),
            ];
        } catch (\Throwable $e) {
            Log::warning('DianApiClient request failed', [
                'method' => $method,
                'endpoint' => $endpoint,
                'company_id' => $this->config->company_id,
                'message' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 0,
                'data' => [],
                'error' => 'No fue posible conectarse a apidian.emprenddi.com: '.$e->getMessage(),
            ];
        }
    }
}
