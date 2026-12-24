<?php

namespace App\Http\Controllers;

use App\Services\Support\Suplantacion;
use Illuminate\Http\RedirectResponse;
use Throwable;

/**
 * Salida de una sesión de soporte.
 *
 * La entrada se hace desde el SuperAdmin (una acción de Filament sobre el
 * usuario); la salida necesita una ruta propia porque se dispara desde DENTRO
 * del panel del cliente, donde el superadministrador ya no tiene acceso a
 * ninguna pantalla suya.
 *
 * Va por POST para que un enlace de otro sitio no pueda cerrarla: molesto más
 * que grave, pero el formulario cuesta lo mismo.
 */
class SoporteController extends Controller
{
    public function volverAlSuperAdmin(Suplantacion $suplantacion): RedirectResponse
    {
        try {
            $ruta = $suplantacion->terminar();
        } catch (Throwable $e) {
            // Sin sesión de soporte abierta no hay nada que cerrar; se devuelve
            // al usuario a donde estaba en vez de mostrarle un error.
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to($ruta);
    }
}
