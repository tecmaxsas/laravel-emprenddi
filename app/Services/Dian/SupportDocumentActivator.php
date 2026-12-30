<?php

namespace App\Services\Dian;

use App\Models\Dian\CompanyConfig;
use App\Models\Dian\Resolution;
use App\Services\Purchases\SupportDocumentNoteEngine;
use App\Services\Purchases\SupportDocumentNumberer;
use RuntimeException;

/**
 * Deja al proveedor listo para recibir documentos soporte de una empresa.
 *
 * El proveedor los trata como un módulo aparte: su ambiente, su software y su
 * resolución se registran por separado de los de facturación.
 */
class SupportDocumentActivator
{
    private const PRODUCCION = 'https://vpfe.dian.gov.co/WcfDianCustomerServices.svc';

    private const HABILITACION = 'https://vpfe-hab.dian.gov.co/WcfDianCustomerServices.svc';

    private const PREFIJO_NOTAS = 'NDS';

    public function __construct(protected SupportDocumentNumberer $numeracion) {}

    /** @return array<string, string> cada paso y lo que respondió el proveedor */
    public function activar(int $companyId): array
    {
        $config = CompanyConfig::query()->where('company_id', $companyId)->first();

        if (! $config?->api_token || ! $config->software_id || ! $config->software_pin) {
            throw new RuntimeException('La empresa no tiene completa la configuración DIAN (token y software).');
        }

        if ((int) $config->environment !== CompanyConfig::ENV_PRODUCTION) {
            throw new RuntimeException('La empresa todavía está en ambiente de pruebas.');
        }

        $resolucion = $this->numeracion->resolucion($companyId)
            ?? throw new RuntimeException('La empresa no tiene una resolución de documento soporte vigente.');

        $api = new DianApiClient($config);
        $hechos = [];

        // El ambiente va primero: la resolución se registra en el que esté activo.
        $ambiente = $api->setSupportDocumentEnvironment(CompanyConfig::ENV_PRODUCTION);
        $hechos['ambiente'] = $this->exigir('ambiente', $ambiente);

        // El de nómina se toma del proveedor: el nuestro no siempre coincide, y
        // guardarle el equivocado sacaría de producción la nómina de la empresa.
        $nomina = $ambiente['data']['company']['payroll_type_environment_id']
            ?? throw new RuntimeException('El proveedor no informó el ambiente de nómina; no se tocó el software.');

        // Las URL de facturación y de nómina van explícitas: si faltan, el
        // proveedor las devuelve a habilitación y la empresa deja de facturar.
        $hechos['software'] = $this->exigir('software', $api->saveSupportDocumentSoftware([
            'idsupportdocument' => $config->software_id,
            'pinsupportdocument' => (string) $config->software_pin,
            'urlsupportdocument' => self::PRODUCCION,
            'url' => self::PRODUCCION,
            'urlpayroll' => (int) $nomina === CompanyConfig::ENV_PRODUCTION
                ? self::PRODUCCION
                : self::HABILITACION,
        ]));

        $hechos['resolución'] = $this->exigir('resolución', $api->saveResolution([
            'type_document_id' => SupportDocumentNumberer::TIPO_DIAN,
            'prefix' => $resolucion->prefix,
            'resolution' => $resolucion->resolution_number,
            'resolution_date' => $resolucion->resolution_date?->format('Y-m-d'),
            'technical_key' => $resolucion->technical_key ?: null,
            'from' => (int) $resolucion->range_from,
            'to' => (int) $resolucion->range_to,
            'date_from' => $resolucion->date_from?->format('Y-m-d'),
            'date_to' => $resolucion->date_to?->format('Y-m-d'),
        ]));

        // La nota de ajuste no lleva resolución de la DIAN, solo un prefijo y un
        // rango propios que el proveedor necesita conocer.
        $notas = Resolution::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('document_type_id', SupportDocumentNoteEngine::TIPO_DIAN)
            ->where('active', true)->latest('id')->first()
            ?? new Resolution([
                'company_id' => $companyId,
                'kind' => Resolution::KIND_ELECTRONIC,
                'document_type_id' => SupportDocumentNoteEngine::TIPO_DIAN,
                'document_type_name' => Resolution::DOCUMENT_TYPES[SupportDocumentNoteEngine::TIPO_DIAN],
                'prefix' => self::PREFIJO_NOTAS,
                'range_from' => 1,
                'range_to' => 99999999,
                'active' => true,
            ]);

        $hechos['notas de ajuste'] = $this->exigir('notas de ajuste', $api->saveResolution([
            'type_document_id' => SupportDocumentNoteEngine::TIPO_DIAN,
            'prefix' => $notas->prefix,
            'resolution' => $notas->resolution_number,
            'from' => (int) $notas->range_from,
            'to' => (int) $notas->range_to,
        ]));
        $notas->save();

        return $hechos;
    }

    private function exigir(string $paso, array $r): string
    {
        if (! $r['ok'] || ($r['data']['success'] ?? null) === false) {
            $detalle = ! empty($r['data']['errors'])
                ? DianErrorReader::resumen((array) $r['data']['errors'])
                : ($r['error'] ?? DianErrorReader::texto($r['data']['message'] ?? null));

            throw new RuntimeException("El proveedor no aceptó el paso «{$paso}»: {$detalle}");
        }

        return DianErrorReader::texto($r['data']['message'] ?? null) ?: 'ok';
    }
}
