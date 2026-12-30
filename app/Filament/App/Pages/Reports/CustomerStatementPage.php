<?php

namespace App\Filament\App\Pages\Reports;

use App\Mail\CustomerStatementMail;
use App\Models\CustomerAdvance;
use App\Models\CustomerStatementShare;
use App\Models\Payment;
use App\Models\SaleInvoice;
use App\Models\ThirdParty;
use App\Services\Sales\CustomerAdvanceEditor;
use App\Services\Sales\CustomerAdvanceService;
use App\Services\Sales\CustomerStatement;
use App\Services\Sales\PaymentDeleter;
use App\Services\Sales\PaymentEditor;
use App\Support\PaymentMethodOptions;
use App\Support\WhatsappNumero;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms;
use Filament\Forms\Components\Component;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hoja de cuenta de un cliente: sus movimientos y el saldo despues de cada uno.
 *
 * Responde la pregunta que el reporte de cartera no responde: no "cuanto me
 * deben en total" sino "de donde sale lo que este cliente me debe".
 */
class CustomerStatementPage extends Page implements HasActions, HasForms
{
    use InteractsWithActions, InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-user-circle';

    protected static ?string $navigationLabel = 'Estado de cuenta';

    protected static ?string $navigationGroup = 'Reportes operativos';

    protected static ?string $title = 'Estado de cuenta del cliente';

    protected static ?int $navigationSort = 41;

    protected static string $view = 'filament.app.pages.reports.customer-statement';

    /** @var array<string, mixed> */
    public ?array $filters = [];

    /** @var array<string, mixed>|null */
    public ?array $statement = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('reports.accounts_receivable');
    }

    public function mount(): void
    {
        $this->form->fill([
            'third_party_id' => null,
            'from' => null,
            'to' => null,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->statePath('filters')
            ->schema([
                Forms\Components\Grid::make(3)->schema([
                    Forms\Components\Select::make('third_party_id')
                        ->label('Cliente')
                        ->placeholder('Busca por nombre o documento')
                        ->searchable()
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn () => $this->generate())
                        ->getSearchResultsUsing(fn (string $search) => ThirdParty::query()
                            ->where('company_id', auth()->user()?->company_id)
                            ->where('is_customer', true)
                            ->where(function ($q) use ($search) {
                                $q->where('name', 'ilike', "%{$search}%")
                                    ->orWhere('document_number', 'like', "%{$search}%");
                            })
                            ->orderBy('name')
                            ->limit(40)
                            ->get()
                            ->mapWithKeys(fn (ThirdParty $t) => [$t->id => $t->document_number.' — '.$t->name])
                            ->all())
                        ->getOptionLabelUsing(function ($value) {
                            $t = ThirdParty::find($value);

                            return $t ? $t->document_number.' — '.$t->name : null;
                        }),

                    Forms\Components\DatePicker::make('from')
                        ->label('Desde')
                        ->live()
                        ->afterStateUpdated(fn () => $this->generate())
                        ->helperText('Vacío = desde el principio.'),

                    Forms\Components\DatePicker::make('to')
                        ->label('Hasta')
                        ->live()
                        ->afterStateUpdated(fn () => $this->generate()),
                ]),
            ]);
    }

    public function generate(): void
    {
        $customer = $this->customer();

        if (! $customer) {
            $this->statement = null;

            return;
        }

        $this->statement = app(CustomerStatement::class)->build(
            $customer,
            $this->filters['from'] ?? null,
            $this->filters['to'] ?? null,
        );
    }

    /** Modal para mandar la hoja por correo, con el saldo ya en el cuerpo. */
    public function sendEmailAction(): Action
    {
        return Action::make('sendEmail')
            ->label('Enviar por correo')
            ->icon('heroicon-o-envelope')
            ->color('primary')
            ->modalHeading('Enviar el estado de cuenta')
            ->modalSubmitActionLabel('Enviar')
            ->fillForm(fn () => [
                'to' => $this->customer()?->email,
                'subject' => 'Estado de cuenta — '.(auth()->user()?->company?->name ?? ''),
                'body' => $this->defaultEmailBody(),
            ])
            ->form([
                Forms\Components\TextInput::make('to')
                    ->label('Para')
                    ->required()
                    ->helperText('Varias direcciones separadas por coma.'),
                Forms\Components\TextInput::make('subject')
                    ->label('Asunto')
                    ->required(),
                Forms\Components\Textarea::make('body')
                    ->label('Mensaje')
                    ->rows(5)
                    ->required(),
            ])
            ->action(fn (array $data) => $this->sendByEmail($data));
    }

    /**
     * Compartir la hoja por WhatsApp.
     *
     * No manda el PDF: manda un enlace. Dos razones —adjuntar un archivo exige
     * un API de WhatsApp que la empresa no tiene, y un enlace se abre en el
     * celular sin descargar nada y muestra el saldo del día en que se abre, no
     * el del día en que se envió—.
     *
     * El envío lo hace el usuario desde su propio WhatsApp Web: aquí solo se
     * arma el mensaje y se abre la conversación.
     */
    public function shareWhatsappAction(): Action
    {
        return Action::make('shareWhatsapp')
            ->label('Compartir por WhatsApp')
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('success')
            ->modalHeading('Enviar el estado de cuenta por WhatsApp')
            ->modalDescription('Se abre tu WhatsApp Web con el mensaje listo. El cliente recibe un '
                .'enlace donde ve su cuenta actualizada, sin descargar nada.')
            ->modalSubmitActionLabel('Abrir WhatsApp')
            ->fillForm(fn () => [
                'phone' => $this->defaultWhatsappNumber(),
                'days' => CustomerStatementShare::DIAS_POR_DEFECTO,
            ])
            ->form([
                Forms\Components\TextInput::make('phone')
                    ->label('Número de WhatsApp')
                    ->tel()
                    ->required()
                    ->maxLength(25)
                    ->placeholder('3105551234')
                    ->helperText('Se sugiere el del tercero, pero puedes cambiarlo para mandarlo a otro '
                        .'número. Si escribes 10 dígitos se asume Colombia; para otro país incluye el '
                        .'indicativo.'),

                Forms\Components\Select::make('days')
                    ->label('El enlace caduca en')
                    ->options([
                        7 => '7 días',
                        15 => '15 días',
                        30 => '30 días',
                        90 => '90 días',
                    ])
                    ->default(CustomerStatementShare::DIAS_POR_DEFECTO)
                    ->native(false)
                    ->required()
                    ->helperText('Después de esa fecha el enlace deja de funcionar. Es información '
                        .'financiera del cliente viajando por un chat que se puede reenviar.'),
            ])
            ->action(fn (array $data) => $this->shareByWhatsapp($data));
    }

    /** @param  array<string, mixed>  $data */
    public function shareByWhatsapp(array $data): void
    {
        $customer = $this->customer();

        if (! $customer) {
            Notification::make()->warning()->title('Elige un cliente primero')->send();

            return;
        }

        $numero = $this->normalizarWhatsapp((string) $data['phone']);

        if (! $numero) {
            Notification::make()->danger()
                ->title('Número inválido')
                ->body('Escribe solo dígitos, con indicativo si es de otro país.')
                ->send();

            return;
        }

        $enlace = CustomerStatementShare::paraCliente(
            $customer,
            $this->filters['from'] ?? null,
            $this->filters['to'] ?? null,
            $numero,
            (int) $data['days'],
        );

        $this->generate();

        $mensaje = rawurlencode($this->whatsappMessage($customer, $enlace->publicUrl()));

        // Se abre en otra pestaña porque el usuario ya tiene WhatsApp Web
        // abierto: mandarlo en la misma le haría perder la pantalla.
        $this->js('window.open('.json_encode("https://wa.me/{$numero}?text={$mensaje}").', "_blank")');

        Notification::make()->success()
            ->title('Enlace generado')
            ->body('Se abrió WhatsApp con el mensaje listo. El enlace caduca el '
                .$enlace->expires_at->format('d/m/Y').'.')
            ->send();
    }

    /** El texto que va en el chat, con el saldo ya adentro. */
    public function whatsappMessage(ThirdParty $customer, string $enlace): string
    {
        $empresa = auth()->user()?->company?->name ?? '';
        $saldo = (float) ($this->statement['due'] ?? 0);
        $nombre = Str::of($customer->name)->trim()->explode(' ')->first();

        $situacion = match (true) {
            abs($saldo) <= 0.01 => 'A la fecha no registra saldo pendiente.',
            $saldo < 0 => 'A la fecha tiene un saldo a favor de $'
                .number_format(abs($saldo), 0, ',', '.').'.',
            default => 'A la fecha su saldo pendiente es de $'
                .number_format($saldo, 0, ',', '.').'.',
        };

        return "Hola {$nombre}, le compartimos su estado de cuenta con {$empresa}.\n\n"
            ."{$situacion}\n\n"
            ."Puede consultarlo aquí:\n{$enlace}";
    }

    /** El teléfono del tercero, priorizando el celular. */
    public function defaultWhatsappNumber(): ?string
    {
        $cliente = $this->customer();

        return $cliente?->mobile ?: $cliente?->phone;
    }

    /**
     * El número en el formato que espera wa.me.
     *
     * La regla vive en `WhatsappNumero`: estaba también en el catálogo público
     * y las dos copias ya se habían separado.
     */
    protected function normalizarWhatsapp(string $telefono): ?string
    {
        return WhatsappNumero::para($telefono);
    }

    /**
     * Registrar plata que el cliente abona por adelantado.
     *
     * Vive aqui porque es donde se mira la cuenta del cliente: se ve el saldo,
     * se recibe el abono y se ve el efecto de una vez.
     */
    /**
     * Borrar un cobro sin salir del estado de cuenta.
     *
     * La hoja del cliente es donde se descubre el error —«este abono no es
     * mío», «esto está dos veces»—, y hasta ahora desde ahí no se podía hacer
     * nada: tocaba anotar el número de factura, irse a buscarla y entrar a sus
     * pagos. Con el cliente al teléfono, eso no pasa: se deja para después y
     * se queda así.
     *
     * Las reglas NO se escriben aquí: las aplica `PaymentDeleter`, el mismo
     * que usan las pantallas de factura de venta y de compra. Lo único propio
     * es desde dónde se invoca. Entre ellas, la que importa: un cobro de un
     * turno ya cerrado no se borra, porque dejaría ese arqueo descuadrado para
     * siempre.
     */
    public function deletePaymentAction(): Action
    {
        return Action::make('deletePayment')
            ->label('Borrar cobro')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Borrar este cobro')
            ->modalDescription(function (array $arguments) {
                $pago = $this->pagoDe($arguments);

                if (! $pago) {
                    return 'El cobro ya no existe.';
                }

                $razon = app(PaymentDeleter::class)->motivoParaNoBorrar($pago);

                if ($razon) {
                    return $razon;
                }

                // Qué arrastra: un cobro no se borra solo. Quien confirma
                // tiene derecho a saberlo antes, no después.
                return implode(' ', app(PaymentDeleter::class)->consecuencias($pago));
            })
            ->form([
                Forms\Components\TextInput::make('motivo')
                    ->label('Motivo')
                    ->helperText('Queda escrito en el cobro borrado. Es lo único que va a explicar '
                        .'esto cuando alguien lo revise dentro de tres meses.')
                    ->maxLength(200),
            ])
            ->action(function (array $arguments, array $data) {
                $pago = $this->pagoDe($arguments);

                if (! $pago) {
                    Notification::make()->warning()->title('El cobro ya no existe')->send();

                    return;
                }

                try {
                    app(PaymentDeleter::class)->delete($pago, $data['motivo'] ?? null);
                    $this->generate();

                    Notification::make()->success()->title('Cobro borrado')->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('No se pudo borrar el cobro')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();
                }
            });
    }

    /**
     * Corregir un cobro.
     *
     * La regla —que no se edita en sitio sino que se reemplaza, y por que—
     * vive en PaymentEditor, porque las pantallas de pagos de ventas y de
     * compras necesitan exactamente la misma y ya se habia escrito dos veces.
     */
    public function editPaymentAction(): Action
    {
        return Action::make('editPayment')
            ->label('Corregir cobro')
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->modalHeading('Corregir este cobro')
            ->modalDescription('El cobro se reemplaza: se borra el actual, se reversa su asiento '
                .'y se registra uno nuevo con estos datos. Así el asiento, la factura y el arqueo '
                .'quedan coherentes.')
            ->fillForm(function (array $arguments) {
                $pago = $this->pagoDe($arguments);

                return [
                    'amount' => $pago ? (float) $pago->amount : 0,
                    'date' => $pago?->date?->toDateString() ?? now()->toDateString(),
                    'payment_method' => $pago?->payment_method ?? 'cash',
                    'reference' => $pago?->reference,
                ];
            })
            ->form([
                Forms\Components\TextInput::make('amount')
                    ->label('Valor')
                    ->numeric()
                    ->extraInputAttributes(['onwheel' => 'this.blur()'])
                    ->minValue(1)
                    ->prefix('$')
                    ->required(),
                Forms\Components\DatePicker::make('date')
                    ->label('Fecha')
                    ->required(),
                Forms\Components\Select::make('payment_method')
                    ->label('Forma de pago')
                    ->options(fn () => PaymentMethodOptions::para())
                    ->native(false)
                    ->required(),
                Forms\Components\TextInput::make('reference')
                    ->label('Referencia')
                    ->helperText('Número de consignación, recibo, etc.'),
            ])
            ->action(function (array $arguments, array $data) {
                $pago = $this->pagoDe($arguments);

                if (! $pago) {
                    Notification::make()->warning()->title('El cobro ya no existe')->send();

                    return;
                }

                try {
                    app(PaymentEditor::class)->replace($pago, $data);
                    $this->generate();

                    Notification::make()->success()->title('Cobro corregido')->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('No se pudo corregir el cobro')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();
                }
            });
    }

    /**
     * Borrar un abono o anticipo registrado desde aquí.
     *
     * Los abonos de «Registrar abono» no son cobros de una factura sino plata
     * que se reparte entre lo que el cliente debe, así que no tenían ningún
     * botón: un abono mal digitado se quedaba para siempre. Las reglas —qué se
     * deshace y cuándo no se puede— viven en CustomerAdvanceEditor.
     */
    public function deleteAdvanceAction(): Action
    {
        return Action::make('deleteAdvance')
            ->label('Borrar')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => 'Borrar este '
                .mb_strtolower($this->abonoDe($arguments)?->etiquetaDelTipo() ?? 'abono'))
            ->modalDescription(function (array $arguments) {
                $abono = $this->abonoDe($arguments);

                if (! $abono) {
                    return 'El abono ya no existe.';
                }

                $editor = app(CustomerAdvanceEditor::class);

                if ($razon = $editor->motivoParaNoTocar($abono)) {
                    return 'No se puede borrar: '.$razon;
                }

                return implode(' ', $editor->consecuencias($abono));
            })
            ->modalSubmitActionLabel('Sí, borrar')
            ->form([
                Forms\Components\TextInput::make('motivo')
                    ->label('Motivo')
                    ->placeholder('Ej. Se registró dos veces')
                    ->helperText('Queda en la bitácora y en los cobros reversados.')
                    ->maxLength(200),
            ])
            ->action(function (array $arguments, array $data) {
                $abono = $this->abonoDe($arguments);

                if (! $abono) {
                    Notification::make()->warning()->title('El abono ya no existe')->send();

                    return;
                }

                try {
                    app(CustomerAdvanceEditor::class)->delete($abono, $data['motivo'] ?? null);
                    $this->generate();

                    Notification::make()->success()
                        ->title($abono->etiquetaDelTipo().' borrado')
                        ->body('Los saldos de las facturas y la caja se actualizaron.')
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()->danger()
                        ->title('No se pudo borrar')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();
                }
            });
    }

    /**
     * Corregir un abono o anticipo: se borra y se vuelve a registrar con los
     * datos nuevos, y se reparte otra vez entre lo que el cliente debe.
     */
    public function editAdvanceAction(): Action
    {
        return Action::make('editAdvance')
            ->label('Corregir')
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->modalHeading(fn (array $arguments) => 'Corregir este '
                .mb_strtolower($this->abonoDe($arguments)?->etiquetaDelTipo() ?? 'abono'))
            ->modalDescription(function (array $arguments) {
                $abono = $this->abonoDe($arguments);

                if ($abono && ($razon = app(CustomerAdvanceEditor::class)->motivoParaNoTocar($abono))) {
                    return 'No se puede corregir: '.$razon;
                }

                return 'Se reemplaza: el actual se borra (sus cobros se reversan) y se registra uno '
                    .'nuevo con estos datos, que se vuelve a aplicar a lo que el cliente debe.';
            })
            ->modalSubmitActionLabel('Guardar la corrección')
            ->fillForm(function (array $arguments) {
                $abono = $this->abonoDe($arguments);

                return [
                    'amount' => $abono ? (float) $abono->amount : 0,
                    'date' => $abono?->date?->toDateString() ?? now()->toDateString(),
                    'payment_method' => $abono?->payment_method ?: 'cash',
                    'reference' => $abono?->reference,
                    'notes' => $abono?->notes,
                ];
            })
            ->form($this->camposDelDinero())
            ->action(function (array $arguments, array $data) {
                $abono = $this->abonoDe($arguments);

                if (! $abono) {
                    Notification::make()->warning()->title('El abono ya no existe')->send();

                    return;
                }

                try {
                    $nuevo = app(CustomerAdvanceEditor::class)->replace($abono, $data);
                    $this->generate();

                    Notification::make()->success()
                        ->title($nuevo->etiquetaDelTipo().' corregido')
                        ->body('Quedó en $'.number_format((float) $nuevo->amount, 0, ',', '.')
                            .'. Los saldos de las facturas y la caja se actualizaron.')
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()->danger()
                        ->title('No se pudo corregir')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();
                }
            });
    }

    /** El abono que la fila del estado de cuenta está señalando. */
    protected function abonoDe(array $arguments): ?CustomerAdvance
    {
        $id = (int) ($arguments['advance'] ?? 0);

        return $id
            ? CustomerAdvance::query()->where('company_id', auth()->user()?->company_id)->find($id)
            : null;
    }

    /**
     * La pestaña en la que se está: movimientos o ventas.
     *
     * El estado de cuenta responde «cuánto debe»; las ventas responden «qué le
     * hemos vendido». Son dos preguntas distintas sobre el mismo cliente y
     * hasta ahora la segunda obligaba a irse al listado de facturas y filtrar.
     */
    public string $pestana = 'movimientos';

    public function verPestana(string $cual): void
    {
        $this->pestana = in_array($cual, ['movimientos', 'ventas'], true) ? $cual : 'movimientos';
    }

    /**
     * Las facturas del cliente, de la más reciente a la más antigua.
     *
     * Con lo pagado y el saldo de cada una, que es lo que convierte un listado
     * en algo útil: ver de un vistazo cuáles quedaron a medio cobrar.
     *
     * @return Collection<int, SaleInvoice>
     */
    public function getVentasDelClienteProperty()
    {
        $cliente = $this->customer();

        if (! $cliente) {
            return collect();
        }

        return SaleInvoice::query()
            ->where('company_id', $cliente->company_id)
            ->where('third_party_id', $cliente->id)
            ->where('status', '!=', SaleInvoice::STATUS_DRAFT)
            ->when($this->filters['from'] ?? null, fn ($q, $v) => $q->whereDate('date', '>=', $v))
            ->when($this->filters['to'] ?? null, fn ($q, $v) => $q->whereDate('date', '<=', $v))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(500)
            ->get();
    }

    /** El cobro que la fila del estado de cuenta esta señalando. */
    protected function pagoDe(array $arguments): ?Payment
    {
        $id = (int) ($arguments['payment'] ?? 0);

        if (! $id) {
            return null;
        }

        return Payment::query()
            ->where('company_id', auth()->user()?->company_id)
            ->find($id);
    }

    /**
     * REGISTRAR ABONO: plata contra una deuda que ya existe.
     *
     * Se llamaba «Registrar anticipo» y eso era parte del problema. Casi
     * siempre lo que el cliente trae es un abono —viene a pagar lo que debe—,
     * y llamarlo anticipo hacia que despues leyera «saldo a favor» por un
     * dinero con el que lo unico que hizo fue bajar su deuda.
     */
    public function registerAdvanceAction(): Action
    {
        return Action::make('registerAdvance')
            ->label('Registrar abono')
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->modalHeading('Registrar un abono del cliente')
            ->modalDescription('Se aplica de una a lo que debe: primero al saldo más antiguo y luego a '
                .'las facturas, de la más vieja a la más nueva. Si sobra, queda a favor.')
            ->modalSubmitActionLabel('Registrar abono')
            ->fillForm(fn () => ['date' => now()->toDateString(), 'payment_method' => 'cash'])
            ->form($this->camposDelDinero())
            ->action(fn (array $data) => $this->registrarDinero($data, CustomerAdvance::ABONO));
    }

    /**
     * REGISTRAR ANTICIPO: plata por una compra que todavia no existe.
     *
     * Enlace aparte y no una casilla dentro del anterior: son dos gestos
     * distintos del mostrador —«vengo a abonar» y «dejo esto para encargar
     * algo»— y mezclarlos en una casilla que casi nadie lee es volver al
     * problema que se esta arreglando.
     *
     * Este SI queda a favor, a proposito, hasta que haya una venta que lo
     * consuma.
     */
    public function registerPrepaymentAction(): Action
    {
        return Action::make('registerPrepayment')
            ->label('Registrar anticipo')
            ->icon('heroicon-o-arrow-trending-up')
            ->color('info')
            ->modalHeading('Registrar un anticipo del cliente')
            ->modalDescription('Para una compra que todavía no existe. NO baja lo que el cliente debe '
                .'hoy: queda como saldo a favor hasta que se le facture.')
            ->modalSubmitActionLabel('Registrar anticipo')
            ->fillForm(fn () => ['date' => now()->toDateString(), 'payment_method' => 'cash'])
            ->form($this->camposDelDinero())
            ->action(fn (array $data) => $this->registrarDinero($data, CustomerAdvance::ANTICIPO));
    }

    /**
     * Los campos son los mismos para los dos: lo que cambia es que se hace
     * con la plata, no que se le pregunta a quien la recibe.
     *
     * @return list<Component>
     */
    protected function camposDelDinero(): array
    {
        return [
            Forms\Components\TextInput::make('amount')
                ->label('Valor')
                ->numeric()
                ->extraInputAttributes(['onwheel' => 'this.blur()'])
                ->minValue(1)
                ->prefix('$')
                ->required(),
            Forms\Components\DatePicker::make('date')
                ->label('Fecha')
                ->required(),
            Forms\Components\Select::make('payment_method')
                ->label('Forma de pago')
                // Las de la empresa, no las de fabrica: si el cliente paga por
                // Nequi y solo aparece «Otro», el arqueo deja de cuadrar contra
                // el extracto.
                ->options(fn () => PaymentMethodOptions::para())
                ->native(false)
                ->required(),
            Forms\Components\TextInput::make('reference')
                ->label('Referencia')
                ->helperText('Número de consignación, recibo, etc.'),
            Forms\Components\Textarea::make('notes')
                ->label('Observaciones')
                ->rows(2),
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function registrarDinero(array $data, string $tipo): void
    {
        $customer = $this->customer();

        if (! $customer) {
            Notification::make()->warning()->title('Elige un cliente primero')->send();

            return;
        }

        try {
            $servicio = app(CustomerAdvanceService::class);
            $servicio->register($customer, [...$data, 'kind' => $tipo]);
            $this->generate();

            $aFavor = $servicio->availableBalance($customer->fresh());

            Notification::make()->success()
                ->title($tipo === CustomerAdvance::ANTICIPO ? 'Anticipo registrado' : 'Abono registrado')
                ->body(match (true) {
                    $tipo === CustomerAdvance::ANTICIPO => 'Queda como saldo a favor hasta que se le facture.',
                    $aFavor > 0.01 => 'Se aplicó a lo que debía. Sobraron $'
                        .number_format($aFavor, 0, ',', '.').' a favor.',
                    default => 'Se aplicó completo a lo que debía.',
                })
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->danger()
                ->title('No se pudo registrar')
                ->body($e->getMessage())
                ->persistent()
                ->send();
        }
    }

    public function downloadPdf(): ?StreamedResponse
    {
        $customer = $this->customer();

        if (! $customer) {
            Notification::make()->warning()->title('Elige un cliente primero')->send();

            return null;
        }

        $pdf = $this->buildPdf($customer);
        $nombre = 'estado-cuenta-'.Str::slug($customer->name).'.pdf';

        return response()->streamDownload(fn () => print ($pdf), $nombre);
    }

    /** @param  array<string, mixed>  $data */
    public function sendByEmail(array $data): void
    {
        $customer = $this->customer();

        if (! $customer) {
            Notification::make()->warning()->title('Elige un cliente primero')->send();

            return;
        }

        $destinatarios = collect(explode(',', (string) $data['to']))
            ->map(fn ($c) => trim($c))
            ->filter(fn ($c) => filter_var($c, FILTER_VALIDATE_EMAIL))
            ->values();

        if ($destinatarios->isEmpty()) {
            Notification::make()->danger()
                ->title('Ningún correo válido')
                ->body('Revisa las direcciones: se separan con coma.')
                ->send();

            return;
        }

        try {
            $this->generate();

            Mail::to($destinatarios->all())->send(new CustomerStatementMail(
                $customer,
                auth()->user()?->company,
                $data['subject'],
                $data['body'],
                (float) ($this->statement['due'] ?? 0),
                $this->buildPdf($customer),
            ));

            Notification::make()->success()
                ->title('Estado de cuenta enviado')
                ->body($destinatarios->implode(', '))
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->danger()
                ->title('No se pudo enviar')
                ->body($e->getMessage())
                ->persistent()
                ->send();
        }
    }

    /** Asunto y cuerpo por defecto del correo, ya con el saldo. */
    public function defaultEmailBody(): string
    {
        $saldo = (float) ($this->statement['due'] ?? 0);

        if (abs($saldo) <= 0.01) {
            return "Buen día,\n\nAdjuntamos su estado de cuenta. A la fecha no registra saldo pendiente.\n\nGracias.";
        }

        if ($saldo < 0) {
            return "Buen día,\n\nAdjuntamos su estado de cuenta. A la fecha tiene un saldo a favor de $"
                .number_format(abs($saldo), 0, ',', '.')."\n\nGracias.";
        }

        return "Buen día,\n\nAdjuntamos su estado de cuenta. A la fecha su saldo pendiente es de $"
            .number_format($saldo, 0, ',', '.')."\n\nQuedamos atentos.";
    }

    protected function customer(): ?ThirdParty
    {
        $id = $this->filters['third_party_id'] ?? null;

        return $id
            ? ThirdParty::query()->where('company_id', auth()->user()?->company_id)->find($id)
            : null;
    }

    protected function buildPdf(ThirdParty $customer): string
    {
        $datos = app(CustomerStatement::class)->build(
            $customer,
            $this->filters['from'] ?? null,
            $this->filters['to'] ?? null,
        );

        return Pdf::loadView('sales.customer-statement-pdf', [
            ...$datos,
            'company' => auth()->user()?->company,
        ])->setPaper('letter')->output();
    }
}
