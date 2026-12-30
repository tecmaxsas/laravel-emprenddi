<?php

namespace App\Services\Dian;

use App\Models\Dian\CompanyConfig;
use App\Models\PurchaseInvoice;
use App\Models\SupportDocumentNote;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Envía a la DIAN un documento soporte, o su nota de ajuste, y guarda lo que
 * contestó.
 *
 * El CUDS —el equivalente del CUFE— se guarda en la columna `cufe`, y solo
 * cuando la DIAN lo aceptó o cuando no se sabe qué pasó: `cufe` lleno bloquea
 * la corrección del documento, y uno rechazado sí se tiene que poder corregir.
 */
class SupportDocumentSender
{
    /** Archivos en base64 que el proveedor repite en la respuesta. */
    private const PESADOS = [
        'invoicexml', 'zipinvoicexml', 'unsignedinvoicexml', 'reqfe', 'rptafe', 'attacheddocument',
    ];

    public function __construct(protected SupportDocumentUblBuilder $builder) {}

    /** @return array{ok: bool, message: string} */
    public function send(PurchaseInvoice $documento): array
    {
        return $this->transmitir($documento, function (CarbonInterface $emision) use ($documento) {
            $this->validar($documento);

            return $this->builder->build($documento, $emision);
        }, fn (DianApiClient $api, array $payload) => $api->sendSupportDocument($payload));
    }

    /**
     * Solo transmite. Quien valida la nota y la contabiliza al ser aceptada es
     * SupportDocumentNoteEngine.
     *
     * @return array{ok: bool, message: string}
     */
    public function sendNote(SupportDocumentNote $nota): array
    {
        return $this->transmitir($nota, fn (CarbonInterface $emision) => $this->builder->buildNote($nota, $emision),
            fn (DianApiClient $api, array $payload) => $api->sendSupportDocumentNote($payload));
    }

    /** @return array{ok: bool, message: string} */
    private function transmitir(PurchaseInvoice|SupportDocumentNote $documento, callable $armar, callable $enviar): array
    {
        $candado = Cache::lock('dian-ds:'.$documento->getTable().':'.$documento->id, 120);

        if (! $candado->get()) {
            throw new RuntimeException('Este documento ya se está enviando. Espera un momento.');
        }

        try {
            $documento->refresh();
            $config = $this->configDeProduccion($documento);
            $emision = $this->fechaDeEmision($documento);
            $payload = $armar($emision);

            $documento->update([
                'dian_status' => PurchaseInvoice::DIAN_SENT,
                'dian_sent_at' => $emision,
                'dian_status_code' => null,
                'dian_error_message' => null,
            ]);

            return $this->procesar($documento, $enviar(new DianApiClient($config), $payload));
        } finally {
            $candado->release();
        }
    }

    /**
     * Pregunta a la DIAN por un envío que quedó sin respuesta.
     *
     * @return array{ok: bool, message: string}
     */
    public function consultar(PurchaseInvoice|SupportDocumentNote $documento): array
    {
        if (! $documento->cufe) {
            throw new RuntimeException('No quedó CUDS de ese envío, así que no hay con qué consultar. Vuelve a enviarlo.');
        }

        $r = (new DianApiClient($this->config($documento)))->checkDocumentStatus($documento->cufe);
        $dian = self::resultado($r['data'] ?? []);

        if (! $dian) {
            return ['ok' => false, 'message' => $r['error'] ?? 'La DIAN todavía no responde por este documento.'];
        }

        if (! $this->esValido($dian) && in_array(DianErrorReader::texto($dian['StatusCode'] ?? null), ['10', '66'], true)) {
            return ['ok' => false, 'message' => 'La DIAN todavía no tiene un resultado para este documento.'];
        }

        return $this->guardarResultado($documento, $dian, $documento->cufe, $documento->dian_response ?? []);
    }

    private function validar(PurchaseInvoice $documento): void
    {
        if (! $documento->isSupportDocument()) {
            throw new RuntimeException('Solo se envían documentos soporte.');
        }

        if (! $documento->isPosted()) {
            throw new RuntimeException('Contabiliza el documento antes de enviarlo a la DIAN.');
        }
    }

    private function configDeProduccion(PurchaseInvoice|SupportDocumentNote $documento): CompanyConfig
    {
        if ($documento->dian_status === PurchaseInvoice::DIAN_ACCEPTED) {
            throw new RuntimeException('La DIAN ya aceptó este documento.');
        }

        $config = $this->config($documento);

        if ((int) $config->environment !== CompanyConfig::ENV_PRODUCTION) {
            throw new RuntimeException('La empresa todavía está en ambiente de pruebas ante la DIAN.');
        }

        return $config;
    }

    private function config(PurchaseInvoice|SupportDocumentNote $documento): CompanyConfig
    {
        $config = CompanyConfig::query()->where('company_id', $documento->company_id)->first();

        if (! $config || ! $config->api_token) {
            throw new RuntimeException('La empresa no tiene configurada la facturación electrónica DIAN.');
        }

        return $config;
    }

    /**
     * El CUDS depende de la fecha y la hora. Al reintentar el mismo día un envío
     * que quedó sin respuesta se repiten, para que el CUDS sea el mismo y se
     * pueda reconocer el documento si la DIAN sí lo había recibido.
     */
    private function fechaDeEmision(PurchaseInvoice|SupportDocumentNote $documento): CarbonInterface
    {
        return $documento->dian_status === PurchaseInvoice::DIAN_SENT && $documento->dian_sent_at?->isToday()
            ? $documento->dian_sent_at
            : now();
    }

    /** @return array{ok: bool, message: string} */
    private function procesar(PurchaseInvoice|SupportDocumentNote $documento, array $r): array
    {
        $datos = array_diff_key($r['data'] ?? [], array_flip(self::PESADOS));

        if (! empty($datos['errors'])) {
            return $this->rechazar($documento, 'No llegó a la DIAN: '.DianErrorReader::resumen((array) $datos['errors']), $datos);
        }

        $cuds = DianErrorReader::texto($datos['cuds'] ?? $datos['cufe'] ?? null) ?: null;
        $dian = self::resultado($datos);

        if ($dian) {
            return $this->guardarResultado($documento, $dian, $cuds, $datos);
        }

        // El proveedor lo devolvió sin intentar el envío (plan, certificado…).
        if ($r['ok'] && ! $cuds && ($datos['success'] ?? null) === false) {
            return $this->rechazar($documento, 'No llegó a la DIAN: '.DianErrorReader::texto($datos['message'] ?? null), $datos);
        }

        // No se sabe qué pasó, y eso NO es un rechazo.
        $mensaje = 'No llegó respuesta de la DIAN. '.($cuds
            ? 'Usa «Consultar estado» antes de reenviarlo.'
            : 'Vuelve a enviarlo hoy mismo: conserva su número y no se duplica.');

        $documento->update([
            'cufe' => $cuds,
            'dian_error_message' => trim($mensaje.' '.($r['error'] ?? '')),
            'dian_response' => $datos,
        ]);

        return ['ok' => false, 'message' => $mensaje];
    }

    /** @return array{ok: bool, message: string} */
    private function guardarResultado(PurchaseInvoice|SupportDocumentNote $documento, array $dian, ?string $cuds, array $datos): array
    {
        $reglas = DianErrorReader::reglas($dian);
        $codigo = DianErrorReader::texto($dian['StatusCode'] ?? null);
        $cuds = $cuds ?: (DianErrorReader::texto($dian['XmlDocumentKey'] ?? null) ?: null);

        if ($this->esValido($dian) && $cuds) {
            $documento->update([
                'dian_status' => PurchaseInvoice::DIAN_ACCEPTED,
                'dian_status_code' => mb_substr($codigo, 0, 10),
                'cufe' => $cuds,
                'qr_url' => 'https://catalogo-vpfe.dian.gov.co/document/searchqr?documentkey='.$cuds,
                'dian_error_message' => $reglas === [] ? null : implode(' · ', $reglas),
                'dian_response' => $datos,
            ]);

            return ['ok' => true, 'message' => 'La DIAN aceptó '.($documento instanceof SupportDocumentNote ? 'la nota de ajuste ' : 'el documento soporte ')
                .$documento->fullNumber().'.'];
        }

        // Regla 90: la DIAN ya lo tenía de un intento anterior. No es un rechazo.
        if ($cuds && collect($reglas)->contains(fn ($r) => preg_match('/Regla:\s*90\b/i', $r))) {
            $mensaje = 'La DIAN ya tenía este documento de un envío anterior. Usa «Consultar estado».';
            $documento->update([
                'dian_status' => PurchaseInvoice::DIAN_SENT,
                'dian_status_code' => mb_substr($codigo, 0, 10),
                'cufe' => $cuds,
                'dian_error_message' => $mensaje,
                'dian_response' => $datos,
            ]);

            return ['ok' => false, 'message' => $mensaje];
        }

        $motivo = $reglas !== []
            ? implode(' · ', $reglas)
            : (DianErrorReader::texto($dian['StatusDescription'] ?? null) ?: 'Rechazado sin detalle');

        return $this->rechazar($documento, $motivo, $datos, $codigo);
    }

    /** @return array{ok: bool, message: string} */
    private function rechazar(PurchaseInvoice|SupportDocumentNote $documento, string $motivo, array $datos, ?string $codigo = null): array
    {
        $documento->update([
            'dian_status' => PurchaseInvoice::DIAN_REJECTED,
            'dian_status_code' => $codigo ? mb_substr($codigo, 0, 10) : null,
            'cufe' => null,
            'dian_error_message' => $motivo,
            'dian_response' => $datos,
        ]);

        return ['ok' => false, 'message' => $motivo];
    }

    private function esValido(array $dian): bool
    {
        return filter_var($dian['IsValid'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** El bloque de la DIAN, sea de envío o de consulta: el que trae IsValid. */
    private static function resultado(array $datos): ?array
    {
        if (array_key_exists('IsValid', $datos)) {
            return $datos;
        }

        foreach ($datos as $valor) {
            if (is_array($valor) && $r = self::resultado($valor)) {
                return $r;
            }
        }

        return null;
    }
}
