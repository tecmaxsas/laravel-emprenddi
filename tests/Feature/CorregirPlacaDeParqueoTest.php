<?php

namespace Tests\Feature;

use App\Filament\App\Pages\Parking\ParkingTerminal;
use App\Filament\App\Pages\Parking\Reports\ParkingSessionsReport;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Location;
use App\Models\Parking\ParkingLot;
use App\Models\Parking\ParkingMembership;
use App\Models\Parking\ParkingRate;
use App\Models\Parking\ParkingSession;
use App\Models\Parking\ParkingSpace;
use App\Models\Parking\VehicleType;
use App\Models\ThirdParty;
use App\Models\User;
use App\Services\Parking\ParkingDefaultsProvisioner;
use App\Services\Parking\ParkingSessionEngine;
use App\Support\CompanyRoles;
use App\Support\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Corregir la placa de un vehículo que ya entró.
 *
 * El operario de la portería digita la placa en segundos con el carro encima y
 * se equivoca: un 0 por una O, dos letras volteadas. Hasta ahora la única
 * salida era anular la entrada y volver a registrarla —con el vehículo adentro
 * y la fila esperando—, lo que soltaba y volvía a tomar el espacio y dejaba una
 * sesión anulada por cada error de digitación.
 *
 * Lo que se prueba aquí es que corregir NO es volver a entrar: la hora de
 * entrada y el espacio no se mueven, el cobro sigue contando desde que llegó, y
 * queda constancia de quién la cambió y cuál era la anterior.
 *
 * Usa la base de desarrollo y borra lo que crea en tearDown.
 */
class CorregirPlacaDeParqueoTest extends TestCase
{
    private Company $empresa;

    private Location $sede;

    private ParkingLot $parqueadero;

    private VehicleType $carro;

    private User $operario;

    private User $supervisor;

    private ?ThirdParty $mensualizado = null;

    /** @var list<callable> */
    private array $limpiar = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararParqueadero();

        $this->actingAs($this->operario);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        app(CurrentCompany::class)->set($this->empresa);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->limpiar) as $fn) {
            $fn();
        }
        $this->limpiar = [];

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /*  El motor */
    /* ------------------------------------------------------------------ */

    /**
     * Lo esencial: la placa cambia y lo demás se queda quieto. Si la hora de
     * entrada se moviera, el cliente dejaría de pagar el tiempo que lleva
     * adentro, que es exactamente lo que pasaba al anular y volver a entrar.
     */
    public function test_corrige_la_placa_sin_tocar_la_entrada_ni_el_espacio(): void
    {
        $espacio = $this->espacio('A-01');
        $sesion = $this->entrada('ABC13', $espacio);
        $entradaOriginal = $sesion->entry_at->toDateTimeString();

        $corregida = $this->motor()->corregirPlaca($sesion, 'ABC134', 'Error de digitación');

        $this->assertSame('ABC134', $corregida->plate);
        $this->assertSame(ParkingSession::STATUS_ACTIVE, $corregida->status);
        $this->assertSame($entradaOriginal, $corregida->entry_at->toDateTimeString(),
            'Se movió la hora de entrada: el cliente dejaría de pagar lo que lleva adentro.');
        $this->assertSame($espacio->id, $corregida->parking_space_id);
        $this->assertSame(
            ParkingSpace::STATUS_OCCUPIED,
            $espacio->fresh()->status,
            'Se soltó el espacio: el mapa mostraría libre un puesto con carro.'
        );
        $this->assertNull($corregida->closed_at);
    }

    /** Quién la cambió, desde cuál y por qué. */
    public function test_guarda_el_historial_de_la_correccion(): void
    {
        $sesion = $this->entrada('ABC13');

        $corregida = $this->motor()->corregirPlaca($sesion, 'ABC134', 'Error de digitación');

        $historial = $corregida->plate_history;
        $this->assertIsArray($historial);
        $this->assertCount(1, $historial);
        $this->assertSame('ABC13', $historial[0]['from']);
        $this->assertSame('ABC134', $historial[0]['to']);
        $this->assertSame('Error de digitación', $historial[0]['reason']);
        $this->assertSame($this->operario->id, $historial[0]['user_id']);
        $this->assertSame($this->operario->name, $historial[0]['user_name']);
        $this->assertNotEmpty($historial[0]['at']);
    }

    /** El motivo es opcional: pedirlo cuesta el tiempo que esto ahorra. */
    public function test_el_motivo_es_opcional(): void
    {
        $sesion = $this->entrada('ABC13');

        $corregida = $this->motor()->corregirPlaca($sesion, 'ABC134');

        $this->assertSame('ABC134', $corregida->plate);
        $this->assertNull($corregida->plate_history[0]['reason']);
    }

    /** Se digita como salga: "abc 134" es la misma placa. */
    public function test_normaliza_la_placa_corregida(): void
    {
        $sesion = $this->entrada('ABC13');

        $corregida = $this->motor()->corregirPlaca($sesion, '  abc 134 ');

        $this->assertSame('ABC134', $corregida->plate);
    }

    public function test_rechaza_una_placa_vacia(): void
    {
        $sesion = $this->entrada('ABC134');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('La placa es obligatoria');

        try {
            $this->motor()->corregirPlaca($sesion, '   ');
        } finally {
            $this->assertSame('ABC134', $sesion->fresh()->plate);
        }
    }

    /**
     * Guardar la misma placa no es un error del sistema, pero sí del operario:
     * abrió el editor por equivocación. Decirlo evita una línea de historial
     * que no cuenta nada.
     */
    public function test_avisa_cuando_la_placa_es_la_misma(): void
    {
        $sesion = $this->entrada('ABC134');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ya es ABC134');

        try {
            $this->motor()->corregirPlaca($sesion, 'abc134');
        } finally {
            $this->assertNull($sesion->fresh()->plate_history);
        }
    }

    /**
     * Dos vehículos adentro con la misma placa dejan la salida sin saber a
     * cuál cobrarle. Es la misma regla que impide registrar la entrada dos
     * veces.
     */
    public function test_no_deja_duplicar_la_placa_de_otro_vehiculo_adentro(): void
    {
        $this->entrada('XYZ789');
        $sesion = $this->entrada('ABC13');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ya hay otro vehículo adentro con la placa XYZ789');

        try {
            $this->motor()->corregirPlaca($sesion, 'XYZ789');
        } finally {
            $this->assertSame('ABC13', $sesion->fresh()->plate);
        }
    }

    /**
     * Una sesión cerrada con esa placa no estorba: el carro de ayer ya salió y
     * la placa queda libre para el que está adentro hoy.
     */
    public function test_una_sesion_cerrada_con_esa_placa_no_bloquea(): void
    {
        $vieja = $this->entrada('XYZ789');
        $vieja->update([
            'status' => ParkingSession::STATUS_CLOSED,
            'exit_at' => now(),
            'closed_at' => now(),
        ]);

        $sesion = $this->entrada('ABC13');

        $corregida = $this->motor()->corregirPlaca($sesion, 'XYZ789');

        $this->assertSame('XYZ789', $corregida->plate);
    }

    /**
     * Cerrada ya hay factura con la placa impresa. Eso no se arregla cambiando
     * un campo: se arregla con una nota.
     */
    public function test_no_corrige_una_sesion_ya_cerrada(): void
    {
        $sesion = $this->entrada('ABC13');
        $this->motor()->checkOut($sesion);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mientras el vehículo está adentro');

        $this->motor()->corregirPlaca($sesion->fresh(), 'ABC134');
    }

    public function test_no_corrige_una_sesion_anulada(): void
    {
        $sesion = $this->entrada('ABC13');
        $this->motor()->cancel($sesion, 'Prueba');

        $this->expectException(RuntimeException::class);

        $this->motor()->corregirPlaca($sesion->fresh(), 'ABC134');
    }

    /**
     * La placa de la entrada es la de la PRIMERA corrección, no la de la
     * última: lo que importa es con qué quedó impreso el tiquete que el
     * cliente tiene en la mano.
     */
    public function test_el_historial_acumula_y_la_placa_original_es_la_primera(): void
    {
        $sesion = $this->entrada('ABC13');

        $this->motor()->corregirPlaca($sesion, 'ABC134');
        $corregida = $this->motor()->corregirPlaca($sesion->fresh(), 'ABC135');

        $this->assertCount(2, $corregida->plate_history);
        $this->assertSame('ABC13', $corregida->originalPlate());
        $this->assertTrue($corregida->plateWasCorrected());
    }

    /* ------------------------------------------------------------------ */
    /*  Mensualidades: el caso que más duele */
    /* ------------------------------------------------------------------ */

    /**
     * Al mensualizado le digitaron mal la placa y le iban a cobrar. Al
     * corregirla la cobertura aparece y el cobro baja a cero en la misma
     * pantalla, antes de facturar.
     */
    public function test_la_placa_corregida_recupera_la_mensualidad(): void
    {
        $mensualidad = $this->mensualidad('ABC134');
        $sesion = $this->entrada('ABC13');

        $this->assertNull($sesion->parking_membership_id, 'Entró sin cobertura, como debe ser.');

        $corregida = $this->motor()->corregirPlaca($sesion, 'ABC134');

        $this->assertSame($mensualidad->id, $corregida->parking_membership_id);
        $this->assertSame(0.0, (float) $this->motor()->quote($corregida)['amount']);
    }

    /**
     * Y al revés: la placa mal digitada cayó por casualidad sobre una
     * mensualidad ajena. Al corregirla la cobertura se suelta y el parqueo se
     * cobra, que es lo correcto.
     */
    public function test_la_correccion_suelta_una_cobertura_que_no_era(): void
    {
        $this->mensualidad('ABC13');
        $sesion = $this->entrada('ABC13');

        $this->assertNotNull($sesion->parking_membership_id);

        $corregida = $this->motor()->corregirPlaca($sesion, 'ABC134');

        $this->assertNull($corregida->parking_membership_id,
            'Quedó cubierto por una mensualidad que no es de este vehículo.');
    }

    /* ------------------------------------------------------------------ */
    /*  Bitácora */
    /* ------------------------------------------------------------------ */

    /**
     * Una placa corregida puede volver gratis un parqueo cobrado, así que
     * además del historial de la sesión queda en la bitácora, que es donde se
     * busca por usuario.
     */
    public function test_la_correccion_queda_en_la_bitacora(): void
    {
        $sesion = $this->entrada('ABC13');

        $this->motor()->corregirPlaca($sesion, 'ABC134', 'Error de digitación');

        $entrada = AuditLog::query()
            ->where('company_id', $this->empresa->id)
            ->where('event', AuditLog::EVENT_PARKING_PLATE_CORRECTED)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($entrada, 'La corrección no quedó en la bitácora.');
        $this->assertSame(ParkingSession::class, $entrada->auditable_type);
        $this->assertSame($sesion->id, (int) $entrada->auditable_id);
        $this->assertSame($this->operario->id, $entrada->user_id);
        $this->assertStringContainsString('ABC134', (string) $entrada->auditable_label);
        $this->assertSame('ABC13', $entrada->changes['placa']['antes']);
        $this->assertSame('ABC134', $entrada->changes['placa']['despues']);
        $this->assertSame('Corrigió la placa', $entrada->eventLabel());
    }

    /**
     * La sesión de parqueo NO se audita entera: se crea y se cierra cientos de
     * veces al día y llenaría la bitácora de ruido, que es la única forma en
     * que una auditoría falla del todo.
     */
    public function test_la_entrada_y_la_salida_normales_no_llenan_la_bitacora(): void
    {
        $antes = $this->lineasDeBitacora();

        $sesion = $this->entrada('ABC134');
        $this->motor()->checkOut($sesion);

        $this->assertSame($antes, $this->lineasDeBitacora(),
            'Entrar y salir dejó líneas en la bitácora: se volvería ilegible.');
    }

    /* ------------------------------------------------------------------ */
    /*  Terminal */
    /* ------------------------------------------------------------------ */

    /** El operario corrige desde la misma modal con la que iba a cobrar. */
    public function test_el_operario_corrige_la_placa_desde_el_terminal(): void
    {
        $sesion = $this->entrada('ABC13');

        Livewire::test(ParkingTerminal::class)
            ->call('selectSession', $sesion->id)
            ->assertSet('mode', 'exit')
            ->call('abrirCorreccionDePlaca')
            ->assertSet('editandoPlaca', true)
            ->assertSet('placaCorregida', 'ABC13')
            ->set('placaCorregida', 'ABC134')
            ->call('corregirPlaca')
            ->assertSet('editandoPlaca', false)
            ->assertSet('mode', 'exit');

        $this->assertSame('ABC134', $sesion->fresh()->plate);
    }

    /** Un error en el editor no cierra la modal: el operario corrige y sigue. */
    public function test_el_terminal_avisa_sin_cerrar_la_modal(): void
    {
        $this->entrada('XYZ789');
        $sesion = $this->entrada('ABC13');

        Livewire::test(ParkingTerminal::class)
            ->call('selectSession', $sesion->id)
            ->call('abrirCorreccionDePlaca')
            ->set('placaCorregida', 'XYZ789')
            ->call('corregirPlaca')
            ->assertSet('editandoPlaca', true)
            ->assertSet('mode', 'exit');

        $this->assertSame('ABC13', $sesion->fresh()->plate);
    }

    /**
     * El editor no se queda abierto al pasar a otro vehículo: si se quedara,
     * el operario vería la placa del anterior sobre la sesión del siguiente.
     */
    public function test_el_editor_se_cierra_al_cambiar_de_vehiculo(): void
    {
        $uno = $this->entrada('ABC134');
        $dos = $this->entrada('XYZ789');

        Livewire::test(ParkingTerminal::class)
            ->call('selectSession', $uno->id)
            ->call('abrirCorreccionDePlaca')
            ->assertSet('editandoPlaca', true)
            ->call('selectSession', $dos->id)
            ->assertSet('editandoPlaca', false)
            ->assertSet('placaCorregida', '');
    }

    /**
     * Al corregir, el cobro se recotiza: si la placa nueva tiene mensualidad,
     * el total en pantalla baja a cero antes de que el operario cobre.
     */
    public function test_el_terminal_recotiza_el_cobro_al_corregir(): void
    {
        $this->mensualidad('ABC134');
        $sesion = $this->entrada('ABC13', null, now()->subHours(3));

        $pagina = Livewire::test(ParkingTerminal::class)
            ->call('selectSession', $sesion->id);

        $this->assertGreaterThan(0, (float) $pagina->get('quote')['amount']);

        $pagina->call('abrirCorreccionDePlaca')
            ->set('placaCorregida', 'ABC134')
            ->call('corregirPlaca');

        $this->assertSame(0.0, (float) $pagina->get('quote')['amount'],
            'El total siguió cobrando un parqueo que quedó cubierto.');
    }

    /* ------------------------------------------------------------------ */
    /*  Reporte de sesiones */
    /* ------------------------------------------------------------------ */

    /**
     * El error aparece después, buscando el vehículo en el reporte. Mientras
     * siga adentro se corrige desde ahí sin volver al terminal.
     */
    public function test_el_supervisor_corrige_la_placa_desde_el_reporte(): void
    {
        $sesion = $this->entrada('ABC13');

        $this->actingAs($this->supervisor);

        Livewire::test(ParkingSessionsReport::class)
            ->assertTableActionVisible('corregirPlaca', $sesion)
            ->callTableAction('corregirPlaca', $sesion, [
                'plate' => 'ABC134',
                'reason' => 'Lo vio el supervisor',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('ABC134', $sesion->fresh()->plate);
    }

    /** Sobre una sesión ya cobrada no hay nada que corregir desde aquí. */
    public function test_el_reporte_no_ofrece_corregir_una_sesion_cerrada(): void
    {
        $sesion = $this->entrada('ABC134');
        $this->motor()->checkOut($sesion);

        $this->actingAs($this->supervisor);

        Livewire::test(ParkingSessionsReport::class)
            ->assertTableActionHidden('corregirPlaca', $sesion->fresh());
    }

    /* ------------------------------------------------------------------ */
    /*  Fixtures */
    /* ------------------------------------------------------------------ */

    private function motor(): ParkingSessionEngine
    {
        return app(ParkingSessionEngine::class);
    }

    private function lineasDeBitacora(): int
    {
        return AuditLog::query()->where('company_id', $this->empresa->id)->count();
    }

    private function entrada(string $placa, ?ParkingSpace $espacio = null, $entrada = null): ParkingSession
    {
        return $this->motor()->checkIn([
            'parking_lot_id' => $this->parqueadero->id,
            'vehicle_type_id' => $this->carro->id,
            'parking_space_id' => $espacio?->id,
            'plate' => $placa,
            'entry_at' => $entrada,
        ]);
    }

    private function espacio(string $code): ParkingSpace
    {
        return ParkingSpace::create([
            'company_id' => $this->empresa->id,
            'parking_lot_id' => $this->parqueadero->id,
            'vehicle_type_id' => $this->carro->id,
            'code' => $code,
            'zone' => 'Z1',
            'status' => ParkingSpace::STATUS_FREE,
        ]);
    }

    private function mensualidad(string $placa): ParkingMembership
    {
        // La mensualidad se le factura a alguien: el tercero es obligatorio.
        $this->mensualizado ??= ThirdParty::create([
            'company_id' => $this->empresa->id,
            'person_type' => 'natural',
            'document_type' => 'cc',
            'document_number' => (string) random_int(900000000, 999999999),
            'name' => 'Mensualizado ZZ',
            'is_customer' => true,
            'active' => true,
        ]);

        return ParkingMembership::create([
            'company_id' => $this->empresa->id,
            'parking_lot_id' => $this->parqueadero->id,
            'third_party_id' => $this->mensualizado->id,
            'vehicle_type_id' => $this->carro->id,
            'kind' => ParkingMembership::KIND_INDIVIDUAL,
            'plates' => [$placa],
            'name' => 'Mensualidad '.$placa,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'amount' => 120000,
            'status' => ParkingMembership::STATUS_ACTIVE,
        ]);
    }

    private function prepararParqueadero(): void
    {
        $this->empresa = Company::create([
            'nit' => 'ZZ'.random_int(1000000, 9999999),
            'name' => 'Parqueadero ZZ placas',
            'document_type' => 'nit',
            'organization_type' => 'juridica',
            'regime_type' => 'comun',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'active_modules' => ['parking'],
            'active' => true,
        ]);

        $this->sede = Location::create([
            'company_id' => $this->empresa->id,
            'name' => 'Sede ZZ',
            'code' => 'ZZ'.random_int(100, 999),
            'is_main' => true,
            'active' => true,
        ]);

        $this->parqueadero = ParkingLot::create([
            'company_id' => $this->empresa->id,
            'code' => 'ZZP'.random_int(100, 999),
            'name' => 'Lote ZZ placas',
            'total_capacity' => 10,
            'default_location_id' => $this->sede->id,
            'default_invoice_kind' => 'pos',
            'active' => true,
        ]);

        app(ParkingDefaultsProvisioner::class)->provision($this->empresa);
        $this->carro = VehicleType::query()
            ->where('company_id', $this->empresa->id)
            ->where('code', VehicleType::CODE_CAR)
            ->firstOrFail();

        $tarifa = ParkingRate::create([
            'company_id' => $this->empresa->id,
            'parking_lot_id' => $this->parqueadero->id,
            'vehicle_type_id' => $this->carro->id,
            'name' => 'Carro · Por hora ZZ',
            'kind' => ParkingRate::KIND_REGULAR,
            'config' => [
                'type' => 'per_hour', 'amount' => 3000, 'rounding' => 'ceil',
                'free_minutes' => 0, 'lost_ticket_amount' => 40000,
            ],
            'priority' => 100,
            'active' => true,
        ]);

        $this->operario = User::create([
            'company_id' => $this->empresa->id,
            'name' => 'Operario ZZ',
            'email' => 'operariozz'.random_int(1000, 9999).'@zz.test',
            'password' => Hash::make('zz'),
            'active' => true,
        ]);

        // El reporte lo mira un administrador: el cajero no tiene
        // parking.reports.
        $this->supervisor = User::create([
            'company_id' => $this->empresa->id,
            'name' => 'Supervisor ZZ',
            'email' => 'supervisorzz'.random_int(1000, 9999).'@zz.test',
            'password' => Hash::make('zz'),
            'active' => true,
        ]);

        CompanyRoles::provision($this->empresa);
        CompanyRoles::assign($this->operario, 'cashier');
        CompanyRoles::assign($this->supervisor, 'admin');

        $this->limpiar[] = function () use ($tarifa) {
            DB::table('audit_logs')->where('company_id', $this->empresa->id)->delete();
            DB::table('parking_sessions')->where('company_id', $this->empresa->id)->delete();
            DB::table('parking_memberships')->where('company_id', $this->empresa->id)->delete();
            DB::table('third_parties')->where('company_id', $this->empresa->id)->delete();
            DB::table('parking_spaces')->where('parking_lot_id', $this->parqueadero->id)->delete();
            DB::table('parking_rates')->where('id', $tarifa->id)->delete();

            $roles = Role::query()->where('company_id', $this->empresa->id)->pluck('id');
            DB::table('model_has_roles')->whereIn('role_id', $roles)->delete();
            DB::table('role_has_permissions')->whereIn('role_id', $roles)->delete();
            DB::table('roles')->whereIn('id', $roles)->delete();

            DB::table('vehicle_types')->where('company_id', $this->empresa->id)->delete();
            DB::table('parking_lots')->where('id', $this->parqueadero->id)->delete();
            DB::table('locations')->where('id', $this->sede->id)->delete();
            DB::table('users')->whereIn('id', [$this->operario->id, $this->supervisor->id])->delete();
            DB::table('companies')->where('id', $this->empresa->id)->delete();
        };
    }
}
