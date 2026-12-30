<?php

namespace App\Filament\App\Resources\SupportDocumentResource\Pages;

use App\Filament\App\Resources\SupportDocumentResource;
use App\Models\Company;
use App\Models\PurchaseInvoice;
use App\Services\Purchases\PurchaseInvoiceEngine;
use App\Services\Purchases\SupportDocumentNumberer;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateSupportDocument extends CreateRecord
{
    protected static string $resource = SupportDocumentResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['company_id'] = Auth::user()->company_id;
        $data['kind'] = PurchaseInvoice::KIND_SUPPORT_DOCUMENT;
        $data['created_by_user_id'] = Auth::id();
        $data['status'] = PurchaseInvoice::STATUS_DRAFT;
        $data['payment_status'] = PurchaseInvoice::PAYMENT_PENDIENTE;

        // Consecutivo interno del documento soporte por (compañía, prefijo).
        $company = Company::find($data['company_id']);
        $prefix = $data['prefix'] ?? 'DS';
        $data['number'] = app(SupportDocumentNumberer::class)->next($company, $prefix);

        // Los totales NO se calculan aquí: las líneas y las retenciones se
        // guardan por relación, así que Filament ya las sacó de `$data` y la
        // suma daba $0. Se recalculan al terminar, con lo ya guardado.

        return $data;
    }

    protected function afterCreate(): void
    {
        app(PurchaseInvoiceEngine::class)->recalculateTotals($this->record->fresh());
        $this->record->refresh();
    }

    /** A la ficha, que es donde se contabiliza y se registra el pago. */
    protected function getRedirectUrl(): string
    {
        return SupportDocumentResource::getUrl('view', ['record' => $this->record]);
    }
}
