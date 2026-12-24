<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\Support\Suplantacion;
use App\Support\UltimoIngreso;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «¿Hace cuánto que no entra este usuario?»
 *
 * La columna `last_login_at` existía desde el principio y tres pantallas la
 * mostraban, pero nadie la escribía: decía «Nunca» para todo el mundo, incluido
 * el cliente que acababa de entrar. Soporte respondía esa pregunta adivinando.
 *
 * Usa la base de desarrollo y deshace lo que toca.
 */
class UltimoIngresoTest extends TestCase
{
    private User $usuario;

    private User $superAdmin;

    /** @var list<callable> */
    private array $limpiar = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::query()
            ->where('is_super_admin', true)
            ->orderBy('id')
            ->firstOrFail();

        $this->usuario = $this->usuarioDeEmpresa();

        $this->startSession();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->limpiar) as $fn) {
            $fn();
        }
        $this->limpiar = [];

        parent::tearDown();
    }

    /** Entrar deja la fecha. */
    public function test_al_entrar_se_anota_la_fecha(): void
    {
        DB::table('users')->where('id', $this->usuario->id)->update(['last_login_at' => null]);

        Auth::login($this->usuario);

        $this->assertNotNull($this->usuario->fresh()->last_login_at,
            'La columna que tres pantallas muestran siguió diciendo «Nunca».');
    }

    /** Y la actualiza, no solo la estrena. */
    public function test_la_fecha_se_actualiza_en_cada_ingreso(): void
    {
        $vieja = now()->subMonth();
        DB::table('users')->where('id', $this->usuario->id)
            ->update(['last_login_at' => $vieja]);

        Auth::login($this->usuario);

        $this->assertTrue(
            $this->usuario->fresh()->last_login_at->gt($vieja->addDay()),
            'Se quedó con la fecha del ingreso anterior.',
        );
    }

    /**
     * No mueve `updated_at`.
     *
     * Si lo moviera, quien pregunte «¿quién modificó este usuario?» vería una
     * modificación por cada vez que el empleado abre el sistema.
     */
    public function test_entrar_no_cuenta_como_modificar_el_usuario(): void
    {
        $antes = DB::table('users')->where('id', $this->usuario->id)->value('updated_at');

        Auth::login($this->usuario);

        $this->assertSame($antes,
            DB::table('users')->where('id', $this->usuario->id)->value('updated_at'));
    }

    /** Un intento fallido no es un ingreso. */
    public function test_un_intento_fallido_no_anota_nada(): void
    {
        DB::table('users')->where('id', $this->usuario->id)->update(['last_login_at' => null]);

        event(new Failed('web', $this->usuario, ['email' => $this->usuario->email]));

        $this->assertNull($this->usuario->fresh()->last_login_at);
    }

    /**
     * Una sesión de soporte NO le estampa la fecha al cliente.
     *
     * Entrar como él autentica su cuenta, pero él no entró: pisar su fecha
     * borraría justo el dato por el que se mira la columna, y encima lo dejaría
     * pareciendo activo.
     */
    public function test_la_sesion_de_soporte_no_pisa_la_fecha_del_cliente(): void
    {
        $vieja = now()->subMonths(2)->startOfSecond();
        DB::table('users')->where('id', $this->usuario->id)
            ->update(['last_login_at' => $vieja]);

        $this->actingAs($this->superAdmin);
        app(Suplantacion::class)->iniciar($this->usuario->fresh());

        $this->assertSame(
            $vieja->toDateTimeString(),
            $this->usuario->fresh()->last_login_at->toDateTimeString(),
            'La sesión de soporte dejó al cliente pareciendo que entró hoy.',
        );
    }

    /** Y volver al SuperAdmin tampoco se la estampa a quien atiende. */
    public function test_volver_del_soporte_no_cuenta_como_ingreso(): void
    {
        $vieja = now()->subMonths(3)->startOfSecond();
        DB::table('users')->where('id', $this->superAdmin->id)
            ->update(['last_login_at' => $vieja]);
        $this->limpiar[] = fn () => DB::table('users')->where('id', $this->superAdmin->id)
            ->update(['last_login_at' => null]);

        $this->actingAs($this->superAdmin);
        $suplantacion = app(Suplantacion::class);
        $suplantacion->iniciar($this->usuario->fresh());
        $suplantacion->terminar();

        $this->assertSame(
            $vieja->toDateTimeString(),
            $this->superAdmin->fresh()->last_login_at->toDateTimeString(),
            'Atender un caso le movió la fecha de último ingreso al de soporte.',
        );
    }

    /** El ayudante no revienta con un usuario sin sesión de por medio. */
    public function test_se_puede_anotar_directamente(): void
    {
        DB::table('users')->where('id', $this->usuario->id)->update(['last_login_at' => null]);

        UltimoIngreso::anotar($this->usuario);

        $this->assertNotNull($this->usuario->fresh()->last_login_at);
    }

    private function usuarioDeEmpresa(): User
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

        $usuario = User::query()
            ->where('company_id', $empresa->id)
            ->where('is_super_admin', false)
            ->where('is_accountant_portal', false)
            ->where('active', true)
            ->orderBy('id')
            ->firstOrFail();

        $original = DB::table('users')->where('id', $usuario->id)
            ->value('last_login_at');
        $this->limpiar[] = fn () => DB::table('users')->where('id', $usuario->id)
            ->update(['last_login_at' => $original]);

        return $usuario;
    }
}
