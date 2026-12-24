<?php

namespace Tests\Feature;

use App\Filament\SuperAdmin\Resources\CompanyResource\Pages\EditCompany;
use App\Filament\SuperAdmin\Resources\CompanyResource\RelationManagers\UsersRelationManager;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\Support\Suplantacion;
use App\Support\AccesoAlPanel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Sesión de soporte: el superadministrador entra como un usuario de una
 * empresa y vuelve a su panel.
 *
 * Lo que se prueba aquí no es solo que funcione, sino que no se pueda usar para
 * otra cosa: que no se entre como otro superadministrador, que no se entre a
 * una cuenta que de todos modos no podría entrar, y —sobre todo— que quede
 * escrito en la bitácora de la empresa quién entró y qué hizo mientras estuvo
 * dentro. Sin eso, una factura hecha por soporte aparecería firmada por el
 * cajero del cliente.
 *
 * Usa la base de desarrollo y deshace lo que toca.
 */
class SesionDeSoporteTest extends TestCase
{
    private User $superAdmin;

    private Company $empresa;

    private User $usuario;

    /** @var list<callable> */
    private array $limpiar = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::query()
            ->where('is_super_admin', true)
            ->orderBy('id')
            ->firstOrFail();

        $this->empresa = $this->empresaEnCondiciones();
        $this->usuario = $this->usuarioDeLaEmpresa();

        // Sin sesión arrancada no hay dónde guardar quién entró.
        $this->startSession();
        $this->actingAs($this->superAdmin);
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
    /*  Entrar y volver */
    /* ------------------------------------------------------------------ */

    public function test_el_superadmin_entra_como_un_usuario_de_la_empresa(): void
    {
        $ruta = $this->suplantacion()->iniciar($this->usuario);

        $this->assertSame('/app', $ruta);
        $this->assertSame($this->usuario->id, Auth::id(), 'No quedó autenticado el usuario del cliente.');
        $this->assertTrue($this->suplantacion()->activa());
        $this->assertSame($this->superAdmin->id, $this->suplantacion()->actor()?->id);
    }

    public function test_y_vuelve_al_superadmin(): void
    {
        $this->suplantacion()->iniciar($this->usuario);

        $ruta = $this->suplantacion()->terminar();

        $this->assertSame('/super-admin', $ruta);
        $this->assertSame($this->superAdmin->id, Auth::id());
        $this->assertFalse($this->suplantacion()->activa());
        $this->assertNull(session(Suplantacion::CLAVE_ACTOR));
        $this->assertNull(session(Suplantacion::CLAVE_DESDE));
    }

    /**
     * El middleware `AuthenticateSession` compara en CADA petición el hash de
     * la contraseña guardado en la sesión contra el del usuario autenticado, y
     * cierra la sesión si no coinciden. Sin actualizarlo, entrar funcionaba y
     * la página siguiente devolvía al login —con el superadministrador perdido
     * de paso, porque su id vivía en esa misma sesión.
     */
    public function test_actualiza_el_hash_de_la_sesion_al_cambiar_de_usuario(): void
    {
        $clave = 'password_hash_'.Auth::getDefaultDriver();

        $this->suplantacion()->iniciar($this->usuario);
        $this->assertSame($this->usuario->getAuthPassword(), session($clave));

        $this->suplantacion()->terminar();
        $this->assertSame($this->superAdmin->getAuthPassword(), session($clave));
    }

    /* ------------------------------------------------------------------ */
    /*  Lo que no se puede hacer */
    /* ------------------------------------------------------------------ */

    /** Entrar como otro superadministrador no ayuda a ningún cliente. */
    public function test_no_entra_como_otro_superadministrador(): void
    {
        $otro = $this->otroSuperAdmin();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('otro superadministrador');

        $this->suplantacion()->iniciar($otro);
    }

    /** Un usuario de empresa no puede abrir sesiones de soporte. */
    public function test_un_usuario_normal_no_puede_abrir_una_sesion_de_soporte(): void
    {
        $this->actingAs($this->usuario);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Solo un superadministrador');

        $this->suplantacion()->iniciar($this->otroUsuarioDeLaEmpresa());
    }

    /** No se anidan: primero se vuelve, después se entra a otra. */
    public function test_no_se_puede_entrar_estando_ya_dentro(): void
    {
        $this->suplantacion()->iniciar($this->usuario);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ya estás dentro de una sesión de soporte');

        $this->suplantacion()->iniciar($this->otroUsuarioDeLaEmpresa());
    }

    /**
     * A una cuenta que no puede entrar por sus propios medios tampoco se entra
     * por soporte: el panel la rebotaría con un 403 que no explica nada. Se
     * dice el motivo, que es el mismo que ve soporte al cambiar la clave.
     */
    public function test_no_entra_como_un_usuario_inactivo_y_dice_por_que(): void
    {
        $this->usuario->update(['active' => false]);

        try {
            $this->suplantacion()->iniciar($this->usuario->fresh());
            $this->fail('Entró como un usuario inactivo.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('inactivo', $e->getMessage());
        }

        $this->assertSame($this->superAdmin->id, Auth::id(), 'Cambió de usuario pese a fallar.');
        $this->assertFalse($this->suplantacion()->activa());
    }

    public function test_terminar_sin_sesion_abierta_avisa(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No hay ninguna sesión de soporte');

        $this->suplantacion()->terminar();
    }

    /* ------------------------------------------------------------------ */
    /*  Rastro */
    /* ------------------------------------------------------------------ */

    /**
     * Queda en la bitácora DE LA EMPRESA, no en un registro interno: el cliente
     * tiene derecho a saber que soporte entró a su sistema.
     */
    public function test_la_entrada_y_la_salida_quedan_en_la_bitacora_de_la_empresa(): void
    {
        $desde = $this->ultimaLineaDeBitacora();

        $this->suplantacion()->iniciar($this->usuario, 'Caso del POS');
        $this->suplantacion()->terminar();

        $lineas = AuditLog::query()
            ->where('company_id', $this->empresa->id)
            ->where('id', '>', $desde)
            ->orderBy('id')
            ->get();

        $entrada = $lineas->firstWhere('event', AuditLog::EVENT_SUPPORT_SESSION_STARTED);
        $salida = $lineas->firstWhere('event', AuditLog::EVENT_SUPPORT_SESSION_ENDED);

        $this->assertNotNull($entrada, 'La entrada de soporte no quedó registrada.');
        $this->assertNotNull($salida, 'La salida de soporte no quedó registrada.');

        // Firmadas por el superadministrador, no por el cliente: en la salida
        // el autenticado es el usuario de la empresa y el que actúa es el de
        // soporte que está volviendo.
        $this->assertSame($this->superAdmin->id, $entrada->user_id);
        $this->assertSame($this->superAdmin->id, $salida->user_id);

        $this->assertSame($this->usuario->email, $entrada->changes['usuario']);
        $this->assertSame('Caso del POS', $entrada->changes['motivo']);
        $this->assertStringContainsString($this->superAdmin->email, $entrada->changes['soporte']);
        $this->assertSame('Soporte entró como el usuario', $entrada->eventLabel());
    }

    /**
     * Y NO queda un «inició sesión» a nombre del cliente.
     *
     * Entrar como él autentica su cuenta, y la bitácora anotaría eso como un
     * login suyo: el administrador vería a su cajero entrando a las once de la
     * noche y se pondría a buscar a un empleado que estaba durmiendo. Lo que
     * pasó de verdad ya está escrito con nombre propio.
     */
    public function test_no_finge_un_login_del_cliente(): void
    {
        $desde = $this->ultimaLineaDeBitacora();

        $this->suplantacion()->iniciar($this->usuario);
        $this->suplantacion()->terminar();

        $logins = AuditLog::query()
            ->where('id', '>', $desde)
            ->whereIn('event', [AuditLog::EVENT_LOGIN, AuditLog::EVENT_LOGOUT])
            ->count();

        $this->assertSame(0, $logins, 'La sesión de soporte dejó un login a nombre del cliente.');
    }

    /**
     * Y lo que se haga DURANTE la sesión queda firmado por quien lo hizo de
     * verdad. Sin esto, un producto creado por soporte aparecería a nombre del
     * empleado del cliente, y el administrador buscaría a alguien que no hizo
     * nada.
     */
    public function test_lo_que_se_hace_durante_la_sesion_queda_firmado_por_soporte(): void
    {
        $this->suplantacion()->iniciar($this->usuario);

        $producto = Product::withoutGlobalScopes()->create([
            'company_id' => $this->empresa->id,
            'code' => 'ZZSOP'.random_int(10000, 99999),
            'name' => 'Producto de soporte ZZ',
            'type' => 'good',
            'unit_of_measure' => 'unit',
            'track_inventory' => false,
            'is_sellable' => true,
            'default_sale_price' => 1000,
            'active' => true,
        ]);
        $this->limpiar[] = fn () => DB::table('products')->where('id', $producto->id)->delete();

        $linea = AuditLog::query()
            ->where('auditable_type', Product::class)
            ->where('auditable_id', $producto->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($linea, 'El producto no quedó en la bitácora.');
        $this->assertStringContainsString('soporte:', (string) $linea->user_name);
        $this->assertStringContainsString($this->superAdmin->name, (string) $linea->user_name);

        $this->suplantacion()->terminar();
    }

    /** Fuera de una sesión de soporte, nada se firma de más. */
    public function test_sin_sesion_de_soporte_la_bitacora_no_se_firma(): void
    {
        $this->actingAs($this->usuario);

        $producto = Product::withoutGlobalScopes()->create([
            'company_id' => $this->empresa->id,
            'code' => 'ZZNRM'.random_int(10000, 99999),
            'name' => 'Producto normal ZZ',
            'type' => 'good',
            'unit_of_measure' => 'unit',
            'track_inventory' => false,
            'is_sellable' => true,
            'default_sale_price' => 1000,
            'active' => true,
        ]);
        $this->limpiar[] = fn () => DB::table('products')->where('id', $producto->id)->delete();

        $linea = AuditLog::query()
            ->where('auditable_type', Product::class)
            ->where('auditable_id', $producto->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($linea);
        $this->assertSame($this->usuario->name, $linea->user_name);
    }

    /* ------------------------------------------------------------------ */
    /*  La salida desde el panel del cliente */
    /* ------------------------------------------------------------------ */

    /**
     * La salida es una ruta propia porque se dispara desde dentro del panel del
     * cliente, donde el superadministrador no tiene ninguna pantalla suya.
     */
    public function test_la_ruta_de_salida_devuelve_al_superadmin(): void
    {
        $this->suplantacion()->iniciar($this->usuario);

        // El token se pide DESPUÉS de entrar: abrir la sesión de soporte
        // regenera la sesión, y con ella el token. En el navegador lo pone
        // @csrf en el formulario de la barra.
        $this->post(route('soporte.volver'), ['_token' => csrf_token()])
            ->assertRedirect('/super-admin');

        $this->assertSame($this->superAdmin->id, Auth::id());
    }

    /** Sin sesión de soporte abierta no revienta: devuelve a donde estaba. */
    public function test_la_ruta_de_salida_sin_sesion_no_revienta(): void
    {
        $this->actingAs($this->usuario);

        $this->from('/app')
            ->post(route('soporte.volver'), ['_token' => csrf_token()])
            ->assertRedirect('/app');

        $this->assertSame($this->usuario->id, Auth::id());
    }

    /* ------------------------------------------------------------------ */
    /*  La barra de aviso */
    /* ------------------------------------------------------------------ */

    /**
     * El riesgo real de esto no es técnico: es que alguien olvide que está
     * dentro de la cuenta de un cliente. La barra tiene que estar.
     */
    public function test_la_barra_aparece_dentro_de_la_sesion_de_soporte(): void
    {
        $this->suplantacion()->iniciar($this->usuario);

        $html = view('partials.suplantacion-banner')->render();

        $this->assertStringContainsString('Sesión de soporte', $html);
        $this->assertStringContainsString($this->usuario->email, $html);
        $this->assertStringContainsString($this->superAdmin->name, $html);
        $this->assertStringContainsString('Volver al SuperAdmin', $html);

        $this->suplantacion()->terminar();
    }

    /** Y no aparece cuando el cliente entra por su cuenta. */
    public function test_la_barra_no_aparece_en_una_sesion_normal(): void
    {
        $this->actingAs($this->usuario);

        $this->assertSame('', trim(view('partials.suplantacion-banner')->render()));
    }

    /* ------------------------------------------------------------------ */
    /*  El panel */
    /* ------------------------------------------------------------------ */

    /** La acción está donde el usuario la pidió: en los usuarios de la empresa. */
    public function test_la_accion_esta_en_los_usuarios_de_la_empresa(): void
    {
        Livewire::test(UsersRelationManager::class, [
            'ownerRecord' => $this->empresa,
            'pageClass' => EditCompany::class,
        ])
            ->assertOk()
            ->assertTableActionVisible('entrarComo', $this->usuario)
            ->assertTableActionEnabled('entrarComo', $this->usuario);
    }

    /** Y sale deshabilitada cuando entrar no va a funcionar. */
    public function test_la_accion_sale_deshabilitada_si_el_usuario_no_puede_entrar(): void
    {
        $this->usuario->update(['active' => false]);

        Livewire::test(UsersRelationManager::class, [
            'ownerRecord' => $this->empresa,
            'pageClass' => EditCompany::class,
        ])
            ->assertOk()
            ->assertTableActionDisabled('entrarComo', $this->usuario->fresh());
    }

    /* ------------------------------------------------------------------ */
    /*  Auxiliares */
    /* ------------------------------------------------------------------ */

    private function suplantacion(): Suplantacion
    {
        return app(Suplantacion::class);
    }

    private function ultimaLineaDeBitacora(): int
    {
        return (int) AuditLog::query()->max('id');
    }

    /**
     * Una empresa que de verdad pueda recibir una sesión de soporte: activa,
     * con suscripción y con usuarios. Si la base de desarrollo no tiene
     * ninguna, no hay nada que probar.
     */
    private function empresaEnCondiciones(): Company
    {
        $empresa = Company::withoutGlobalScopes()
            ->where('active', true)
            ->whereHas('users', fn ($q) => $q->where('is_super_admin', false)
                ->where('is_accountant_portal', false)
                ->where('active', true))
            ->orderBy('id')
            ->get()
            ->first(fn (Company $c) => $c->hasActiveSubscription());

        if (! $empresa) {
            $this->markTestSkipped('No hay ninguna empresa en condiciones de login en la base de desarrollo.');
        }

        return $empresa;
    }

    private function usuarioDeLaEmpresa(): User
    {
        $usuario = User::query()
            ->where('company_id', $this->empresa->id)
            ->where('is_super_admin', false)
            ->where('is_accountant_portal', false)
            ->where('active', true)
            ->orderBy('id')
            ->firstOrFail();

        $original = ['active' => $usuario->active];
        $this->limpiar[] = fn () => DB::table('users')->where('id', $usuario->id)->update($original);

        $this->assertSame([], AccesoAlPanel::motivos($usuario),
            'El usuario elegido no está en condiciones de entrar.');

        return $usuario;
    }

    /**
     * Otro usuario de la misma empresa. Si la empresa de desarrollo tiene uno
     * solo, se crea: una prueba saltada no demuestra nada.
     */
    private function otroUsuarioDeLaEmpresa(): User
    {
        $otro = User::query()
            ->where('company_id', $this->empresa->id)
            ->where('is_super_admin', false)
            ->where('is_accountant_portal', false)
            ->where('active', true)
            ->where('id', '!=', $this->usuario->id)
            ->orderBy('id')
            ->first();

        if ($otro) {
            return $otro;
        }

        $otro = User::create([
            'company_id' => $this->empresa->id,
            'name' => 'Usuario ZZ soporte',
            'email' => 'usuariozzs'.random_int(1000, 9999).'@zz.test',
            'password' => bcrypt('zz'),
            'active' => true,
        ]);
        $this->limpiar[] = fn () => DB::table('users')->where('id', $otro->id)->delete();

        return $otro;
    }

    /** Otro superadministrador; si no existe, se crea uno y se borra al final. */
    private function otroSuperAdmin(): User
    {
        $otro = User::query()
            ->where('is_super_admin', true)
            ->where('id', '!=', $this->superAdmin->id)
            ->orderBy('id')
            ->first();

        if ($otro) {
            return $otro;
        }

        $otro = User::create([
            'company_id' => null,
            'name' => 'Super ZZ',
            'email' => 'superzz'.random_int(1000, 9999).'@zz.test',
            'password' => bcrypt('zz'),
            'is_super_admin' => true,
            'active' => true,
        ]);
        $this->limpiar[] = fn () => DB::table('users')->where('id', $otro->id)->delete();

        return $otro;
    }
}
