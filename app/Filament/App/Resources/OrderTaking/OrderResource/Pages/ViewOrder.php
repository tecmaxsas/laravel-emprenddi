<?php

namespace App\Filament\App\Resources\OrderTaking\OrderResource\Pages;

use App\Filament\App\Resources\OrderTaking\OrderResource;
use App\Filament\App\Resources\SaleInvoiceResource;
use App\Mail\OrderTaking\OrderPdfMail;
use App\Models\OrderTaking\EmailLog;
use App\Models\OrderTaking\Order;
use App\Services\OrderTaking\OrderEngine;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Mail;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    public function getTitle(): string
    {
        return 'Pedido '.$this->record->fullNumber();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('print')
                ->label('PDF')->icon('heroicon-o-printer')->color('gray')
                ->url(fn (Order $r) => route('order-taking.orders.pdf', $r->id))
                ->openUrlInNewTab(),

            Actions\Action::make('email')
                ->label('Enviar por correo')
                ->icon('heroicon-o-paper-airplane')
                ->color('info')
                ->visible(fn () => auth()->user()?->can('order_taking.send_email'))
                ->form([
                    Forms\Components\TextInput::make('to')
                        ->label('Destinatario principal')
                        ->email()->required()
                        ->default(fn (Order $r) => $r->customer?->email),
                    Forms\Components\TagsInput::make('cc')
                        ->label('CC (destinatarios adicionales)')
                        ->placeholder('Enter para agregar')
                        ->helperText('Se envía copia a estos correos.'),
                    Forms\Components\TextInput::make('subject')
                        ->label('Asunto')->required()
                        ->default(fn (Order $r) => "Pedido {$r->fullNumber()} — ".auth()->user()?->company?->name),
                    Forms\Components\Textarea::make('body')
                        ->label('Mensaje (opcional)')
                        ->rows(4)
                        ->placeholder('Adjunto el pedido para su revisión...'),
                ])
                ->action(function (Order $r, array $data) {
                    $company = auth()->user()?->company;
                    $to = trim($data['to']);
                    $cc = array_filter(array_map('trim', $data['cc'] ?? []));

                    try {
                        if (! class_exists(Pdf::class)) {
                            Notification::make()
                                ->danger()
                                ->title('Falta instalar el paquete de PDF')
                                ->body('Ejecuta en la VM: composer install en el container app.')
                                ->persistent()->send();

                            return;
                        }
                        $pdf = Pdf::loadView('order-taking.order-pdf', [
                            'order' => $r->load(['items.product', 'customer', 'priceList', 'seller', 'retentions']),
                            'company' => $company,
                        ]);

                        $mailable = new OrderPdfMail(
                            order: $r,
                            company: $company,
                            subject: $data['subject'],
                            body: $data['body'] ?? '',
                            pdfContent: $pdf->output(),
                        );

                        $mail = Mail::to($to);
                        if (! empty($cc)) {
                            $mail->cc($cc);
                        }
                        $mail->send($mailable);

                        EmailLog::create([
                            'company_id' => $r->company_id,
                            'order_id' => $r->id,
                            'sent_at' => now(),
                            'to_address' => $to,
                            'cc_addresses' => implode(', ', $cc),
                            'subject' => $data['subject'],
                            'sent_by_user_id' => auth()->id(),
                            'status' => 'sent',
                        ]);

                        Notification::make()
                            ->success()
                            ->title('Correo enviado')
                            ->body("Se envió a {$to}".(count($cc) ? ' (+'.count($cc).' CC)' : ''))
                            ->send();
                    } catch (\Throwable $e) {
                        EmailLog::create([
                            'company_id' => $r->company_id,
                            'order_id' => $r->id,
                            'sent_at' => now(),
                            'to_address' => $to,
                            'cc_addresses' => implode(', ', $cc),
                            'subject' => $data['subject'] ?? '',
                            'sent_by_user_id' => auth()->id(),
                            'status' => 'failed',
                            'error_message' => $e->getMessage(),
                        ]);
                        Notification::make()
                            ->danger()->title('No se pudo enviar')->body($e->getMessage())
                            ->persistent()->send();
                    }
                }),

            Actions\Action::make('confirm')
                ->label('Confirmar pedido')
                ->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn (Order $r) => $r->status === Order::STATUS_DRAFT)
                ->requiresConfirmation()
                ->modalDescription('Al confirmar el pedido queda listo para despacho. No podrás editarlo después.')
                ->action(function (Order $r) {
                    $r->update(['status' => Order::STATUS_CONFIRMED]);
                    Notification::make()->success()->title('Pedido confirmado')->send();
                    $this->refreshFormData(['status']);
                }),

            Actions\Action::make('delivery')
                ->label('Registrar despacho')
                ->icon('heroicon-o-truck')->color('warning')
                ->visible(fn (Order $r) => in_array($r->status, [Order::STATUS_CONFIRMED, Order::STATUS_PARTIAL_DELIVERED], true))
                ->form(function (Order $r) {
                    $r->loadMissing('items.product');

                    return [
                        Forms\Components\TextInput::make('delivery_number')
                            ->label('Número de remisión (opcional)')->maxLength(30),
                        Forms\Components\DatePicker::make('delivery_date')
                            ->label('Fecha')->native(false)->default(now())->required(),
                        Forms\Components\Repeater::make('items')
                            ->label('Líneas a despachar')
                            ->schema([
                                Forms\Components\Select::make('order_item_id')
                                    ->label('Producto')->required()->native(false)
                                    ->options(function () use ($r) {
                                        return $r->items
                                            ->filter(fn ($i) => $i->pendingQuantity() > 0)
                                            ->mapWithKeys(fn ($i) => [
                                                $i->id => "{$i->product?->code} — {$i->description} · pendiente: {$i->pendingQuantity()}",
                                            ])->all();
                                    }),
                                Forms\Components\TextInput::make('quantity')
                                    ->label('Cantidad')->numeric()->extraInputAttributes(['onwheel' => 'this.blur()'])->minValue(0.001)->required(),
                            ])
                            ->defaultItems(1)
                            ->columns(2),
                        Forms\Components\Textarea::make('notes')->label('Observaciones')->rows(2),
                    ];
                })
                ->action(function (Order $r, array $data) {
                    try {
                        app(OrderEngine::class)->registerDelivery(
                            $r, $data['items'] ?? [],
                            $data['delivery_number'] ?? null,
                            $data['notes'] ?? null,
                            $data['delivery_date'] ?? null,
                        );
                        Notification::make()->success()->title('Despacho registrado')->send();
                        $this->refreshFormData(['status', 'delivery_status']);
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('Error al despachar')
                            ->body($e->getMessage())->persistent()->send();
                    }
                }),

            // El abono ya no se registra aqui: vive dentro de su despacho, en el
            // panel "Despachos y abonos" de mas abajo. Primero se despacha,
            // despues se abona contra esa entrega.

            // La factura ya no sale del pedido completo: cada despacho se
            // factura aparte desde el panel "Despachos y abonos".

            Actions\Action::make('openInvoice')
                ->label(fn (Order $r) => 'Factura '.$r->saleInvoice?->fullNumber())
                ->icon('heroicon-o-document-currency-dollar')
                ->color('gray')
                ->visible(fn (Order $r) => $r->isInvoiced())
                ->url(fn (Order $r) => SaleInvoiceResource::getUrl('view', ['record' => $r->sale_invoice_id])),

            Actions\Action::make('close')
                ->label('Cerrar con pendientes')
                ->icon('heroicon-o-archive-box-arrow-down')
                ->color('warning')
                ->visible(fn (Order $r) => in_array($r->status, [
                    Order::STATUS_CONFIRMED,
                    Order::STATUS_PARTIAL_DELIVERED,
                ], true) && auth()->user()?->can('order_taking.manage'))
                ->modalHeading('Cerrar el pedido dejando lo que falta')
                ->modalDescription(function (Order $r) {
                    $pendientes = $r->unidadesPendientes();

                    return $pendientes > 0
                        ? sprintf(
                            'Quedan %s unidades sin despachar. El pedido deja de estar en curso, '
                            .'pero lo pendiente SIGUE contando en el informe de no entregas y en el '
                            .'consolidado mensual: cerrar no borra el faltante, solo deja de '
                            .'esperarlo.',
                            rtrim(rtrim(number_format($pendientes, 2, ',', '.'), '0'), ','),
                        )
                        : 'Este pedido no tiene unidades pendientes. Si ya se despachó todo, '
                            .'no hace falta cerrarlo a mano.';
                })
                ->form([
                    Forms\Components\Textarea::make('close_reason')
                        ->label('¿Por qué se cierra con faltantes?')
                        ->placeholder('Sin existencias y el cliente ya no lo quiere')
                        ->required()
                        ->rows(2)
                        ->helperText('Es lo que explica después por qué esa venta no se hizo.'),
                ])
                ->modalSubmitActionLabel('Cerrar pedido')
                ->action(function (Order $r, array $data) {
                    try {
                        app(OrderEngine::class)->cerrarConPendientes($r, $data['close_reason'] ?? '');
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('No se pudo cerrar')
                            ->body($e->getMessage())->persistent()->send();

                        return;
                    }

                    Notification::make()->success()
                        ->title('Pedido cerrado')
                        ->body('Lo pendiente sigue en el informe de no entregas.')
                        ->send();

                    $this->refreshFormData(['status', 'delivery_status']);
                }),

            Actions\Action::make('reopen')
                ->label('Reabrir pedido')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->visible(fn (Order $r) => $r->estaCerrado()
                    && auth()->user()?->can('order_taking.manage'))
                ->requiresConfirmation()
                ->modalDescription('Vuelve a quedar en curso y admite despachos otra vez. '
                    .'El motivo del cierre se conserva como historia.')
                ->action(function (Order $r) {
                    try {
                        app(OrderEngine::class)->reabrir($r);
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('No se pudo reabrir')
                            ->body($e->getMessage())->persistent()->send();

                        return;
                    }

                    Notification::make()->success()->title('Pedido reabierto')->send();
                    $this->refreshFormData(['status', 'delivery_status']);
                }),

            Actions\Action::make('cancel')
                ->label('Anular')
                ->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (Order $r) => $r->status !== Order::STATUS_CANCELLED
                    && auth()->user()?->can('order_taking.manage'))
                ->requiresConfirmation()
                ->action(function (Order $r) {
                    $r->update(['status' => Order::STATUS_CANCELLED]);
                    Notification::make()->success()->title('Pedido anulado')->send();
                    $this->refreshFormData(['status']);
                }),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Cabecera')
                ->columns(4)
                ->schema([
                    Infolists\Components\TextEntry::make('full_number')
                        ->label('Número')
                        ->state(fn ($record) => $record->fullNumber())
                        ->fontFamily('mono')->weight('bold'),
                    Infolists\Components\TextEntry::make('order_date')->label('Fecha')->date('Y-m-d'),
                    Infolists\Components\TextEntry::make('delivery_date_expected')
                        ->label('Entrega esperada')->date('Y-m-d')->placeholder('—'),
                    Infolists\Components\TextEntry::make('status')
                        ->label('Estado')->badge()
                        ->formatStateUsing(fn ($state) => Order::STATUSES[$state] ?? (string) $state)
                        ->color(fn ($state) => match ($state) {
                            'draft' => 'gray', 'confirmed' => 'info',
                            'partial_delivered' => 'warning', 'fully_delivered' => 'success',
                            'cancelled' => 'danger', default => 'gray',
                        }),
                    Infolists\Components\TextEntry::make('customer.name')->label('Cliente')->columnSpan(2),
                    Infolists\Components\TextEntry::make('customer.document_number')->label('NIT / Documento')->fontFamily('mono'),
                    Infolists\Components\TextEntry::make('priceList.name')->label('Lista de precios')->badge()->color('info')->placeholder('—'),
                    Infolists\Components\TextEntry::make('customer.address')->label('Dirección')->columnSpan(2)->placeholder('—'),
                    Infolists\Components\TextEntry::make('customer.city')->label('Ciudad')->placeholder('—'),
                    Infolists\Components\TextEntry::make('customer.payment_terms')->label('Forma de pago')->placeholder('—'),
                    Infolists\Components\TextEntry::make('customer.delivery_horario')->label('Horario recibo')->columnSpan(2)->placeholder('—'),
                    Infolists\Components\TextEntry::make('seller.name')->label('Vendedor')->placeholder('—'),
                    Infolists\Components\TextEntry::make('notes')->label('Notas')->columnSpanFull()->placeholder('—'),
                    Infolists\Components\TextEntry::make('saleInvoice')
                        ->label('Facturado con')
                        ->state(fn (Order $record) => $record->invoiceNumbers())
                        ->badge()->color('success')
                        ->visible(fn (Order $record) => $record->invoiceNumbers() !== []),
                ]),

            Infolists\Components\Section::make('Líneas')
                ->schema([
                    Infolists\Components\RepeatableEntry::make('items')
                        ->hiddenLabel()
                        ->schema([
                            Infolists\Components\TextEntry::make('product.code')->label('SKU')->fontFamily('mono')->columnSpan(1)->placeholder('—'),
                            Infolists\Components\TextEntry::make('description')->label('Descripción')->columnSpan(3),
                            Infolists\Components\TextEntry::make('quantity_ordered')->label('Pedido')->columnSpan(1),
                            Infolists\Components\TextEntry::make('quantity_delivered')->label('Entregado')->columnSpan(1)->color('success'),
                            Infolists\Components\TextEntry::make('unit_price_at_public')->label('Precio')->money('COP')->columnSpan(2),
                            Infolists\Components\TextEntry::make('total')->label('Total')->money('COP')->weight('semibold')->columnSpan(2),
                        ])->columns(10),
                ]),

            Infolists\Components\Section::make('Retenciones')
                ->description('Anticipo de impuesto que el cliente le consigna a la DIAN en nuestro nombre. No es saldo por cobrar: se descuenta del neto a pagar.')
                ->visible(fn (Order $record) => $record->retentions()->exists())
                ->schema([
                    Infolists\Components\RepeatableEntry::make('retentions')
                        ->hiddenLabel()
                        ->schema([
                            Infolists\Components\TextEntry::make('tax_code')->label('Código')->fontFamily('mono')->columnSpan(2),
                            Infolists\Components\TextEntry::make('tax_name')->label('Retención')->columnSpan(4),
                            Infolists\Components\TextEntry::make('base_amount')->label('Base')->money('COP')->columnSpan(2),
                            Infolists\Components\TextEntry::make('rate')->label('Tarifa')
                                ->state(fn ($record) => $record->rateLabel().' %')->columnSpan(1),
                            Infolists\Components\TextEntry::make('amount')->label('Retenido')->money('COP')
                                ->weight('semibold')->color('warning')->columnSpan(3),
                        ])->columns(12),
                ]),

            Infolists\Components\Section::make('Totales')
                ->columns(4)
                ->schema([
                    Infolists\Components\TextEntry::make('subtotal')->label('Subtotal')->money('COP'),
                    Infolists\Components\TextEntry::make('tax_total')->label('IVA')->money('COP'),
                    Infolists\Components\TextEntry::make('total')->label('Total')->money('COP')->weight('bold'),
                    Infolists\Components\TextEntry::make('retention_total')->label('Retenciones')->money('COP')
                        ->color('warning')
                        ->visible(fn (Order $record) => (float) $record->retention_total > 0),
                    Infolists\Components\TextEntry::make('net_payable')->label('Neto a pagar')->money('COP')
                        ->weight('bold')->color('success'),
                    Infolists\Components\TextEntry::make('paid_amount')->label('Pagado')->money('COP')->color('success'),
                    Infolists\Components\TextEntry::make('balance')->label('Saldo')->money('COP')->color('warning')->weight('bold'),
                    Infolists\Components\TextEntry::make('payment_status')->label('Pago')->badge()
                        ->formatStateUsing(fn ($state) => Order::PAYMENT_STATUSES[$state] ?? (string) $state)
                        ->color(fn ($state) => match ($state) {
                            'pendiente' => 'gray', 'parcial' => 'warning', 'pagado' => 'success', default => 'gray',
                        }),
                ]),
        ]);
    }
}
