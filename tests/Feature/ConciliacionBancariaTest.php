<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Banking\BankStatementFormat;
use App\Models\Banking\BankStatementLine;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Filament\App\Resources\Banking\BankStatementResource\Pages\ConciliarExtracto;
use App\Filament\App\Resources\Banking\BankStatementResource\Pages\ListBankStatements;
use App\Services\Banking\BankStatementImporter;
use App\Services\Banking\BankStatementMatcher;
use App\Services\Banking\BankStatementPosting;
use App\Support\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Conciliación bancaria automática: subir el extracto y cruzarlo.
 *
 * Lo que de verdad se vigila aquí son las cuatro formas conocidas de que una
 * conciliación automática salga mal y NO se note:
 *
 *   - los montos colombianos («1.234.567,89») leídos como 1;
 *   - un retiro cruzado con una consignación del mismo valor;
 *   - dos movimientos iguales en la misma semana cruzados al azar;
 *   - un movimiento del libro conciliado dos veces.
 *
 * Las cuatro dejan las cifras cuadrando, que es lo que las hace peligrosas:
 * si el sistema se equivoca, no queda nada pendiente que lo delate.
 *
 * Usa la base de desarrollo y borra lo que crea en tearDown.
 */
class ConciliacionBancariaTest extends TestCase
{
    private Company $empresa;

    private Account $banco;

    /** @var list<callable> */
    private array $limpiar = [];

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Company::create([
            'nit' => 'ZZ'.random_int(1000000, 9999999),
            'name' => 'Empresa ZZ banco',
            'document_type' => 'nit',
            'organization_type' => 'juridica',
            'regime_type' => 'comun',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'active' => true,
        ]);

        $this->banco = Account::create([
            'company_id' => $this->empresa->id,
            'code' => '111005',
            'name' => 'Banco ZZ',
            'type' => 'activo',
            'nature' => 'debit',
            'level' => 5,
            'accepts_movements' => true,
            'active' => true,
        ]);

        $this->carpeta = sys_get_temp_dir().'/zz-extractos-'.random_int(1000, 9999);
        mkdir($this->carpeta);

        $this->limpiar[] = function () {
            array_map('unlink', glob($this->carpeta.'/*') ?: []);
            @rmdir($this->carpeta);

            DB::table('bank_statement_lines')->where('company_id', $this->empresa->id)->delete();
            DB::table('bank_statements')->where('company_id', $this->empresa->id)->delete();
            DB::table('bank_statement_formats')->where('company_id', $this->empresa->id)->delete();
            DB::table('bank_concept_rules')->where('company_id', $this->empresa->id)->delete();

            $asientos = DB::table('journal_entries')->where('company_id', $this->empresa->id)->pluck('id');
            DB::table('journal_entry_lines')->whereIn('journal_entry_id', $asientos)->delete();
            DB::table('journal_entries')->whereIn('id', $asientos)->delete();

            DB::table('accounts')->where('company_id', $this->empresa->id)->delete();
            DB::table('companies')->where('id', $this->empresa->id)->delete();
        };
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->limpiar) as $fn) {
            $fn();
        }

        $this->limpiar = [];

        parent::tearDown();
    }

    // -------------------------------------------------------- la lectura

    /**
     * Un monto colombiano se lee entero.
     *
     * «1.234.567,89» pasado por `(float)` da 1: PHP se para en el primer
     * punto. El movimiento entraría por un peso en vez de por un millón, y
     * la conciliación no cuadraría por un motivo que nadie encontraría
     * mirando el extracto.
     */
    public function test_lee_los_montos_con_punto_de_miles_y_coma_decimal(): void
    {
        $archivo = $this->csv([
            ['Fecha', 'Descripcion', 'Referencia', 'Valor', 'Saldo'],
            ['05/01/2026', 'CONSIGNACION', 'REF-1', '1.234.567,89', '1.234.567,89'],
            ['06/01/2026', 'RETIRO', 'REF-2', '-234.567,89', '1.000.000,00'],
        ]);

        $r = app(BankStatementImporter::class)->importar($this->banco, $archivo, $this->formato());

        $lineas = $r['extracto']->lines->sortBy('date')->values();

        $this->assertEqualsWithDelta(1234567.89, (float) $lineas[0]->amount, 0.001);
        $this->assertEqualsWithDelta(-234567.89, (float) $lineas[1]->amount, 0.001);
    }

    /** Las filas que no son movimientos se descartan sin romper nada. */
    public function test_descarta_membretes_totales_y_filas_vacias(): void
    {
        $archivo = $this->csv([
            ['Fecha', 'Descripcion', 'Referencia', 'Valor', 'Saldo'],
            ['05/01/2026', 'CONSIGNACION', 'REF-1', '100.000,00', '100.000,00'],
            ['', '', '', '', ''],
            ['', 'TOTAL MOVIMIENTOS', '', '100.000,00', ''],
        ]);

        $r = app(BankStatementImporter::class)->importar($this->banco, $archivo, $this->formato());

        $this->assertSame(1, $r['leidas']);
        $this->assertSame(2, $r['descartadas']);
    }

    /**
     * Con columnas de débito y crédito separadas, el signo se invierte.
     *
     * En el extracto, «débito» es lo que SALE de la cuenta del cliente: el
     * banco lo mira desde su lado. Si se copiara tal cual, cada retiro
     * entraría como un ingreso.
     */
    public function test_con_debito_y_credito_el_signo_queda_del_lado_del_cliente(): void
    {
        $archivo = $this->csv([
            ['Fecha', 'Descripcion', 'Debito', 'Credito'],
            ['05/01/2026', 'RETIRO CAJERO', '150.000,00', ''],
            ['06/01/2026', 'CONSIGNACION', '', '500.000,00'],
        ]);

        $formato = $this->formato([
            'amount_column' => null,
            'debit_column' => 3,
            'credit_column' => 4,
            'balance_column' => null,
        ]);

        $r = app(BankStatementImporter::class)->importar($this->banco, $archivo, $formato);
        $lineas = $r['extracto']->lines->sortBy('date')->values();

        $this->assertEqualsWithDelta(-150000, (float) $lineas[0]->amount, 0.01, 'Un retiro sale: negativo.');
        $this->assertEqualsWithDelta(500000, (float) $lineas[1]->amount, 0.01, 'Una consignación entra: positivo.');
    }

    // --------------------------------------------------------- el cruce

    /** Un movimiento que coincide en valor y fecha se cruza solo. */
    public function test_cruza_lo_que_coincide_sin_ambiguedad(): void
    {
        $this->movimientoEnLibros('2026-01-05', debe: 500000, descripcion: 'Consignación cliente');

        $extracto = $this->extractoCon([
            ['05/01/2026', 'CONSIGNACION', 'REF-1', '500.000,00', ''],
        ]);

        $r = app(BankStatementMatcher::class)->conciliar($extracto);

        $this->assertSame(1, $r['conciliadas']);

        $linea = $extracto->lines()->first();
        $this->assertTrue($linea->fresh()->estaConciliada());
        $this->assertTrue((bool) $linea->fresh()->journalLine->bank_reconciled,
            'El cruce escribe en la misma bandera que usa la conciliación manual.');
    }

    /**
     * Un retiro NO se cruza con una consignación del mismo valor.
     *
     * Es el error que deja las cifras cuadrando: los dos lados quedan
     * marcados, el pendiente desaparece y la equivocación se vuelve
     * invisible.
     */
    public function test_no_cruza_un_retiro_con_una_consignacion_del_mismo_valor(): void
    {
        $this->movimientoEnLibros('2026-01-05', debe: 500000, descripcion: 'Entrada');

        $extracto = $this->extractoCon([
            ['05/01/2026', 'RETIRO', 'REF-9', '-500.000,00', ''],
        ]);

        $r = app(BankStatementMatcher::class)->conciliar($extracto);

        $this->assertSame(0, $r['conciliadas']);
        $this->assertSame(1, $r['sin_candidato']);
    }

    /**
     * Dos movimientos iguales en la misma semana NO se cruzan solos.
     *
     * Elegir uno al azar marcaría ambos lados como conciliados y nadie
     * volvería a mirarlo. Se proponen y decide la persona.
     */
    public function test_con_dos_candidatos_iguales_no_elige(): void
    {
        $this->movimientoEnLibros('2026-01-05', debe: 300000, descripcion: 'Transferencia A');
        $this->movimientoEnLibros('2026-01-06', debe: 300000, descripcion: 'Transferencia B');

        $extracto = $this->extractoCon([
            ['05/01/2026', 'TRANSFERENCIA', 'REF-1', '300.000,00', ''],
        ]);

        $r = app(BankStatementMatcher::class)->conciliar($extracto);

        $this->assertSame(0, $r['conciliadas']);
        $this->assertSame(1, $r['ambiguas']);

        // Pero sí los ofrece para que un humano elija.
        $linea = $extracto->lines()->first();
        $this->assertCount(2, app(BankStatementMatcher::class)->candidatos($linea));
    }

    /** Fuera de la ventana de días no se cruza. */
    public function test_no_cruza_fuera_de_la_ventana_de_fechas(): void
    {
        $this->movimientoEnLibros('2026-01-20', debe: 700000, descripcion: 'Lejana');

        $extracto = $this->extractoCon([
            ['05/01/2026', 'CONSIGNACION', 'REF-1', '700.000,00', ''],
        ]);

        $this->assertSame(0, app(BankStatementMatcher::class)->conciliar($extracto)['conciliadas']);
    }

    /** Un movimiento del libro no se concilia dos veces. */
    public function test_un_movimiento_del_libro_no_se_concilia_dos_veces(): void
    {
        $this->movimientoEnLibros('2026-01-05', debe: 400000, descripcion: 'Única');

        $extracto = $this->extractoCon([
            ['05/01/2026', 'CONSIGNACION', 'REF-1', '400.000,00', ''],
            ['06/01/2026', 'CONSIGNACION', 'REF-2', '400.000,00', ''],
        ]);

        $r = app(BankStatementMatcher::class)->conciliar($extracto);

        $this->assertSame(1, $r['conciliadas'], 'Solo una: el libro tiene un movimiento, no dos.');
        $this->assertSame(1, $r['sin_candidato']);
    }

    /** Deshacer un cruce devuelve las dos partes a pendiente. */
    public function test_deshacer_el_cruce_libera_las_dos_partes(): void
    {
        $this->movimientoEnLibros('2026-01-05', debe: 250000, descripcion: 'Para deshacer');

        $extracto = $this->extractoCon([['05/01/2026', 'CONSIGNACION', 'REF-1', '250.000,00', '']]);

        $matcher = app(BankStatementMatcher::class);
        $matcher->conciliar($extracto);

        $linea = $extracto->lines()->first()->fresh();
        $contableId = $linea->journal_entry_line_id;

        $matcher->desenlazar($linea);

        $this->assertSame(BankStatementLine::STATUS_PENDIENTE, $linea->fresh()->status);
        $this->assertFalse((bool) JournalEntryLine::find($contableId)->bank_reconciled);
    }

    /** El cuadre separa lo que falta de cada lado. */
    public function test_el_cuadre_separa_lo_que_falta_en_cada_lado(): void
    {
        // En libros: un cheque girado que el banco todavía no cobró.
        $this->movimientoEnLibros('2026-01-10', haber: 80000, descripcion: 'Cheque sin cobrar');
        $this->movimientoEnLibros('2026-01-05', debe: 500000, descripcion: 'Consignación');

        // En el banco: la consignación y una comisión que nadie registró.
        $extracto = $this->extractoCon([
            ['05/01/2026', 'CONSIGNACION', 'REF-1', '500.000,00', ''],
            ['31/01/2026', 'COMISION MANEJO', 'REF-C', '-12.000,00', ''],
        ], saldoFinal: 408000);

        app(BankStatementMatcher::class)->conciliar($extracto);

        $cuadre = app(BankStatementMatcher::class)->cuadre($extracto->fresh());

        $this->assertSame(1, $cuadre['banco_sin_libros']['cantidad'], 'La comisión no está en libros.');
        $this->assertEqualsWithDelta(-12000, $cuadre['banco_sin_libros']['valor'], 0.01);

        $this->assertSame(1, $cuadre['libros_sin_banco']['cantidad'], 'El cheque no lo ha cobrado el banco.');
        $this->assertEqualsWithDelta(-80000, $cuadre['libros_sin_banco']['valor'], 0.01);
    }

    // ------------------------------------- contabilizar desde el extracto

    /**
     * Una comisión que está en el banco y no en los libros se contabiliza
     * desde la misma pantalla, y nace conciliada.
     */
    public function test_contabiliza_un_movimiento_que_no_estaba_en_libros(): void
    {
        $gasto = $this->cuenta('530505', 'Comisiones bancarias', 'gasto', 'debit');

        $extracto = $this->extractoCon([
            ['31/01/2026', 'COMISION MANEJO CUENTA', 'REF-C', '-12.000,00', ''],
        ]);

        $linea = $extracto->lines()->first();

        $asiento = app(BankStatementPosting::class)->contabilizar($linea, $gasto->id);

        $this->assertSame('posted', $asiento->status);
        $this->assertSame('2026-01-31', $asiento->date->toDateString(),
            'La fecha es la del banco, no la de hoy: si no, descuadra los dos meses.');

        // Salió plata: el banco al haber, el gasto al debe.
        $delBanco = $asiento->lines->firstWhere('account_id', $this->banco->id);
        $delGasto = $asiento->lines->firstWhere('account_id', $gasto->id);

        $this->assertEqualsWithDelta(12000, (float) $delBanco->credit, 0.01);
        $this->assertEqualsWithDelta(12000, (float) $delGasto->debit, 0.01);

        // Y queda conciliada sola: el asiento ES esa línea del extracto.
        $this->assertTrue($linea->fresh()->estaConciliada());
        $this->assertTrue((bool) $delBanco->fresh()->bank_reconciled);
    }

    /** Si entra plata, los lados se invierten. */
    public function test_un_ingreso_pone_el_banco_al_debe(): void
    {
        $ingreso = $this->cuenta('421005', 'Intereses ganados', 'ingreso', 'credit');

        $extracto = $this->extractoCon([
            ['31/01/2026', 'ABONO INTERESES', 'REF-I', '8.500,00', ''],
        ]);

        $asiento = app(BankStatementPosting::class)
            ->contabilizar($extracto->lines()->first(), $ingreso->id);

        $this->assertEqualsWithDelta(8500, (float) $asiento->lines->firstWhere('account_id', $this->banco->id)->debit, 0.01);
        $this->assertEqualsWithDelta(8500, (float) $asiento->lines->firstWhere('account_id', $ingreso->id)->credit, 0.01);
    }

    /**
     * Lo aprendido se aplica el mes siguiente.
     *
     * Es lo que convierte la conciliación en algo que se termina: las
     * comisiones y el 4x1000 se repiten idénticos todos los meses.
     */
    public function test_recuerda_el_concepto_y_lo_aplica_al_mes_siguiente(): void
    {
        $gasto = $this->cuenta('530505', 'Comisiones bancarias', 'gasto', 'debit');

        // Enero: se clasifica a mano.
        $enero = $this->extractoCon([['31/01/2026', 'COMISION MANEJO CUENTA', 'R1', '-12.000,00', '']]);
        app(BankStatementPosting::class)->contabilizar($enero->lines()->first(), $gasto->id);

        // Febrero: la misma comisión, sin tocar nada.
        $febrero = $this->extractoCon([['28/02/2026', 'COMISION MANEJO CUENTA', 'R2', '-12.000,00', '']]);

        $r = app(BankStatementPosting::class)->contabilizarLoConocido($febrero);

        $this->assertSame(1, $r['contabilizadas'], 'La regla aprendida en enero clasifica febrero sola.');
        $this->assertSame([], $r['errores']);
        $this->assertTrue($febrero->lines()->first()->fresh()->estaConciliada());
    }

    /** Las tildes y las mayúsculas no rompen la regla aprendida. */
    public function test_la_regla_no_depende_de_tildes_ni_mayusculas(): void
    {
        $gasto = $this->cuenta('530505', 'Comisiones', 'gasto', 'debit');

        $enero = $this->extractoCon([['31/01/2026', 'COMISIÓN MANEJO', 'R1', '-10.000,00', '']]);
        app(BankStatementPosting::class)->contabilizar($enero->lines()->first(), $gasto->id);

        // El banco la escribe distinto el mes siguiente.
        $febrero = $this->extractoCon([['28/02/2026', 'comision manejo', 'R2', '-10.000,00', '']]);

        $this->assertSame(1, app(BankStatementPosting::class)->contabilizarLoConocido($febrero)['contabilizadas']);
    }

    /** Sin regla aprendida no inventa nada. */
    public function test_sin_regla_no_contabiliza_a_ciegas(): void
    {
        $extracto = $this->extractoCon([['31/01/2026', 'CARGO DESCONOCIDO', 'R9', '-5.000,00', '']]);

        $r = app(BankStatementPosting::class)->contabilizarLoConocido($extracto);

        $this->assertSame(0, $r['contabilizadas']);
        $this->assertSame(1, $r['sin_regla']);
    }

    /** La contrapartida no puede ser la misma cuenta del banco. */
    public function test_la_contrapartida_no_puede_ser_el_mismo_banco(): void
    {
        $extracto = $this->extractoCon([['31/01/2026', 'COMISION', 'R1', '-1.000,00', '']]);

        $this->expectExceptionMessageMatches('/misma cuenta del banco/i');
        app(BankStatementPosting::class)->contabilizar($extracto->lines()->first(), $this->banco->id);
    }

    /** Deshacer borra el asiento y devuelve la línea a pendiente. */
    public function test_deshacer_borra_el_asiento_y_libera_la_linea(): void
    {
        $gasto = $this->cuenta('530505', 'Comisiones', 'gasto', 'debit');

        $extracto = $this->extractoCon([['31/01/2026', 'COMISION', 'R1', '-7.000,00', '']]);
        $linea = $extracto->lines()->first();

        $asiento = app(BankStatementPosting::class)->contabilizar($linea, $gasto->id);

        app(BankStatementPosting::class)->deshacer($linea->fresh());

        $this->assertNull(JournalEntry::find($asiento->id), 'El asiento nacido aquí se borra entero.');
        $this->assertSame(BankStatementLine::STATUS_PENDIENTE, $linea->fresh()->status);
        $this->assertNull($linea->fresh()->journal_entry_id);
    }

    /** Una línea no genera dos asientos. */
    public function test_una_linea_no_genera_dos_asientos(): void
    {
        $gasto = $this->cuenta('530505', 'Comisiones', 'gasto', 'debit');

        $extracto = $this->extractoCon([['31/01/2026', 'COMISION', 'R1', '-3.000,00', '']]);
        $linea = $extracto->lines()->first();

        app(BankStatementPosting::class)->contabilizar($linea, $gasto->id);

        $this->expectExceptionMessageMatches('/ya está conciliada|ya generó/i');
        app(BankStatementPosting::class)->contabilizar($linea->fresh(), $gasto->id);
    }

    // ------------------------------------------------------ las pantallas

    /**
     * Las dos pantallas abren.
     *
     * Un esquema de formulario de Filament mal escrito no falla al
     * desplegar: falla cuando el usuario abre la página.
     */
    public function test_las_pantallas_de_conciliacion_abren(): void
    {
        $gasto = $this->cuenta('530505', 'Comisiones', 'gasto', 'debit');
        $this->movimientoEnLibros('2026-01-05', debe: 500000, descripcion: 'Consignación cliente');

        $extracto = $this->extractoCon([
            ['05/01/2026', 'CONSIGNACION', 'REF-1', '500.000,00', ''],
            ['31/01/2026', 'COMISION MANEJO', 'REF-C', '-12.000,00', ''],
        ], saldoFinal: 488000);

        $this->actingAs($this->contador());
        Filament::setCurrentPanel(Filament::getPanel('app'));
        app(CurrentCompany::class)->set($this->empresa);

        Livewire::test(ListBankStatements::class)->assertOk();

        Livewire::test(ConciliarExtracto::class, ['record' => $extracto->id])
            ->assertOk()
            ->assertSee('COMISION MANEJO');

        unset($gasto);
    }

    /** Y el botón de conciliar automático cruza desde la pantalla. */
    public function test_el_boton_de_conciliar_automatico_funciona(): void
    {
        $this->movimientoEnLibros('2026-01-05', debe: 500000, descripcion: 'Consignación');

        $extracto = $this->extractoCon([['05/01/2026', 'CONSIGNACION', 'REF-1', '500.000,00', '']]);

        $this->actingAs($this->contador());
        Filament::setCurrentPanel(Filament::getPanel('app'));
        app(CurrentCompany::class)->set($this->empresa);

        Livewire::test(ConciliarExtracto::class, ['record' => $extracto->id])
            ->callAction('autoConciliar');

        $this->assertTrue($extracto->lines()->first()->fresh()->estaConciliada());
    }

    // --------------------------------------------------------- auxiliares

    /**
     * Un usuario con permiso de contabilidad.
     *
     * La pantalla exige `reports.general_ledger` y el módulo de contabilidad
     * encendido; sin las dos cosas no se puede ni abrir.
     */
    private function contador(): \App\Models\User
    {
        $modulos = $this->empresa->active_modules ?? [];
        $this->empresa->update([
            'active_modules' => array_values(array_unique([...$modulos, 'accounting'])),
        ]);

        $usuario = \App\Models\User::create([
            'company_id' => $this->empresa->id,
            'name' => 'ZZ Contador',
            'email' => 'zzcontador'.random_int(10000, 99999).'@zz.test',
            'password' => bcrypt('zz'),
            'active' => true,
        ]);

        \App\Support\CompanyRoles::provision($this->empresa);
        \App\Support\CompanyRoles::assign($usuario, 'admin');

        $this->limpiar[] = function () use ($usuario) {
            $roles = \Spatie\Permission\Models\Role::query()->where('company_id', $this->empresa->id)->pluck('id');
            DB::table('model_has_roles')->whereIn('role_id', $roles)->delete();
            DB::table('role_has_permissions')->whereIn('role_id', $roles)->delete();
            DB::table('roles')->whereIn('id', $roles)->delete();
            DB::table('users')->where('id', $usuario->id)->delete();
        };

        return $usuario->fresh();
    }

    private function cuenta(string $codigo, string $nombre, string $tipo, string $naturaleza): Account
    {
        return Account::create([
            'company_id' => $this->empresa->id,
            'code' => $codigo,
            'name' => $nombre,
            'type' => $tipo,
            'nature' => $naturaleza,
            'level' => 5,
            'accepts_movements' => true,
            'active' => true,
        ]);
    }

    /** @param  list<array<int, string>>  $filas */
    private function csv(array $filas): string
    {
        $ruta = $this->carpeta.'/extracto-'.random_int(1000, 9999).'.csv';
        $f = fopen($ruta, 'w');

        foreach ($filas as $fila) {
            fputcsv($f, $fila);
        }

        fclose($f);

        return $ruta;
    }

    private function formato(array $sobrescribe = []): BankStatementFormat
    {
        return new BankStatementFormat(array_merge([
            'company_id' => $this->empresa->id,
            'account_id' => $this->banco->id,
            'header_row' => 2,
            'date_column' => 1,
            'description_column' => 2,
            'reference_column' => 3,
            'amount_column' => 4,
            'balance_column' => 5,
            'date_format' => 'd/m/Y',
        ], $sobrescribe));
    }

    /** @param  list<array<int, string>>  $movimientos */
    private function extractoCon(array $movimientos, ?float $saldoFinal = null)
    {
        $filas = array_merge([['Fecha', 'Descripcion', 'Referencia', 'Valor', 'Saldo']], $movimientos);

        return app(BankStatementImporter::class)->importar(
            $this->banco,
            $this->csv($filas),
            $this->formato(),
            saldoFinal: $saldoFinal,
        )['extracto'];
    }

    private function movimientoEnLibros(string $fecha, float $debe = 0, float $haber = 0, string $descripcion = ''): JournalEntryLine
    {
        $asiento = JournalEntry::create([
            'company_id' => $this->empresa->id,
            'prefix' => 'ZZ',
            'number' => random_int(100000, 999999),
            'date' => $fecha,
            'type' => 'manual',
            'description' => $descripcion,
            'status' => 'posted',
            'total_debit' => $debe,
            'total_credit' => $haber,
        ]);

        return JournalEntryLine::create([
            'journal_entry_id' => $asiento->id,
            'line_number' => 1,
            'account_id' => $this->banco->id,
            'description' => $descripcion,
            'debit' => $debe,
            'credit' => $haber,
        ]);
    }
}
