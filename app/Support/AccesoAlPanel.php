<?php

namespace App\Support;

use App\Models\User;

/**
 * Por qué un usuario no puede entrar, dicho en español.
 *
 * `User::canAccessPanel()` revisa cuatro cosas y devuelve un booleano, y el
 * formulario de login responde lo mismo en todos los casos: «credenciales
 * incorrectas». Desde soporte eso se lee como «el sistema está dañado», y la
 * causa real —una suscripción vencida— no aparece por ningún lado.
 *
 * Esto traduce ese booleano a motivos. Lo usan el cambio de contraseña del
 * SuperAdmin (para avisar que con la clave nueva tampoco va a poder entrar) y
 * la sesión de soporte (que si no, mandaría al técnico a un 403).
 *
 * Es a propósito el único sitio donde viven esas razones: cuando estaban
 * copiadas en la pantalla de usuarios, cambiar la regla en el modelo dejaba el
 * mensaje mintiendo.
 */
class AccesoAlPanel
{
    /** A qué panel entra este usuario. */
    public static function panelDe(User $usuario): string
    {
        return match (true) {
            (bool) $usuario->is_super_admin => 'super-admin',
            (bool) $usuario->is_accountant_portal => 'contador',
            default => 'app',
        };
    }

    /** La ruta de ese panel: /app, /contador, /super-admin. */
    public static function rutaDe(User $usuario): string
    {
        return '/'.self::panelDe($usuario);
    }

    /**
     * Lo que va a seguir impidiendo el login aunque la clave sea correcta.
     *
     * Sigue el mismo orden de `canAccessPanel()`: primero el usuario, después
     * su empresa. Vacío significa que sí puede entrar.
     *
     * @return list<string>
     */
    public static function motivos(User $usuario): array
    {
        $motivos = [];

        if (! $usuario->active) {
            $motivos[] = 'El usuario está inactivo. Actívalo con el botón «Activar».';
        }

        // Un superadministrador no depende de ninguna empresa: el resto de las
        // comprobaciones no aplican.
        if ($usuario->is_super_admin) {
            return $motivos;
        }

        if (! $usuario->company_id) {
            $motivos[] = 'El usuario no está asignado a ninguna empresa.';

            return $motivos;
        }

        $empresa = $usuario->company;

        if (! $empresa) {
            $motivos[] = 'La empresa del usuario ya no existe.';

            return $motivos;
        }

        if (! $empresa->active) {
            $motivos[] = 'La empresa está inactiva.';
        }

        if (! $empresa->hasActiveSubscription()) {
            $motivos[] = 'La empresa no tiene suscripción activa.';
        }

        return $motivos;
    }
}
