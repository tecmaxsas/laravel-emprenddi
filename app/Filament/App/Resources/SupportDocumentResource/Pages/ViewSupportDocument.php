<?php

namespace App\Filament\App\Resources\SupportDocumentResource\Pages;

use App\Filament\App\Resources\SupportDocumentResource;
use App\Models\PurchaseInvoice;
use App\Services\Purchases\PurchaseInvoiceEngine;
use Filament\Actions;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewSupportDocument extends ViewRecord
{
    protected static string $resource = SupportDocumentResource::class;

    public function getTitle(): string
    {
        return 'Documento Soporte '.$this->record->fullNumber();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()
                ->visible(fn (PurchaseInvoice $record) => $record->status === 'draft'),

            Actions\Action::make('post')
                ->label('Contabilizar')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (PurchaseInvoice $record) => $record->status === 'draft'
                    && auth()->user()?->can('support_documents.post'))
                ->requiresConfirmation()
                ->modalHeading('Contabilizar documento soporte')
                ->modalDescription(fn (PurchaseInvoice $record) => sprintf(
                    'Vas a contabilizar el documento soporte %s por $%s. Se generará el asiento contable y los movimientos de inventario. No podrás editarlo después.',
                    $record->fullNumber(),
                    number_format((float) $record->total, 2),
                ))
                ->modalSubmitActionLabel('Contabilizar')
                ->action(function (PurchaseInvoice $record) {
                    try {
                        $document = app(PurchaseInvoiceEngine::class)->post($record);
                        Notification::make()
                            ->success()
                            ->title('Documento soporte contabilizado')
                            ->body("Asiento {$document->journalEntry?->fullNumber()} creado.")
                            ->send();
                        $this->refreshFormData(['status', 'payment_status', 'journal_entry_id']);
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->danger()
                            ->title('Error al contabilizar')
                            ->body($e->getMessage())
                            ->persistent()
                            ->send();
                    }
                }),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Cabecera')
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    Infolists\Components\TextEntry::make('full_number')
                        ->label('Número')
                        ->state(fn (PurchaseInvoice $record) => $record->fullNumber())
                        ->fontFamily('mono')->weight('bold'),
                    Infolists\Components\TextEntry::make('date')->label('Fecha')->date('Y-m-d'),
                    Infolists\Components\TextEntry::make('due_date')->label('Vence')->date('Y-m-d')->placeholder('—'),
                    Infolists\Components\TextEntry::make('status')
                        ->label('Estado')
                        ->formatStateUsing(fn (string $state) => PurchaseInvoice::STATUSES[$state] ?? $state)
                        ->badge()
                        ->color(fn (string $state) => match ($state) {
                            'posted' => 'success', 'cancelled' => 'danger', default => 'gray',
                        }),
                    Infolists\Components\TextEntry::make('supplier.name')->label('Proveedor')->columnSpan(2),
                    Infolists\Components\TextEntry::make('supplier.document_number')->label('Documento proveedor')->placeholder('—'),
                    Infolists\Components\TextEntry::make('location.name')->label('Sede'),
                ]),

            Infolists\Components\Section::make('Líneas')
                ->schema([
                    Infolists\Components\RepeatableEntry::make('lines')
                        ->label('')
                        ->schema([
                            Infolists\Components\TextEntry::make('product.code')
                                ->label('SKU')->fontFamily('mono')
                                ->placeholder('—')
                                ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 2]),
                            Infolists\Components\TextEntry::make('description')
                                ->label('Descripción')
                                ->columnSpan(['default' => 1, 'md' => 4, 'xl' => 4]),
                            Infolists\Components\TextEntry::make('quantity')
                                ->label('Cant.')->numeric(decimalPlaces: 2)
                                ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 1]),
                            Infolists\Components\TextEntry::make('unit_cost')
                                ->label('Costo unit.')->money('COP')
                                ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 2]),
                            Infolists\Components\TextEntry::make('tax.code')
                                ->label('Imp.')->placeholder('—')
                                ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 1]),
                            Infolists\Components\TextEntry::make('total')
                                ->label('Total')->money('COP')->weight('semibold')
                                ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 2]),
                        ])
                        ->columns(['default' => 1, 'md' => 6, 'xl' => 12]),
                ]),

            Infolists\Components\Section::make('Totales')
                ->columns(['default' => 2, 'xl' => 5])
                ->schema([
                    Infolists\Components\TextEntry::make('subtotal')->label('Subtotal')->money('COP'),
                    Infolists\Components\TextEntry::make('discount_total')->label('Descuento')->money('COP'),
                    Infolists\Components\TextEntry::make('tax_total')->label('IVA')->money('COP'),
                    Infolists\Components\TextEntry::make('total')->label('TOTAL')->money('COP')->weight('bold')->size('lg'),
                    Infolists\Components\TextEntry::make('payment_status')
                        ->label('Estado pago')
                        ->formatStateUsing(fn (string $state) => PurchaseInvoice::PAYMENT_STATUSES[$state] ?? $state)
                        ->badge()
                        ->color(fn (string $state) => match ($state) {
                            'pendiente' => 'warning', 'parcial' => 'info', 'pagado' => 'success',
                            'vencido' => 'danger', 'cancelada' => 'gray', default => 'gray',
                        }),
                ]),

            Infolists\Components\Section::make('Pagado / Saldo')
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    Infolists\Components\TextEntry::make('paid_amount')->label('Pagado')->money('COP')->weight('semibold'),
                    Infolists\Components\TextEntry::make('balance')
                        ->label('Saldo pendiente')
                        ->state(fn (PurchaseInvoice $record) => $record->balance)
                        ->money('COP')
                        ->weight('semibold'),
                ]),

            Infolists\Components\Section::make('Asiento contable')
                ->visible(fn (PurchaseInvoice $record) => $record->journal_entry_id !== null)
                ->schema([
                    Infolists\Components\TextEntry::make('journalEntry.full_number')
                        ->label('Asiento')
                        ->state(fn (PurchaseInvoice $record) => $record->journalEntry?->fullNumber())
                        ->url(fn (PurchaseInvoice $record) => $record->journalEntry
                            ? route('filament.app.resources.journal-entries.view', $record->journalEntry)
                            : null),
                ]),

            Infolists\Components\Section::make('Notas / concepto')
                ->visible(fn (PurchaseInvoice $record) => $record->notes !== null)
                ->schema([
                    Infolists\Components\TextEntry::make('notes')->label(''),
                ]),
        ]);
    }
}
