<?php

namespace App\Filament\App\Resources\SupportDocumentResource\Pages;

use App\Filament\App\Resources\SupportDocumentResource;
use App\Models\PurchaseInvoice;
use App\Services\Purchases\PurchaseInvoiceEngine;
use App\Support\CashSessionGate;
use App\Support\PaymentAccountResolver;
use App\Support\PaymentMethodOptions;
use Filament\Actions;
use Filament\Forms;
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
                    'Vas a contabilizar el documento soporte %s con un neto a pagar de $ %s. Se generará el asiento contable y los movimientos de inventario. No podrás editarlo después.',
                    $record->fullNumber(),
                    number_format(self::netoAPagar($record), 2, ',', '.'),
                ))
                ->modalSubmitActionLabel('Contabilizar')
                // Igual que en la factura de compra: quien ya pagó lo dice
                // aquí, sin ir después a la pestaña de pagos.
                ->fillForm(fn (PurchaseInvoice $record) => [
                    'pagar_ahora' => false,
                    'amount' => self::netoAPagar($record),
                    'date' => now()->toDateString(),
                    'payment_method' => 'cash',
                ])
                ->form([
                    Forms\Components\Toggle::make('pagar_ahora')
                        ->label('Registrar el pago ahora')
                        ->visible(fn () => (bool) auth()->user()?->can('purchases.pay'))
                        ->disabled(fn () => ! CashSessionGate::hasOpenSession())
                        ->helperText(fn () => CashSessionGate::hasOpenSession()
                            ? 'Si ya le pagaste al proveedor. Si es a crédito, déjalo apagado.'
                            : 'Para registrar el pago hay que tener una caja abierta. Ábrela desde el POS, '
                                .'o contabiliza ahora y registra el pago después en la pestaña «Pagos».')
                        ->live(),

                    Forms\Components\Select::make('payment_method')
                        ->label('Medio de pago')
                        ->options(fn () => PaymentMethodOptions::para())
                        ->native(false)
                        ->required()
                        ->visible(fn (Forms\Get $get) => (bool) $get('pagar_ahora')),

                    Forms\Components\TextInput::make('amount')
                        ->label('Valor pagado')
                        ->numeric()
                        ->extraInputAttributes(['onwheel' => 'this.blur()'])
                        ->prefix('$')
                        ->minValue(0.01)
                        ->maxValue(fn (PurchaseInvoice $record) => self::netoAPagar($record))
                        ->required()
                        ->visible(fn (Forms\Get $get) => (bool) $get('pagar_ahora'))
                        ->helperText('El neto, ya descontadas las retenciones. Puedes registrar un abono parcial.'),

                    Forms\Components\DatePicker::make('date')
                        ->label('Fecha del pago')
                        ->required()
                        ->visible(fn (Forms\Get $get) => (bool) $get('pagar_ahora')),

                    Forms\Components\TextInput::make('reference')
                        ->label('Referencia')
                        ->maxLength(100)
                        ->helperText('Número de transferencia, cheque, etc.')
                        ->visible(fn (Forms\Get $get) => (bool) $get('pagar_ahora')),
                ])
                ->action(fn (PurchaseInvoice $record, array $data) => $this->contabilizar($record, $data)),
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function contabilizar(PurchaseInvoice $record, array $data): void
    {
        $motor = app(PurchaseInvoiceEngine::class);

        try {
            $document = $motor->post($record);
        } catch (\Throwable $e) {
            Notification::make()
                ->danger()
                ->title('Error al contabilizar')
                ->body($e->getMessage())
                ->persistent()
                ->send();

            return;
        }

        $pagado = false;

        if (($data['pagar_ahora'] ?? false) && auth()->user()?->can('purchases.pay')) {
            try {
                $cuenta = PaymentAccountResolver::forMethod($data['payment_method']);

                if (! $cuenta) {
                    throw new \RuntimeException('Ese medio de pago no tiene cuenta contable configurada.');
                }

                $motor->addPayment($document, [
                    'amount' => round((float) $data['amount'], 2),
                    'date' => $data['date'],
                    'payment_method' => $data['payment_method'],
                    'reference' => $data['reference'] ?? null,
                    'account_id' => $cuenta,
                ]);
                $pagado = true;
            } catch (\Throwable $e) {
                // El documento SÍ quedó contabilizado: se dice, para que nadie
                // lo repita completo.
                Notification::make()
                    ->warning()
                    ->title('Se contabilizó, pero el pago no se registró')
                    ->body($e->getMessage().' Regístralo desde la pestaña «Pagos».')
                    ->persistent()
                    ->send();
            }
        }

        if ($pagado || ! ($data['pagar_ahora'] ?? false)) {
            Notification::make()
                ->success()
                ->title($pagado ? 'Documento soporte contabilizado y pagado' : 'Documento soporte contabilizado')
                ->body("Asiento {$document->journalEntry?->fullNumber()} creado.")
                ->send();
        }

        // Recarga la ficha: la pestaña «Pagos» solo existe ya contabilizado.
        $this->redirect(SupportDocumentResource::getUrl('view', ['record' => $record]));
    }

    /**
     * El neto, sumado desde lo guardado y no desde la cabecera: los borradores
     * anteriores a esta corrección quedaron con la cabecera en $0.
     */
    protected static function netoAPagar(PurchaseInvoice $record): float
    {
        return round((float) $record->lines()->sum('total') - (float) $record->retentions()->sum('amount'), 2);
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

            Infolists\Components\Section::make('Retenciones')
                ->visible(fn (PurchaseInvoice $record) => $record->retentions()->exists())
                ->schema([
                    Infolists\Components\RepeatableEntry::make('retentions')
                        ->label('')
                        ->schema([
                            Infolists\Components\TextEntry::make('tax_name')->label('Retención'),
                            Infolists\Components\TextEntry::make('base_amount')->label('Base')->money('COP'),
                            Infolists\Components\TextEntry::make('rate')->label('Tarifa')
                                ->formatStateUsing(fn ($state) => rtrim(rtrim(number_format((float) $state, 4, ',', '.'), '0'), ',').' %'),
                            Infolists\Components\TextEntry::make('amount')->label('Valor retenido')->money('COP')->weight('semibold'),
                        ])
                        ->columns(['default' => 2, 'xl' => 4]),
                ]),

            Infolists\Components\Section::make('Totales')
                ->columns(['default' => 2, 'xl' => 4])
                ->schema([
                    Infolists\Components\TextEntry::make('subtotal')->label('Subtotal')->money('COP'),
                    Infolists\Components\TextEntry::make('discount_total')->label('Descuento')->money('COP'),
                    Infolists\Components\TextEntry::make('tax_total')->label('IVA')->money('COP'),
                    Infolists\Components\TextEntry::make('total')->label('TOTAL')->money('COP')->weight('bold')->size('lg'),
                    Infolists\Components\TextEntry::make('retention_total')->label('Retenciones')->money('COP'),
                    Infolists\Components\TextEntry::make('net_payable')->label('NETO A PAGAR')->money('COP')->weight('bold')->size('lg'),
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
