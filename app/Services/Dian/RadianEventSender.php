<?php

namespace App\Services\Dian;

use App\Models\Dian\CompanyConfig;
use App\Models\Dian\RadianEvent;
use App\Models\Dian\ReceivedDocument;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Registra eventos RADIAN sobre las facturas que nos emitieron.
 *
 * Tres cosas que hace y que no son obvias:
 *
 * 1. **Comprueba el orden antes de gastar un envío.** La DIAN rechaza la
 *    aceptación expresa si no están registrados el acuse de recibo y el
 *    recibo del bien. Avisarlo aquí es más útil que mandarlo y traducir
 *    después el código de una regla.
 *
 * 2. **No confía en `success: true`.** El proveedor devuelve éxito cuando
 *    procesó la petición, no cuando la DIAN aceptó el evento. Lo que decide
 *    es `IsValid` dentro de la respuesta de la DIAN; leer solo `success` da
 *    por registrado lo que la DIAN rechazó.
 *
 * 3. **Verifica qué evento quedó registrado de verdad.** La DIAN devuelve el
 *    nombre del ApplicationResponse, que empieza por «ar» + el código. Si
 *    pedimos un 032 y vuelve un ar033, el mapeo está mal —y eso no es un
 *    detalle: un 033 convierte la factura en título valor negociable—. Se
 *    guarda y se avisa en el momento.
 */
class RadianEventSender
{
    public function enviar(
        ReceivedDocument $documento,
        int $eventId,
        ?int $motivoDeRechazo = null,
        bool $notificarAlProveedor = false,
    ): RadianEvent {
        $codigo = RadianEvents::codigo($eventId);

        if (! $codigo) {
            throw new RuntimeException('Ese evento RADIAN no existe.');
        }

        if (! $documento->cufe) {
            throw new RuntimeException('El documento no tiene CUFE: sin él la DIAN no sabe de qué factura se habla.');
        }

        if (RadianEvents::exigeMotivo($eventId) && ! $motivoDeRechazo) {
            throw new RuntimeException('Un rechazo exige el motivo: es lo que la DIAN le informa al proveedor.');
        }

        if ($faltante = $this->quePasoFalta($documento, $eventId)) {
            throw new RuntimeException($faltante);
        }

        if ($this->yaRegistrado($documento, $codigo)) {
            throw new RuntimeException(
                'Este documento ya tiene registrado el evento '.$codigo.' ante la DIAN.'
            );
        }

        $config = CompanyConfig::query()->where('company_id', $documento->company_id)->first();

        if (! $config || ! $config->api_token) {
            throw new RuntimeException('La empresa no tiene la facturación electrónica configurada.');
        }

        $respuesta = (new DianApiClient($config))->enviarEventoRadian(
            $documento->cufe,
            $eventId,
            RadianEvents::exigeMotivo($eventId) ? $motivoDeRechazo : null,
            $notificarAlProveedor,
        );

        return $this->guardar($documento, $eventId, $codigo, $motivoDeRechazo, $respuesta);
    }

    /**
     * Los códigos DIAN que este documento ya tiene aceptados.
     *
     * @return list<string>
     */
    public function registrados(ReceivedDocument $documento): array
    {
        return RadianEvent::query()
            ->where('received_document_id', $documento->id)
            ->where('status', RadianEvent::STATUS_ENVIADO)
            ->pluck('dian_code')
            ->unique()
            ->values()
            ->all();
    }

    /** Por qué todavía no se puede mandar este evento, o null si sí se puede. */
    public function quePasoFalta(ReceivedDocument $documento, int $eventId): ?string
    {
        $requisitos = RadianEvents::REQUISITOS[$eventId] ?? [];

        if ($requisitos === []) {
            return null;
        }

        $faltan = array_diff($requisitos, $this->registrados($documento));

        if ($faltan === []) {
            return null;
        }

        return sprintf(
            'La DIAN exige registrar antes: %s. Sin eso rechaza %s.',
            implode(' y ', array_map(
                fn (string $c) => $c.' ('.$this->nombreDelCodigo($c).')',
                $faltan,
            )),
            RadianEvents::etiqueta($eventId),
        );
    }

    public function yaRegistrado(ReceivedDocument $documento, string $codigoDian): bool
    {
        return in_array($codigoDian, $this->registrados($documento), true);
    }

    /* ------------------------------------------------------------------ */

    protected function guardar(
        ReceivedDocument $documento,
        int $eventId,
        string $codigo,
        ?int $motivoDeRechazo,
        array $respuesta,
    ): RadianEvent {
        $datos = $respuesta['data'] ?? [];
        $dian = DianApiClient::resultadoDelEvento($datos);
        $confirmado = DianApiClient::codigoRegistrado($dian['archivo'] ?? null);

        // `success: true` solo dice que el proveedor procesó la petición.
        // Quien manda es `IsValid` de la DIAN.
        $procesado = (bool) ($datos['success'] ?? false);

        $estado = match (true) {
            ! $respuesta['ok'] => RadianEvent::STATUS_ERROR,
            $dian['aceptado'] => RadianEvent::STATUS_ENVIADO,
            $procesado && $dian['codigo'] === null => RadianEvent::STATUS_ERROR,
            default => RadianEvent::STATUS_RECHAZADO,
        };

        $mensaje = $dian['error']
            ?: ($dian['mensaje'] ?: ($datos['message'] ?? $respuesta['error'] ?? null));

        $evento = RadianEvent::create([
            'company_id' => $documento->company_id,
            'received_document_id' => $documento->id,
            'event_id' => $eventId,
            'dian_code' => $codigo,
            'type_rejection_id' => $motivoDeRechazo,
            'status' => $estado,
            'cude' => $datos['cude'] ?? null,
            'xml_file_name' => $dian['archivo'] ?? null,
            'dian_code_confirmado' => $confirmado,
            'message' => $mensaje,
            'response' => $datos,
        ]);

        if ($evento->registroOtroEvento()) {
            // Esto no debería pasar nunca, y si pasa hay que enterarse ya:
            // significa que el `event_id` del proveedor no corresponde al
            // código DIAN que creemos. Un evento equivocado puede convertir
            // la factura en título valor o rechazarla para siempre.
            Log::error('RADIAN: la DIAN registró un evento distinto del solicitado', [
                'documento' => $documento->id,
                'pedido' => $codigo,
                'registrado' => $confirmado,
                'event_id' => $eventId,
            ]);
        }

        return $evento;
    }

    protected function nombreDelCodigo(string $codigo): string
    {
        foreach (RadianEvents::CODIGOS_DIAN as $id => $c) {
            if ($c === $codigo) {
                return RadianEvents::nombre($id);
            }
        }

        return $codigo;
    }
}
