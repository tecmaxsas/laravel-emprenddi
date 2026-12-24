<?php

namespace App\Support;

use App\Models\User;
use App\Services\Support\Suplantacion;
use Illuminate\Support\Facades\DB;

/**
 * Cuándo entró por última vez cada usuario.
 *
 * La columna `last_login_at` existe desde el principio y tres pantallas la
 * muestran —los usuarios del SuperAdmin, los del portal contable y los de la
 * propia empresa—, pero nadie la escribía: decía «Nunca» para todo el mundo,
 * incluido el cliente que acababa de entrar. Soporte respondía «¿hace cuánto
 * que no entra este usuario?» adivinando.
 *
 * Se escribe en el evento `Login`, que es el único momento en que de verdad
 * alguien entra: las peticiones siguientes reusan la sesión y no vuelven a
 * dispararlo.
 */
class UltimoIngreso
{
    public static function anotar(User $usuario): void
    {
        // Una sesión de soporte autentica la cuenta del cliente, pero el
        // cliente no entró. Pisar su fecha con la nuestra borraría justo el
        // dato por el que se mira esta columna —«¿hace cuánto que no entra?»—
        // y encima lo dejaría pareciendo activo.
        if (app(Suplantacion::class)->activa()) {
            return;
        }

        // Update directo y no `save()`: `last_login_at` no está en $fillable, y
        // tocar el modelo movería `updated_at` en cada ingreso. Quien pregunta
        // «¿quién modificó este usuario?» vería una modificación por cada vez
        // que el empleado abre el sistema.
        DB::table('users')
            ->where('id', $usuario->getKey())
            ->update(['last_login_at' => now()]);
    }
}
