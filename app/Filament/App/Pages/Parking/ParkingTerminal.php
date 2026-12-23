<?php

namespace App\Filament\App\Pages\Parking;

use App\Models\Account;
use App\Models\CashRegisterSession;
use App\Models\Location;
use App\Models\Parking\ParkingLot;
use App\Models\Parking\ParkingSession;
use App\Models\Parking\ParkingSpace;
use App\Models\Parking\VehicleType;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\Tax;
use App\Models\ThirdParty;
use App\Services\Cash\CashSessionCloser;
use App\Services\Cash\CashSessionSummary;
use App\Services\Parking\ParkingBillingEngine;
use App\Services\Parking\ParkingProductProvisioner;
use App\Services\Parking\ParkingSessionEngine;
use App\Services\Sales\QuickCustomer;
use App\Support\ClockFormat;
use App\Support\ModuleGate;
use App\Support\PaymentAccountResolver;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

/**
 * Terminal unificado de parqueadero estilo POS.
 *
 * Una sola pantalla: el operario elige parqueadero, ve el mapa de espacios
 * por zona y opera con clic sobre los tiles (entrada al hacer clic en uno
 * libre, salida al hacer clic en uno ocupado) o con un input de escaneo
 * (QR del ticket o placa) que tambien dispara las modales correspondientes.
 *
 * El estado de la modal se controla con $mode:
 *   idle    sin modal
 *   entry   capturando datos para crear sesion en el espacio seleccionado
 *   exit    mostrando cobro de la sesion activa seleccionada
 *
 * Las paginas antiguas ParkingEntry y ParkingExit quedan accesibles por URL
 * pero ocultas del sidebar — esta es la nueva pantalla principal.
 */
class ParkingTerminal extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationLabel = 'Terminal';

    protected static ?string $navigationGroup = 'Parqueadero';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'parking';

    protected static ?string $title = 'Terminal de Parqueadero';

    protected static string $view = 'filament.app.pages.parking.terminal';

    public ?int $parkingLotId = null;

    public string $scanInput = '';

    /** idle | entry | exit | direct */
    public string $mode = 'idle';

    /**
     * Cobro directo: placa + valor, sin entrada registrada. Los datos del
     * pago (medio, cliente, tipo de factura) van en $exitForm, igual que en
     * la salida, para no duplicar el bloque de cobro ni el modal de cliente.
     */
    public array $directForm = [];

    /** La factura rapida cobra un parqueo suelto. */
    public const DIRECTO_PARQUEO = 'parqueo';

    /** O una venta de productos, sin vehiculo de por medio. */
    public const DIRECTO_PRODUCTOS = 'productos';

    public ?int $selectedSpaceId = null;

    public ?int $activeSessionId = null;

    public array $entryForm = [];

    public array $exitForm = [];

    public ?array $quote = null;

    public ?int $printTicketId = null;

    /** Items adicionales agregados a la salida (productos/servicios) */
    public array $exitExtras = [];

    public string $extraSearch = '';

    /**
     * Correccion de placa: el editor esta cerrado hasta que el operario lo
     * abre, para que no compita con el boton de cobrar.
     */
    public bool $editandoPlaca = false;

    public string $placaCorregida = '';

    public string $motivoCorreccion = '';

    /** Cierre de caja: modal + inputs */
    public bool $showCloseSessionModal = false;

    public float $closingCounted = 0.0;

    public string $closingNotes = '';

    public static function canAccess(): bool
    {
        if (! ModuleGate::active('parking')) {
            return false;
        }

        return (bool) auth()->user()?->can('parking.use');
    }

    public function mount(): void
    {
        $companyId = auth()->user()?->company_id;
        $this->parkingLotId = ParkingLot::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('id')
            ->value('id');
        $this->resetEntryForm();
        $this->resetExitForm();
        $this->resetDirectForm();
    }

    /* ------------------------------------------------------------------ */
    /*  Properties computadas para la vista */
    /* ------------------------------------------------------------------ */

    public function getLotsProperty()
    {
        return ParkingLot::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'default_invoice_kind']);
    }

    public function getCurrentLotProperty(): ?ParkingLot
    {
        return $this->parkingLotId
            ? ParkingLot::query()
                ->where('company_id', auth()->user()?->company_id)
                ->find($this->parkingLotId)
            : null;
    }

    public function getVehicleTypesProperty()
    {
        return VehicleType::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('active', true)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'icon', 'code']);
    }

    public function getSpacesByZoneProperty(): array
    {
        if (! $this->parkingLotId) {
            return [];
        }

        // Orden natural: "M-2" antes de "M-10" (SQL ORDER BY seria lexicografico
        // y pondria M-10 antes de M-2 porque compara caracter por caracter).
        $spaces = ParkingSpace::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('parking_lot_id', $this->parkingLotId)
            ->with(['vehicleType:id,name,code', 'activeSession:id,parking_space_id,plate,entry_at'])
            ->get()
            ->sort(function ($a, $b) {
                $zoneA = (string) ($a->zone ?? '');
                $zoneB = (string) ($b->zone ?? '');
                if ($zoneA !== $zoneB) {
                    return strcmp($zoneA, $zoneB);
                }

                return strnatcasecmp((string) $a->code, (string) $b->code);
            })
            ->values();

        return $spaces
            ->groupBy(fn ($space) => $space->zone ?: 'Sin zona')
            ->all();
    }

    public function getActiveWithoutSpaceProperty()
    {
        if (! $this->parkingLotId) {
            return collect();
        }

        return ParkingSession::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('parking_lot_id', $this->parkingLotId)
            ->where('status', ParkingSession::STATUS_ACTIVE)
            ->whereNull('parking_space_id')
            ->orderByDesc('entry_at')
            ->limit(20)
            ->get(['id', 'plate', 'vehicle_type_id', 'entry_at', 'parking_membership_id']);
    }

    public function getOccupancyStatsProperty(): array
    {
        if (! $this->parkingLotId) {
            return ['total' => 0, 'free' => 0, 'occupied' => 0, 'other' => 0];
        }
        $counts = ParkingSpace::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('parking_lot_id', $this->parkingLotId)
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status')
            ->all();
        $total = array_sum($counts);

        return [
            'total' => $total,
            'free' => (int) ($counts[ParkingSpace::STATUS_FREE] ?? 0),
            'occupied' => (int) ($counts[ParkingSpace::STATUS_OCCUPIED] ?? 0),
            'other' => $total - (int) ($counts[ParkingSpace::STATUS_FREE] ?? 0)
                              - (int) ($counts[ParkingSpace::STATUS_OCCUPIED] ?? 0),
        ];
    }

    public function getOpenCashSessionProperty(): ?CashRegisterSession
    {
        return CashRegisterSession::query()
            ->where('cashier_user_id', auth()->id())
            ->where('status', CashRegisterSession::STATUS_OPEN)
            ->latest('opened_at')
            ->first();
    }

    public function getSessionTotalsProperty(): ?array
    {
        $session = $this->openCashSession;
        if (! $session) {
            return null;
        }

        return app(CashSessionSummary::class)->compute($session);
    }

    public function openCloseSessionModal(): void
    {
        $session = $this->openCashSession;
        if (! $session) {
            Notification::make()->title('No hay caja abierta')->danger()->send();

            return;
        }
        $this->closingCounted = 0.0;
        $this->closingNotes = '';
        $this->showCloseSessionModal = true;
    }

    public function closeCloseSessionModal(): void
    {
        $this->showCloseSessionModal = false;
    }

    public function closeCashSession(): void
    {
        $session = $this->openCashSession;
        if (! $session) {
            Notification::make()->title('No hay caja abierta')->danger()->send();

            return;
        }
        if (! auth()->user()->can('pos.cash_close')) {
            Notification::make()->title('Sin permiso para cerrar caja')->danger()->send();

            return;
        }

        try {
            $result = app(CashSessionCloser::class)->close(
                $session,
                (float) ($this->closingCounted ?? 0),
                $this->closingNotes,
            );
        } catch (\Throwable $e) {
            Notification::make()
                ->title('No se pudo cerrar la caja')
                ->body($e->getMessage())
                ->danger()->persistent()->send();

            return;
        }

        $this->showCloseSessionModal = false;
        $this->closingCounted = 0.0;
        $this->closingNotes = '';

        // Invalidar el cache de las magic properties para que el banner del
        // turno y los stats se re-rendericen con el estado nuevo (sin turno).
        unset(
            $this->openCashSession,
            $this->sessionTotals,
        );

        // Respetar el setting blind_cash_close: cajeros no admin solo ven "cerrada".
        $company = auth()->user()?->company;
        $blindClose = (bool) data_get($company?->settings, 'pos.blind_cash_close', false)
            && ! auth()->user()->hasAnyRole(['admin', 'manager']);

        if ($blindClose) {
            Notification::make()->title('Caja cerrada')->success()->send();

            return;
        }

        Notification::make()
            ->title('Caja cerrada')
            ->body(sprintf(
                'Esperado $%s · Contado $%s · Diferencia $%s',
                number_format($result['expected'], 2),
                number_format($result['counted'], 2),
                number_format($result['difference'], 2),
            ))
            ->{$result['difference'] === 0.0 ? 'success' : 'warning'}()
            ->send();
    }

    public function getSelectedSpaceProperty(): ?ParkingSpace
    {
        return $this->selectedSpaceId
            ? ParkingSpace::query()
                ->where('company_id', auth()->user()?->company_id)
                ->find($this->selectedSpaceId)
            : null;
    }

    public function getActiveSessionProperty(): ?ParkingSession
    {
        if (! $this->activeSessionId) {
            return null;
        }

        return ParkingSession::query()
            ->where('company_id', auth()->user()?->company_id)
            ->with(['vehicleType:id,name', 'parkingLot:id,name', 'parkingMembership:id,name,end_date'])
            ->find($this->activeSessionId);
    }

    public function getPaymentMethodOptionsProperty(): array
    {
        $companyId = auth()->user()?->company_id;
        $configured = PaymentMethod::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('name')
            ->pluck('name', 'code')->all();
        if (! empty($configured)) {
            return $configured;
        }

        return [
            'cash' => 'Efectivo',
            'card' => 'Tarjeta',
            'transfer' => 'Transferencia',
            'credit' => 'A crédito',
        ];
    }

    public function getAccountOptionsProperty(): array
    {
        $companyId = auth()->user()?->company_id;

        return Account::query()
            ->where('company_id', $companyId)
            ->where('accepts_movements', true)->where('active', true)
            ->where(function ($q) {
                $q->where('code', 'like', '11%')->orWhere('code', 'like', '12%');
            })
            ->orderBy('code')->limit(50)->get()
            ->mapWithKeys(fn ($a) => [$a->id => "{$a->code} — {$a->name}"])
            ->all();
    }

    /* ------------------------------------------------------------------ */
    /*  Reset helpers */
    /* ------------------------------------------------------------------ */

    protected function resetEntryForm(): void
    {
        $this->entryForm = [
            'vehicle_type_id' => VehicleType::query()
                ->where('company_id', auth()->user()?->company_id)
                ->where('active', true)
                ->where('code', VehicleType::CODE_CAR)
                ->value('id'),
            'plate' => '',
            'notes' => null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /*  Extras (productos/servicios adicionales) */
    /* ------------------------------------------------------------------ */

    public function getProductSearchResultsProperty()
    {
        $q = trim($this->extraSearch);
        if (strlen($q) < 2) {
            return collect();
        }
        $companyId = (int) (auth()->user()?->company_id ?? 0);
        if (! $companyId) {
            return collect();
        }

        return Product::query()
            ->where('company_id', $companyId)  // defense in depth — no confiar solo en el scope
            ->where('is_sellable', true)
            ->where('active', true)
            ->where('code', '!=', ParkingProductProvisioner::CODE)
            ->where(function ($builder) use ($q) {
                $builder->where('name', 'ilike', "%{$q}%")
                    ->orWhere('code', 'ilike', "%{$q}%");
            })
            ->orderBy('name')->limit(12)
            ->get(['id', 'code', 'name', 'default_sale_price', 'default_sale_tax_id']);
    }

    public function addExtra(int $productId): void
    {
        // Si ya esta en la lista, solo incrementa cantidad
        foreach ($this->exitExtras as $i => $extra) {
            if ((int) $extra['product_id'] === $productId) {
                $this->exitExtras[$i]['quantity']++;
                $this->extraSearch = '';

                return;
            }
        }

        // Solo productos de la misma empresa del usuario
        $product = Product::query()
            ->where('id', $productId)
            ->where('company_id', auth()->user()?->company_id)
            ->first();
        if (! $product) {
            return;
        }
        $tax = $product->default_sale_tax_id
            ? Tax::query()
                ->where('company_id', auth()->user()?->company_id)
                ->find($product->default_sale_tax_id)
            : null;

        $this->exitExtras[] = [
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => (float) $product->default_sale_price,
            'tax_id' => $tax?->id,
            'tax_rate' => $tax ? (float) $tax->rate : 0,
        ];
        $this->extraSearch = '';
    }

    public function removeExtra(int $index): void
    {
        if (! isset($this->exitExtras[$index])) {
            return;
        }
        unset($this->exitExtras[$index]);
        $this->exitExtras = array_values($this->exitExtras);
    }

    public function adjustExtraQty(int $index, int $delta): void
    {
        if (! isset($this->exitExtras[$index])) {
            return;
        }
        $new = max(1, (int) $this->exitExtras[$index]['quantity'] + $delta);
        $this->exitExtras[$index]['quantity'] = $new;
    }

    public function getExtrasTotalProperty(): float
    {
        return array_sum(array_map(
            fn ($e) => (int) ($e['quantity'] ?? 0) * (float) ($e['unit_price'] ?? 0),
            $this->exitExtras,
        ));
    }

    public function getGrandTotalProperty(): float
    {
        return round($this->parkingAmount + $this->extrasTotal, 2);
    }

    /**
     * Lo que se cobra por el parqueo: el valor que digito el cajero o, si no
     * digito nada, el que calcula la tarifa.
     */
    public function getParkingAmountProperty(): float
    {
        return $this->amountOverride() ?? (float) ($this->quote['amount'] ?? 0);
    }

    /**
     * El valor digitado a mano en la salida. Null si la casilla esta vacia
     * (se cobra lo calculado) o si la sesion la cubre una mensualidad: ahi
     * el parqueo no se factura y un valor escrito no tendria a donde ir.
     */
    protected function amountOverride(): ?float
    {
        $raw = $this->exitForm['amount_override'] ?? null;
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        if (! empty($this->quote['membership'])) {
            return null;
        }

        return max(0.0, round((float) $raw, 2));
    }

    /* ------------------------------------------------------------------ */

    protected function resetExitForm(): void
    {
        // El cajero no elige cuenta: la decide el metodo de pago. Solo se
        // prellena por si el negocio lleva contabilidad y quiere cambiarla.
        $defaultAccount = PaymentAccountResolver::forMethod('cash');

        $this->exitForm = [
            'payment_method' => 'cash',
            // Con cuanto paga el cliente. Opcional: si el cajero no lo digita,
            // el cobro se registra igual y sin vuelto.
            'cash_received' => null,
            'account_id' => $defaultAccount,
            'invoice_kind' => $this->currentLot?->default_invoice_kind ?: 'pos',
            'third_party_id' => null,
            'third_party_label' => null,
            'cancel_reason' => '',
            // Valor del parqueo digitado a mano. Vacio = el de la tarifa.
            'amount_override' => null,
        ];
    }

    protected function resetDirectForm(): void
    {
        $this->directForm = [
            // De que es la factura: un parqueo suelto o una venta de
            // productos. El parqueadero vende mas cosas que parqueo, y hasta
            // ahora la unica forma de cobrarlas era colgarlas de la salida de
            // un carro; sin carro, se cobraban por fuera del sistema.
            'tipo' => self::DIRECTO_PARQUEO,
            'plate' => '',
            'amount' => null,
            'vehicle_type_id' => VehicleType::query()
                ->where('company_id', auth()->user()?->company_id)
                ->where('active', true)
                ->where('code', VehicleType::CODE_CAR)
                ->value('id'),
            'notes' => null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /*  Acciones del operario */
    /* ------------------------------------------------------------------ */

    public function changeLot(int $lotId): void
    {
        $this->parkingLotId = $lotId;
        $this->closeModal();
    }

    /**
     * Click sobre un tile del mapa. Resuelve si abre modal de entrada o de
     * salida segun el estado del espacio.
     */
    public function selectSpace(int $spaceId): void
    {
        $companyId = auth()->user()?->company_id;
        $space = ParkingSpace::query()
            ->where('company_id', $companyId)
            ->where('id', $spaceId)
            ->where('parking_lot_id', $this->parkingLotId)
            ->first();
        if (! $space) {
            return;
        }

        $this->selectedSpaceId = $space->id;

        if ($space->isFree()) {
            $this->mode = 'entry';
            $this->resetEntryForm();
            $this->activeSessionId = null;
            $this->quote = null;

            return;
        }

        if ($space->status === ParkingSpace::STATUS_OCCUPIED) {
            $session = ParkingSession::query()
                ->where('company_id', $companyId)
                ->where('parking_space_id', $space->id)
                ->where('status', ParkingSession::STATUS_ACTIVE)
                ->latest('entry_at')
                ->first();
            if (! $session) {
                $this->notify('warning', 'Espacio en estado inconsistente',
                    'El espacio está marcado como ocupado pero no hay sesión activa. Anula o ajusta el estado desde Espacios.');
                $this->selectedSpaceId = null;

                return;
            }
            $this->openExitFor($session->id);

            return;
        }

        $this->notify('info', 'Espacio no disponible',
            'Estado actual: '.(ParkingSpace::STATUSES[$space->status] ?? $space->status));
        $this->selectedSpaceId = null;
    }

    /**
     * Click sobre una sesion activa de la lista "sin espacio".
     */
    public function selectSession(int $sessionId): void
    {
        $this->openExitFor($sessionId);
    }

    protected function openExitFor(int $sessionId): void
    {
        $session = ParkingSession::query()
            ->where('company_id', auth()->user()?->company_id)
            ->find($sessionId);
        if (! $session) {
            return;
        }
        $this->parkingLotId = $session->parking_lot_id;
        $this->activeSessionId = $session->id;
        $this->selectedSpaceId = $session->parking_space_id;
        $this->mode = 'exit';
        $this->cerrarCorreccionDePlaca();
        $this->resetExitForm();
        $this->refreshQuote();
    }

    /**
     * Input del escaner. Acepta:
     *   PK<id>     -> ticket QR generado al imprimir
     *   <plate>    -> texto libre = busca sesion activa por placa en el lot
     */
    public function handleScan(): void
    {
        $input = trim($this->scanInput);
        $this->scanInput = '';
        if ($input === '') {
            return;
        }

        $companyId = auth()->user()?->company_id;

        if (preg_match('/^PK(\d+)$/i', $input, $m)) {
            $session = ParkingSession::query()
                ->where('company_id', $companyId)
                ->where('id', (int) $m[1])
                ->where('status', ParkingSession::STATUS_ACTIVE)
                ->first();
            if ($session) {
                $this->openExitFor($session->id);

                return;
            }
            $this->notify('warning', 'Ticket no encontrado',
                "No hay sesión activa para el ticket {$input}.");

            return;
        }

        $plate = strtoupper(preg_replace('/\s+/', '', $input));
        $session = ParkingSession::query()
            ->where('company_id', $companyId)
            ->where('plate', $plate)
            ->where('status', ParkingSession::STATUS_ACTIVE)
            ->orderByDesc('entry_at')
            ->first();
        if ($session) {
            $this->openExitFor($session->id);

            return;
        }
        $this->notify('warning', 'Sin sesión activa', "No hay sesión activa para '{$plate}'.");
    }

    public function refreshQuote(): void
    {
        if (! $this->activeSessionId) {
            return;
        }
        $session = ParkingSession::query()
            ->where('company_id', auth()->user()?->company_id)
            ->find($this->activeSessionId);
        if ($session) {
            $this->quote = app(ParkingSessionEngine::class)->quote($session);
        }
    }

    public function registerEntry(): void
    {
        if ($this->mode !== 'entry') {
            return;
        }

        try {
            $session = app(ParkingSessionEngine::class)->checkIn([
                'parking_lot_id' => $this->parkingLotId,
                'vehicle_type_id' => $this->entryForm['vehicle_type_id'] ?? null,
                'parking_space_id' => $this->selectedSpaceId,
                'plate' => $this->entryForm['plate'] ?? '',
                'notes' => $this->entryForm['notes'] ?? null,
            ]);

            $ticketId = $session->id;
            $this->closeModal();

            Notification::make()
                ->title("✓ Entrada · {$session->plate}")
                ->body('Ticket #'.str_pad((string) $session->id, 6, '0', STR_PAD_LEFT)
                    .' · '.$session->entry_at->format(ClockFormat::time()))
                ->success()->send();

            // Dispara JS para abrir ventana de impresion del ticket
            $this->printTicketId = $ticketId;
            $this->dispatch('parking-ticket-ready', sessionId: $ticketId);
        } catch (\Throwable $e) {
            $this->notify('danger', 'No se pudo registrar la entrada', $e->getMessage());
        }
    }

    /**
     * Atajo: entrada plate-only (sin espacio asignado) desde el panel
     * lateral. Util para parqueaderos sin slots configurados.
     */
    public function openQuickEntry(): void
    {
        $this->selectedSpaceId = null;
        $this->mode = 'entry';
        $this->resetEntryForm();
    }

    public function processExit(): void
    {
        $session = $this->activeSession;
        if (! $session) {
            return;
        }

        try {
            $closed = app(ParkingSessionEngine::class)->checkOut($session, null, $this->amountOverride());
            $invoice = $this->maybeIssueInvoice($closed);
            $charged = $invoice ? (float) $invoice->total : (float) $closed->amount;

            $this->closeModal();

            $msg = 'Total: $'.number_format($charged, 0, ',', '.');
            if ($invoice) {
                $msg .= ' · Factura '.$invoice->fullNumber();
            }
            Notification::make()
                ->title("✓ Salida · {$closed->plate}")
                ->body($msg)
                ->success()->send();

            // Imprimir factura POS en nueva ventana (mismo flujo que POS regular)
            if ($invoice) {
                $this->dispatch('parking-invoice-ready', invoiceId: $invoice->id);
            }
        } catch (\Throwable $e) {
            $this->notify('danger', 'No se pudo registrar la salida', $e->getMessage());
        }
    }

    public function processLostTicket(): void
    {
        $session = $this->activeSession;
        if (! $session) {
            return;
        }

        try {
            $closed = app(ParkingSessionEngine::class)->lostTicket($session, $this->amountOverride());
            $invoice = $this->maybeIssueInvoice($closed);
            $charged = $invoice ? (float) $invoice->total : (float) $closed->amount;

            $this->closeModal();

            $msg = 'Cobro: $'.number_format($charged, 0, ',', '.');
            if ($invoice) {
                $msg .= ' · Factura '.$invoice->fullNumber();
            }
            Notification::make()
                ->title("⚠ Ticket perdido · {$closed->plate}")
                ->body($msg)
                ->warning()->send();

            if ($invoice) {
                $this->dispatch('parking-invoice-ready', invoiceId: $invoice->id);
            }
        } catch (\Throwable $e) {
            $this->notify('danger', 'No se pudo procesar el ticket perdido', $e->getMessage());
        }
    }

    /**
     * Factura rapida: placa, valor y cliente, sin pasar por la entrada.
     */
    public function openDirectInvoice(): void
    {
        $this->closeModal();
        $this->resetDirectForm();
        $this->exitExtras = [];
        $this->extraSearch = '';
        $this->mode = 'direct';
    }

    /**
     * Cambia entre cobrar un parqueo y vender productos.
     *
     * Lo que se deja atras se limpia: un valor de parqueo olvidado al pasar a
     * productos se cobraria sin que nadie lo vea, porque el campo ya no esta
     * en pantalla.
     */
    public function cambiarTipoDirecto(string $tipo): void
    {
        $this->directForm['tipo'] = $tipo === self::DIRECTO_PRODUCTOS
            ? self::DIRECTO_PRODUCTOS
            : self::DIRECTO_PARQUEO;

        if ($this->directForm['tipo'] === self::DIRECTO_PRODUCTOS) {
            $this->directForm['plate'] = '';
            $this->directForm['amount'] = null;
        } else {
            $this->exitExtras = [];
            $this->extraSearch = '';
        }
    }

    /** Lo que se va a cobrar en la factura rapida, segun de que sea. */
    public function getDirectTotalProperty(): float
    {
        return $this->esFacturaDeProductos()
            ? round($this->extrasTotal, 2)
            : round((float) ($this->directForm['amount'] ?? 0) + $this->extrasTotal, 2);
    }

    protected function esFacturaDeProductos(): bool
    {
        return ($this->directForm['tipo'] ?? self::DIRECTO_PARQUEO) === self::DIRECTO_PRODUCTOS;
    }

    public function processDirectInvoice(): void
    {
        if ($this->mode !== 'direct') {
            return;
        }

        // Lo que haria fallar la factura se revisa antes de crear la sesion,
        // para no dejar cobros cerrados sin factura.
        if (! $this->openCashSession) {
            $this->notify('warning', 'Sin turno de caja abierto', 'Abre la caja antes de facturar.');

            return;
        }
        if ($this->esFacturaDeProductos()) {
            $this->facturarSoloProductos();

            return;
        }

        if ((float) ($this->directForm['amount'] ?? 0) <= 0) {
            $this->notify('warning', 'Falta el valor', 'Digita cuánto se le cobra al cliente.');

            return;
        }

        $engine = app(ParkingSessionEngine::class);

        try {
            $session = $engine->directCharge([
                'parking_lot_id' => $this->parkingLotId,
                'plate' => $this->directForm['plate'] ?? '',
                'amount' => $this->directForm['amount'] ?? 0,
                'vehicle_type_id' => $this->directForm['vehicle_type_id'] ?? null,
                'notes' => $this->directForm['notes'] ?? null,
            ]);
        } catch (\Throwable $e) {
            $this->notify('danger', 'No se pudo generar la factura', $e->getMessage());

            return;
        }

        try {
            $invoice = $this->maybeIssueInvoice($session, $this->directForm['notes'] ?? null);
        } catch (\Throwable $e) {
            // La sesion se creo solo para esta factura: sin factura no hubo
            // cobro, asi que se anula para que no sume en los reportes. Si
            // la factura alcanzo a quedar (fallo despues, al transmitir), la
            // sesion se deja: ese cobro si existe.
            if (! $session->fresh()?->sale_invoice_id) {
                $session->update([
                    'status' => ParkingSession::STATUS_CANCELLED,
                    'cancel_reason' => 'Factura no emitida: '.mb_substr($e->getMessage(), 0, 200),
                ]);
            }
            $this->notify('danger', 'No se pudo generar la factura', $e->getMessage());

            return;
        }

        $this->closeModal();

        Notification::make()
            ->title("✓ Factura · {$session->plate}")
            ->body('Total: $'.number_format((float) ($invoice?->total ?? $session->amount), 0, ',', '.')
                .($invoice ? ' · '.$invoice->fullNumber() : ''))
            ->success()->send();

        if ($invoice) {
            $this->dispatch('parking-invoice-ready', invoiceId: $invoice->id);
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Correccion de placa */
    /* ------------------------------------------------------------------ */

    /**
     * Abre el editor de placa con la actual puesta, para que el operario solo
     * arregle el caracter equivocado en vez de volver a digitarla entera.
     */
    public function abrirCorreccionDePlaca(): void
    {
        $session = $this->activeSession;
        if (! $session || ! $session->isActive()) {
            return;
        }

        $this->placaCorregida = (string) $session->plate;
        $this->motivoCorreccion = '';
        $this->editandoPlaca = true;
    }

    public function cerrarCorreccionDePlaca(): void
    {
        $this->editandoPlaca = false;
        $this->placaCorregida = '';
        $this->motivoCorreccion = '';
    }

    /**
     * Guarda la placa corregida. El cobro se recotiza de una: si la placa
     * nueva tiene mensualidad, el total baja a cero en la misma pantalla y el
     * operario lo ve antes de cobrar.
     */
    public function corregirPlaca(): void
    {
        $session = $this->activeSession;
        if (! $session) {
            return;
        }

        $anterior = (string) $session->plate;

        try {
            $corregida = app(ParkingSessionEngine::class)->corregirPlaca(
                $session,
                $this->placaCorregida,
                $this->motivoCorreccion,
            );

            $this->cerrarCorreccionDePlaca();
            $this->refreshQuote();

            Notification::make()
                ->title("✓ Placa corregida · {$corregida->plate}")
                ->body("Antes: {$anterior}. El tiquete impreso quedó con la placa anterior: "
                    .'reimprímelo si el cliente lo tiene.')
                ->success()->send();
        } catch (\Throwable $e) {
            $this->notify('danger', 'No se pudo corregir la placa', $e->getMessage());
        }
    }

    /**
     * Vuelve a sacar el tiquete de entrada. Despues de corregir una placa el
     * cliente tiene en la mano uno con la placa vieja, y en la salida se
     * compara ticket contra vehiculo.
     */
    public function reimprimirTicket(): void
    {
        $session = $this->activeSession;
        if (! $session || ! $session->isActive()) {
            return;
        }

        $this->printTicketId = $session->id;
        $this->dispatch('parking-ticket-ready', sessionId: $session->id);
    }

    public function cancelSession(): void
    {
        $session = $this->activeSession;
        if (! $session) {
            return;
        }
        $reason = trim((string) ($this->exitForm['cancel_reason'] ?? ''));
        if ($reason === '') {
            $this->notify('warning', 'Motivo requerido', 'Indica el motivo de la anulación.');

            return;
        }
        try {
            app(ParkingSessionEngine::class)->cancel($session, $reason);
            $this->closeModal();
            Notification::make()->title('Sesión anulada')->body($reason)->warning()->send();
        } catch (\Throwable $e) {
            $this->notify('danger', 'No se pudo anular', $e->getMessage());
        }
    }

    /**
     * @param  string|null  $observaciones  Lo que el cajero escribio en la
     *                                      factura rapida. Llega por parametro y no leyendo
     *                                      `$closed->notes` a proposito: las notas de la
     *                                      ENTRADA son otra cosa —«rayon en la puerta», «color
     *                                      rojo»—, escritas para el parqueadero y no para que
     *                                      el cliente las lea en su tiquete.
     */
    protected function maybeIssueInvoice(ParkingSession $closed, ?string $observaciones = null): ?SaleInvoice
    {
        $parkingCharge = $closed->parking_membership_id ? 0 : (float) $closed->amount;
        $extrasTotal = $this->extrasTotal;
        $grandTotal = round($parkingCharge + $extrasTotal, 2);

        // Nada que facturar: parqueo cubierto/cero + sin extras
        if ($grandTotal <= 0) {
            return null;
        }

        // Sin contabilidad el campo ni se muestra, asi que la cuenta se
        // resuelve por el metodo de pago elegido.
        $metodo = $this->exitForm['payment_method'] ?? 'cash';
        $accountId = (int) ($this->exitForm['account_id'] ?? 0)
            ?: (int) PaymentAccountResolver::forMethod($metodo);

        if ($accountId <= 0) {
            throw new \RuntimeException(
                'No se encontró la cuenta contable para registrar el cobro. '
                .'Revisa el método de pago en Configuración → Métodos de pago.'
            );
        }

        return app(ParkingBillingEngine::class)->issueForSession($closed, [
            'invoice_kind' => $this->exitForm['invoice_kind'] ?? 'pos',
            'payment_method' => $metodo,
            'account_id' => $accountId,
            'paid_amount' => $grandTotal,
            'cash_received' => $this->exitForm['cash_received'] ?? null,
            'third_party_id' => $this->exitForm['third_party_id'] ?? null,
            'reference' => 'Parqueo '.$closed->plate,
            'extras' => $this->exitExtras,
            'observations' => $observaciones,
        ]);
    }

    /**
     * Factura una venta de productos sin vehiculo de por medio.
     *
     * No pasa por `directCharge()` a proposito: esa crea una sesion de
     * parqueo, y una gaseosa no es un parqueo. Inventar un vehiculo con placa
     * vacia por cada venta ensuciaria la ocupacion y el promedio de estadia
     * del parqueadero.
     */
    protected function facturarSoloProductos(): void
    {
        if (count($this->exitExtras) === 0) {
            $this->notify('warning', 'Sin productos', 'Busca y agrega al menos un producto.');

            return;
        }

        $lot = $this->currentLot;

        if (! $lot) {
            $this->notify('warning', 'Sin parqueadero', 'Selecciona un parqueadero activo.');

            return;
        }

        $metodo = $this->exitForm['payment_method'] ?? 'cash';
        $accountId = (int) ($this->exitForm['account_id'] ?? 0)
            ?: (int) PaymentAccountResolver::forMethod($metodo);

        try {
            $invoice = app(ParkingBillingEngine::class)->issueForProducts($lot, [
                'invoice_kind' => $this->exitForm['invoice_kind'] ?? 'pos',
                'payment_method' => $metodo,
                'account_id' => $accountId,
                'paid_amount' => $this->extrasTotal,
                'cash_received' => $this->exitForm['cash_received'] ?? null,
                'third_party_id' => $this->exitForm['third_party_id'] ?? null,
                'extras' => $this->exitExtras,
                'observations' => $this->directForm['notes'] ?? null,
            ]);
        } catch (\Throwable $e) {
            $this->notify('danger', 'No se pudo generar la factura', $e->getMessage());

            return;
        }

        $this->closeModal();

        Notification::make()
            ->title('✓ Venta facturada')
            ->body('Total: $'.number_format((float) $invoice->total, 0, ',', '.')
                .' · '.$invoice->fullNumber())
            ->success()->send();

        $this->dispatch('parking-invoice-ready', invoiceId: $invoice->id);
    }

    public function closeModal(): void
    {
        $this->mode = 'idle';
        $this->cerrarCorreccionDePlaca();
        $this->selectedSpaceId = null;
        $this->activeSessionId = null;
        $this->quote = null;
        $this->exitExtras = [];
        $this->extraSearch = '';
        $this->resetEntryForm();
        $this->resetExitForm();
        $this->resetDirectForm();
    }

    public function searchCustomer(string $query): array
    {
        if (strlen(trim($query)) < 2) {
            return [];
        }
        $companyId = auth()->user()?->company_id;

        return ThirdParty::query()
            ->where('company_id', $companyId)
            ->where('is_customer', true)
            ->where(function ($q) use ($query) {
                $q->where('name', 'ilike', "%{$query}%")
                    ->orWhere('document_number', 'ilike', "%{$query}%");
            })
            ->orderBy('name')->limit(8)->get(['id', 'name', 'document_number'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'label' => trim(($c->document_number ?: '—').' · '.$c->name),
            ])
            ->all();
    }

    protected function notify(string $type, string $title, ?string $body = null): void
    {
        $n = Notification::make()->title($title);
        if ($body) {
            $n->body($body);
        }
        match ($type) {
            'success' => $n->success(),
            'danger' => $n->danger()->persistent(),
            'warning' => $n->warning(),
            default => $n->info(),
        };
        $n->send();
    }

    /**
     * Cliente de la salida: buscar uno existente o crearlo sin salir del
     * terminal. Si toca ir a Terceros, el carro espera en la talanquera y
     * todo termina saliendo a consumidor final.
     */
    public string $customerSearch = '';

    public bool $customerModalOpen = false;

    public string $newCustomerName = '';

    public string $newCustomerDocumentType = 'cc';

    public string $newCustomerDocument = '';

    public string $newCustomerEmail = '';

    public string $newCustomerPhone = '';

    public string $newCustomerAddress = '';

    /** @return Collection<int, ThirdParty> */
    public function getCustomerMatchesProperty()
    {
        return app(QuickCustomer::class)->search(
            (int) auth()->user()?->company_id,
            $this->customerSearch,
        );
    }

    public function openCustomerModal(): void
    {
        $this->customerModalOpen = true;
    }

    public function closeCustomerModal(): void
    {
        $this->customerModalOpen = false;
        $this->customerSearch = '';
        $this->newCustomerName = '';
        $this->newCustomerDocumentType = 'cc';
        $this->newCustomerDocument = '';
        $this->newCustomerEmail = '';
        $this->newCustomerPhone = '';
        $this->newCustomerAddress = '';
    }

    public function selectCustomer(int $thirdPartyId): void
    {
        $cliente = ThirdParty::query()
            ->where('company_id', auth()->user()?->company_id)
            ->find($thirdPartyId);

        if (! $cliente) {
            Notification::make()->danger()
                ->title('Ese cliente ya no existe')->send();

            return;
        }

        $this->exitForm['third_party_id'] = $cliente->id;
        $this->exitForm['third_party_label'] = $cliente->name;
        $this->closeCustomerModal();
    }

    public function clearCustomer(): void
    {
        $this->exitForm['third_party_id'] = null;
        $this->exitForm['third_party_label'] = null;
        $this->closeCustomerModal();
    }

    public function createCustomer(): void
    {
        try {
            $resultado = app(QuickCustomer::class)->create(
                (int) auth()->user()?->company_id,
                [
                    'name' => $this->newCustomerName,
                    'document_type' => $this->newCustomerDocumentType,
                    'document_number' => $this->newCustomerDocument,
                    'email' => $this->newCustomerEmail,
                    'phone' => $this->newCustomerPhone,
                    'address' => $this->newCustomerAddress,
                ],
            );
        } catch (\RuntimeException $e) {
            Notification::make()->danger()
                ->title('No se pudo crear el cliente')->body($e->getMessage())->send();

            return;
        }

        $cliente = $resultado['customer'];
        $this->exitForm['third_party_id'] = $cliente->id;
        $this->exitForm['third_party_label'] = $cliente->name;
        $this->closeCustomerModal();

        $resultado['existed']
            ? Notification::make()->warning()
                ->title('Ese documento ya estaba registrado')
                ->body(trim("Se seleccionó {$cliente->name}. ".($resultado['note'] ?? '')))->send()
            : Notification::make()->success()
                ->title("Cliente {$cliente->name} creado")->send();
    }

    /**
     * Apertura de caja desde el terminal.
     *
     * Antes el boton llevaba al POS retail, que es donde vive el formulario.
     * Eso dejo de funcionar cuando el POS retail empezo a redirigir al
     * terminal en las empresas de parqueadero: el cajero daba clic, iba y
     * volvia, y la pagina parecia solo recargarse.
     *
     * Un parqueadero no tiene por que pasar por el POS retail para nada, asi
     * que abre su turno aqui.
     */
    public bool $openCashModalOpen = false;

    public ?int $openingLocationId = null;

    public ?float $openingAmount = 0.0;

    public string $openingNotes = '';

    public function openCashModal(): void
    {
        if ($this->openCashSession) {
            Notification::make()->warning()
                ->title('Ya tienes un turno abierto')->send();

            return;
        }

        $this->openingLocationId = Location::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('active', true)
            ->orderByDesc('is_main')
            ->value('id');

        $this->openingAmount = 0.0;
        $this->openingNotes = '';
        $this->openCashModalOpen = true;
    }

    public function closeCashModal(): void
    {
        $this->openCashModalOpen = false;
    }

    /** @return array<int, string> */
    public function getOpeningLocationsProperty(): array
    {
        return Location::query()
            ->where('company_id', auth()->user()?->company_id)
            ->where('active', true)
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function openCashRegister(): void
    {
        if ($this->openCashSession) {
            Notification::make()->warning()
                ->title('Ya tienes un turno abierto')->send();

            return;
        }

        if (! $this->openingLocationId) {
            Notification::make()->danger()
                ->title('Selecciona la sede')->send();

            return;
        }

        $base = max(0, (float) ($this->openingAmount ?? 0));

        $sesion = CashRegisterSession::create([
            'company_id' => auth()->user()->company_id,
            'location_id' => $this->openingLocationId,
            'cashier_user_id' => auth()->id(),
            'status' => CashRegisterSession::STATUS_OPEN,
            'opened_at' => now(),
            'opening_amount' => $base,
            'opening_notes' => trim($this->openingNotes) ?: null,
        ]);

        $this->openCashModalOpen = false;
        $this->openingNotes = '';

        Notification::make()->success()
            ->title('Caja abierta')
            ->body('Sede '.$sesion->location?->name.'. Base: $'.number_format($base, 0, ',', '.'))
            ->send();
    }
}
