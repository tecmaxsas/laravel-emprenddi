<?php

namespace App\Filament\App\Resources\SupportDocumentResource\Pages;

use App\Filament\App\Resources\SupportDocumentResource;
use App\Models\PurchaseInvoice;
use App\Services\Purchases\PurchaseInvoiceEngine;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditSupportDocument extends EditRecord
{
    protected static string $resource = SupportDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->visible(fn (PurchaseInvoice $record) => $record->status === 'draft'),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if ($this->record->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'No se puede editar un documento soporte contabilizado.',
            ]);
        }

        // Los totales NO se calculan aquí: las líneas y las retenciones se
        // guardan por relación, así que Filament ya las sacó de `$data` y la
        // suma daba $0. Se recalculan al terminar, con lo ya guardado.

        return $data;
    }

    protected function afterSave(): void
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
