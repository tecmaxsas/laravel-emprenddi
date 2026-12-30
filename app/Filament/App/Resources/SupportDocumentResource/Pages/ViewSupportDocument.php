<?php

namespace App\Filament\App\Resources\SupportDocumentResource\Pages;

use App\Filament\App\Resources\SupportDocumentResource;
use App\Models\PurchaseInvoice;
use App\Models\SupportDocumentNote;
use App\Services\Dian\DianDocumentDownloader;
use App\Services\Dian\SupportDocumentSender;
use App\Services\Dian\SupportDocumentUblBuilder;
use App\Services\Purchases\PurchaseInvoiceEngine;
use App\Services\Purchases\SupportDocumentNoteEngine;
use App\Services\Purchases\SupportDocumentNumberer;
use App\Support\CashSessionGate;
use App\Support\PaymentAccountResolver;
use App\Support\PaymentMethodOptions;
use Filament\Actions;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\DB;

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

            Actions\Action::make('enviarDian')
                ->label(fn (PurchaseInvoice $record) => $record->dian_status ? 'Reenviar a la DIAN' : 'Enviar a la DIAN')
                ->icon('heroicon-o-paper-airplane')
                ->color('info')
                ->visible(fn (PurchaseInvoice $record) => $record->isPosted()
                    && $record->dian_status !== PurchaseInvoice::DIAN_ACCEPTED
                    && ! ($record->dian_status === PurchaseInvoice::DIAN_SENT && $record->cufe)
                    && auth()->user()?->can('support_documents.post'))
                ->requiresConfirmation()
                ->modalHeading('Enviar documento soporte a la DIAN')
                ->modalDescription(fn (PurchaseInvoice $record) => $this->resumenDelEnvio($record))
                ->modalSubmitActionLabel('Enviar')
                ->action(fn (PurchaseInvoice $record) => $this->conLaDian(
                    fn () => app(SupportDocumentSender::class)->send($record), $record)),

            Actions\Action::make('consultarDian')
                ->label('Consultar estado')
                ->icon('heroicon-o-magnifying-glass')
                ->color('info')
                ->visible(fn (PurchaseInvoice $record) => $record->dian_status === PurchaseInvoice::DIAN_SENT
                    && $record->cufe
                    && auth()->user()?->can('support_documents.post'))
                ->action(fn (PurchaseInvoice $record) => $this->conLaDian(
                    fn () => app(SupportDocumentSender::class)->consultar($record), $record)),

            Actions\Action::make('pdfDian')
                ->label('PDF de la DIAN')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (PurchaseInvoice $record) => $record->dian_status === PurchaseInvoice::DIAN_ACCEPTED)
                ->action(function (PurchaseInvoice $record) {
                    try {
                        $pdf = app(DianDocumentDownloader::class)->pdf($record);

                        return response()->streamDownload(fn () => print($pdf['contents']), $pdf['filename']);
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('No se pudo descargar')->body($e->getMessage())->send();
                    }
                }),

            Actions\Action::make('notaAjuste')
                ->label('Nota de ajuste')
                ->icon('heroicon-o-document-minus')
                ->color('warning')
                ->visible(fn (PurchaseInvoice $record) => $record->isPosted()
                    && $record->dian_status === PurchaseInvoice::DIAN_ACCEPTED
                    && ! app(SupportDocumentNoteEngine::class)->enCurso($record)
                    && auth()->user()?->can('support_documents.post'))
                ->modalHeading('Nota de ajuste a la DIAN')
                ->modalDescription('Es la única forma de anular o corregir un documento soporte ya aceptado. '
                    .'Se envía de una vez y, al aceptarla la DIAN, se contabiliza. No se puede deshacer.')
                ->modalSubmitActionLabel('Enviar a la DIAN')
                ->fillForm(fn (PurchaseInvoice $record) => ['lineas' => $this->lineasAjustables($record)])
                ->form([
                    Forms\Components\Select::make('motivo')
                        ->label('Motivo')
                        ->options(SupportDocumentNote::REASONS)
                        ->native(false)->required()->live()
                        ->helperText(fn (Forms\Get $get) => match ((int) $get('motivo')) {
                            SupportDocumentNote::ANULACION => 'Anula todo el documento: reversa el asiento y saca del inventario lo que entró.',
                            SupportDocumentNote::DEVOLUCION => 'Escribe cuánto se devuelve de cada línea. Lo de inventario sale de la sede.',
                            3, 4, 5 => 'Escribe cuánto se REBAJA, no el precio nuevo. La DIAN no recibe notas que aumenten el valor.',
                            default => null,
                        }),
                    Forms\Components\Repeater::make('lineas')
                        ->label('Líneas')
                        ->visible(fn (Forms\Get $get) => filled($get('motivo'))
                            && (int) $get('motivo') !== SupportDocumentNote::ANULACION)
                        ->addable(false)->deletable(false)->reorderable(false)
                        ->columns(['default' => 1, 'sm' => 4])
                        ->schema([
                            Forms\Components\Hidden::make('line_id'),
                            Forms\Components\TextInput::make('detalle')->label('Línea')
                                ->disabled()->dehydrated(false)->columnSpan(['default' => 1, 'sm' => 2]),
                            Forms\Components\TextInput::make('quantity')->label('Cantidad')
                                ->numeric()->minValue(0)
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->helperText('Vacío = no se ajusta'),
                            Forms\Components\TextInput::make('unit_value')->label('Rebaja por unidad, sin IVA')
                                ->numeric()->minValue(0)->prefix('$')
                                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                                ->visible(fn (Forms\Get $get) => (int) $get('../../motivo') !== SupportDocumentNote::DEVOLUCION),
                        ]),
                    Forms\Components\Textarea::make('notas')
                        ->label('Explicación (opcional)')
                        ->minLength(15)->maxLength(5000)->rows(2)
                        ->helperText('Viaja a la DIAN. Mínimo 15 caracteres.'),
                ])
                ->action(fn (PurchaseInvoice $record, array $data) => $this->conLaNota(
                    fn () => app(SupportDocumentNoteEngine::class)->emitir(
                        $record, (int) $data['motivo'], array_values($data['lineas'] ?? []), $data['notas'] ?? null), $record)),

            Actions\Action::make('terminarNota')
                ->label('Terminar nota')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (PurchaseInvoice $record) => $record->isPosted()
                    && app(SupportDocumentNoteEngine::class)->enCurso($record)
                    && auth()->user()?->can('support_documents.post'))
                ->requiresConfirmation()
                ->modalHeading('Terminar la nota de ajuste')
                ->modalDescription('Quedó a medias. Se consulta o se reenvía la misma nota, con su mismo número, y si la DIAN la aceptó se contabiliza.')
                ->modalSubmitActionLabel('Continuar')
                ->action(fn (PurchaseInvoice $record) => $this->conLaNota(function () use ($record) {
                    $motor = app(SupportDocumentNoteEngine::class);
                    $nota = $motor->enCurso($record) ?? throw new \RuntimeException('Ya no hay ninguna nota pendiente.');

                    return $motor->reintentar($nota);
                }, $record)),

            Actions\Action::make('pdfNota')
                ->label('PDF de la nota')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (PurchaseInvoice $record) => $this->notasDe($record)->contains(fn ($n) => $n->isAccepted()))
                ->fillForm(fn (PurchaseInvoice $record) => ['nota' => $this->notasDe($record)->first(fn ($n) => $n->isAccepted())?->id])
                ->form([
                    Forms\Components\Select::make('nota')->label('Nota')->native(false)->required()
                        ->options(fn (PurchaseInvoice $record) => $this->notasDe($record)
                            ->filter(fn ($n) => $n->isAccepted())
                            ->mapWithKeys(fn ($n) => [$n->id => $n->fullNumber().' — '.$n->reasonLabel()])->all()),
                ])
                ->modalSubmitActionLabel('Descargar')
                ->action(function (PurchaseInvoice $record, array $data) {
                    try {
                        $pdf = app(DianDocumentDownloader::class)->pdf($this->notasDe($record)->firstWhere('id', (int) $data['nota'])
                            ?? throw new \RuntimeException('Esa nota no es de este documento.'));

                        return response()->streamDownload(fn () => print($pdf['contents']), $pdf['filename']);
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('No se pudo descargar')->body($e->getMessage())->send();
                    }
                }),

            // Sin esto, uno rechazado por un dato de las líneas no tenía salida.
            Actions\Action::make('corregir')
                ->label('Corregir')
                ->icon('heroicon-o-pencil-square')
                ->color('warning')
                ->visible(fn (PurchaseInvoice $record) => $record->isPosted()
                    && ! in_array($record->dian_status, [PurchaseInvoice::DIAN_ACCEPTED, PurchaseInvoice::DIAN_SENT], true)
                    && auth()->user()?->can('support_documents.post'))
                ->disabled(fn (PurchaseInvoice $record) => app(PurchaseInvoiceEngine::class)->porQueNoSePuedeEditar($record) !== null)
                ->tooltip(fn (PurchaseInvoice $record) => app(PurchaseInvoiceEngine::class)->porQueNoSePuedeEditar($record))
                ->requiresConfirmation()
                ->modalHeading('Devolver a borrador para corregirlo')
                ->modalDescription('Se deshacen el asiento y LOS PAGOS. Conserva su número. Después hay que '
                    .'contabilizarlo y registrar el pago otra vez.')
                ->modalSubmitActionLabel('Devolver a borrador')
                ->action(function (PurchaseInvoice $record) {
                    try {
                        app(PurchaseInvoiceEngine::class)->prepararParaEditar($record);
                        $this->redirect(SupportDocumentResource::getUrl('edit', ['record' => $record]));
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('No se puede corregir')
                            ->body($e->getMessage())->persistent()->send();
                    }
                }),
        ];
    }

    /** Lo que se va a reportar, o lo que falta para poder hacerlo. */
    protected function resumenDelEnvio(PurchaseInvoice $record): string
    {
        $faltan = app(SupportDocumentUblBuilder::class)->faltantes($record, now());

        if ($faltan !== []) {
            return 'Todavía no se puede enviar. '.implode(' ', $faltan);
        }

        $pesos = fn ($v) => '$ '.number_format((float) $v, 2, ',', '.');
        $ica = (float) $record->retentions->where('tax_type', 'ica_withholding')->sum('amount');

        return sprintf('%s de %s por %s, con %s en retenciones. Una vez aceptado no se puede editar.',
            $record->fullNumber(),
            $record->supplier?->name,
            $pesos($record->total),
            $pesos((float) $record->retention_total - $ica),
        ).($ica > 0 ? ' El ReteICA de '.$pesos($ica).' no se reporta: la DIAN no lo recibe en este documento.' : '');
    }

    /** Las notas ya enviadas, la más reciente primero. */
    protected function notasDe(PurchaseInvoice $record): \Illuminate\Support\Collection
    {
        return SupportDocumentNote::query()->where('purchase_invoice_id', $record->id)
            ->whereNotNull('dian_status')->latest('id')->get();
    }

    /** @return list<array<string, mixed>> */
    protected function lineasAjustables(PurchaseInvoice $record): array
    {
        $disponible = app(SupportDocumentNoteEngine::class)->disponible($record);

        return $record->lines
            ->filter(fn ($l) => ($disponible[$l->id] ?? 0) > 0)
            ->map(fn ($l) => [
                'line_id' => $l->id,
                'detalle' => sprintf('%s — %s und., $ %s por ajustar', $l->description,
                    rtrim(rtrim(number_format((float) $l->quantity, 2, ',', '.'), '0'), ','),
                    number_format($disponible[$l->id], 2, ',', '.')),
                'quantity' => null,
                'unit_value' => null,
            ])->values()->all();
    }

    /** @param  callable(): array{ok: bool, message: string}  $llamada */
    protected function conLaNota(callable $llamada, PurchaseInvoice $record): void
    {
        $this->conLaDian($llamada, $record, 'Nota de ajuste aceptada', 'La nota de ajuste no quedó lista');
    }

    /** @param  callable(): array{ok: bool, message: string}  $llamada */
    protected function conLaDian(
        callable $llamada,
        PurchaseInvoice $record,
        string $siAcepta = 'Aceptado por la DIAN',
        string $siNo = 'La DIAN no ha aceptado el documento',
    ): void {
        try {
            $r = $llamada();
            $ok = $r['ok'];
            $mensaje = $r['message'];
        } catch (\Throwable $e) {
            $ok = false;
            $mensaje = $e->getMessage();
        }

        $aviso = Notification::make()
            ->title($ok ? $siAcepta : $siNo)
            ->body($mensaje);

        ($ok ? $aviso->success() : $aviso->danger()->persistent())->send();

        $this->redirect(SupportDocumentResource::getUrl('view', ['record' => $record]));
    }

    /** @param  array<string, mixed>  $data */
    protected function contabilizar(PurchaseInvoice $record, array $data): void
    {
        $motor = app(PurchaseInvoiceEngine::class);

        try {
            // Juntos: si contabilizar falla, el número de la resolución no se gasta.
            $document = DB::transaction(function () use ($motor, $record) {
                app(SupportDocumentNumberer::class)->asignarResolucion($record);

                return $motor->post($record);
            });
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

            Infolists\Components\Section::make('DIAN')
                ->visible(fn (PurchaseInvoice $record) => $record->dian_status !== null)
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    Infolists\Components\TextEntry::make('dian_status')
                        ->label('Estado')
                        ->formatStateUsing(fn (string $state) => PurchaseInvoice::DIAN_STATUSES[$state] ?? $state)
                        ->badge()
                        ->color(fn (string $state) => match ($state) {
                            'accepted' => 'success', 'rejected' => 'danger', default => 'warning',
                        }),
                    Infolists\Components\TextEntry::make('dian_sent_at')->label('Enviado')->dateTime('Y-m-d H:i'),
                    Infolists\Components\TextEntry::make('cufe')
                        ->label('CUDS')
                        ->visible(fn (PurchaseInvoice $record) => filled($record->cufe))
                        ->url(fn (PurchaseInvoice $record) => $record->qr_url, shouldOpenInNewTab: true)
                        ->copyable()
                        ->columnSpanFull(),
                    Infolists\Components\TextEntry::make('dian_error_message')
                        ->label('Lo que respondió')
                        ->visible(fn (PurchaseInvoice $record) => filled($record->dian_error_message))
                        ->columnSpanFull(),
                ]),

            Infolists\Components\Section::make('Notas de ajuste')
                ->visible(fn (PurchaseInvoice $record) => $this->notasDe($record)->isNotEmpty())
                ->schema([
                    Infolists\Components\RepeatableEntry::make('notas_ajuste')
                        ->label('')
                        ->state(fn (PurchaseInvoice $record) => $this->notasDe($record)->map(fn (SupportDocumentNote $n) => [
                            'numero' => $n->fullNumber(),
                            'motivo' => $n->reasonLabel(),
                            'total' => $n->total,
                            'estado' => $n->isAccepted() && ! $n->applied_at
                                ? 'Aceptada, falta contabilizar'
                                : (PurchaseInvoice::DIAN_STATUSES[$n->dian_status] ?? $n->dian_status),
                            'respuesta' => $n->dian_error_message,
                        ])->all())
                        ->schema([
                            Infolists\Components\TextEntry::make('numero')->label('Número')->fontFamily('mono'),
                            Infolists\Components\TextEntry::make('motivo')->label('Motivo'),
                            Infolists\Components\TextEntry::make('total')->label('Valor')->money('COP'),
                            Infolists\Components\TextEntry::make('estado')->label('Estado')->badge()
                                ->color(fn (?string $state) => match ($state) {
                                    'Aceptado por DIAN' => 'success', 'Rechazado' => 'danger', default => 'warning',
                                }),
                            Infolists\Components\TextEntry::make('respuesta')->label('Lo que respondió')
                                ->placeholder('—')->columnSpanFull(),
                        ])
                        ->columns(['default' => 2, 'xl' => 4]),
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
