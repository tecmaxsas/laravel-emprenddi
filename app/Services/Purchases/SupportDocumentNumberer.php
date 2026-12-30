<?php

namespace App\Services\Purchases;

use App\Models\Company;
use App\Models\Dian\Resolution;
use App\Models\PurchaseInvoice;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Consecutivo (compañía, prefijo) para documentos soporte.
 * Mismo patrón advisory-lock-pgsql que PurchaseInvoiceNumberer.
 *
 * El borrador lleva un número interno. El de la resolución se toma al
 * contabilizar: si se tomara al crear, cada borrador borrado dejaría un hueco
 * en el consecutivo que se le reporta a la DIAN.
 */
class SupportDocumentNumberer
{
    /** Tipo de documento DIAN de la resolución de documento soporte. */
    public const TIPO_DIAN = 11;

    public function next(Company $company, string $prefix = 'DS'): int
    {
        return DB::transaction(function () use ($company, $prefix) {
            $isPg = DB::connection()->getDriverName() === 'pgsql';
            if ($isPg) {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [crc32('ds:'.$company->id.':'.$prefix)]);
            }

            $last = PurchaseInvoice::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('prefix', $prefix)
                ->when(! $isPg, fn ($q) => $q->lockForUpdate())
                ->max('number');

            return ((int) $last) + 1;
        });
    }

    /** La resolución de documento soporte vigente de la empresa, si tiene. */
    public function resolucion(int $companyId): ?Resolution
    {
        return Resolution::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('document_type_id', self::TIPO_DIAN)
            ->where('kind', Resolution::KIND_ELECTRONIC)
            ->where('active', true)
            ->whereNotNull('prefix')
            ->where('prefix', '!=', '')
            ->where(fn ($q) => $q->whereNull('date_to')->orWhereDate('date_to', '>=', now()->toDateString()))
            ->latest('id')
            ->first();
    }

    /**
     * Le da al borrador el prefijo y el número de la resolución.
     *
     * Si ya los tiene —un documento devuelto a borrador para corregirlo— los
     * conserva. Sin resolución se queda con su número interno. Debe correr en
     * la misma transacción que contabiliza, para no gastar el número si falla.
     */
    public function asignarResolucion(PurchaseInvoice $documento): void
    {
        if ($documento->dian_resolution_id) {
            return;
        }

        $resolucion = $this->resolucion((int) $documento->company_id);

        if (! $resolucion) {
            return;
        }

        $numero = max(
            $this->next(Company::findOrFail($documento->company_id), $resolucion->prefix),
            (int) $resolucion->range_from,
        );

        if ($numero > (int) $resolucion->range_to) {
            throw new RuntimeException("La resolución {$resolucion->prefix} ya no tiene números disponibles.");
        }

        $documento->update([
            'prefix' => $resolucion->prefix,
            'number' => $numero,
            'dian_resolution_id' => $resolucion->id,
        ]);
    }
}
