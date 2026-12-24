<?php

namespace App\Services\Support;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Support\AccesoAlPanel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Sesión de soporte: el superadministrador entra al sistema COMO un usuario de
 * una empresa, y vuelve a su panel cuando termina.
 *
 * Existe porque la mitad de los reportes de soporte no se reproducen desde
 * afuera: dependen de los permisos de ese usuario, de su sede, de su turno de
 * caja abierto, del módulo que tiene activo. Hasta ahora la única forma de ver
 * lo que ve el cliente era pedirle la clave o cambiársela —dejándolo por fuera
 * mientras tanto—, y eso es peor que cualquier cosa que esto pueda causar.
 *
 * Tres decisiones que vale la pena defender:
 *
 * 1. **El superadministrador original nunca se pierde.** Su id queda en la
 *    sesión, no en la base: si el navegador se cierra, la sesión de soporte se
 *    acaba sola. No queda un estado «suplantando» que alguien pueda dejar
 *    colgado.
 *
 * 2. **No se entra a ciegas.** Si el usuario no podría entrar por sus propios
 *    medios —inactivo, empresa sin suscripción—, se dice por qué en vez de
 *    mandar al técnico a un 403 de Filament que no explica nada.
 *
 * 3. **Queda escrito en la bitácora DE LA EMPRESA**, no en un registro interno
 *    que solo nosotros vemos. El cliente tiene derecho a saber que soporte
 *    entró a su sistema, cuándo y como quién. Además, mientras la sesión está
 *    abierta, cada movimiento que se audite lleva pegado el nombre de quien lo
 *    hizo de verdad: sin eso, una factura creada por soporte aparecería firmada
 *    por el cajero del cliente.
 */
class Suplantacion
{
    /** Quién entró (el superadministrador), mientras dure la sesión. */
    public const CLAVE_ACTOR = 'suplantacion.actor_id';

    /** Desde cuándo, para mostrarlo en la barra y en la bitácora. */
    public const CLAVE_DESDE = 'suplantacion.desde';

    public function __construct(protected AuditRecorder $bitacora) {}

    /**
     * ¿Esta petición ocurre dentro de una sesión de soporte?
     *
     * Se pregunta por el almacén de sesión del contenedor y no por
     * `request()->session()`, que revienta cuando la petición no tiene sesión
     * asociada. Sin empezar, el almacén responde que no tiene nada, que es la
     * respuesta correcta en una cola o en un comando de consola —y esto se
     * consulta en cada entrada de bitácora, también en las que escribe un job.
     */
    public function activa(): bool
    {
        return session()->has(self::CLAVE_ACTOR);
    }

    /** El superadministrador que está detrás, o null si nadie lo está. */
    public function actor(): ?User
    {
        if (! $this->activa()) {
            return null;
        }

        return User::query()->find(session()->get(self::CLAVE_ACTOR));
    }

    public function desde(): ?Carbon
    {
        if (! $this->activa()) {
            return null;
        }

        $valor = session()->get(self::CLAVE_DESDE);

        return $valor ? Carbon::parse($valor) : null;
    }

    /**
     * Cómo firmar lo que se haga durante la sesión: «Juan David (SuperAdmin)».
     * Null cuando no hay sesión de soporte, que es el caso normal.
     */
    public function firmaDelActor(): ?string
    {
        $actor = $this->actor();

        return $actor ? $actor->fullName().' (SuperAdmin)' : null;
    }

    /**
     * Entra como $objetivo. Devuelve la ruta del panel al que hay que mandarlo.
     *
     * @throws RuntimeException  con el motivo, para mostrarlo tal cual.
     */
    public function iniciar(User $objetivo, ?string $motivo = null): string
    {
        // El anidamiento se revisa ANTES de quién es el autenticado: dentro de
        // una sesión de soporte el autenticado ya es el cliente, así que la
        // comprobación de superadministrador contestaría «no eres
        // superadministrador» —cierto, pero inútil— en vez de decir lo único
        // que hay que hacer, que es volver primero.
        if ($this->activa()) {
            throw new RuntimeException(
                'Ya estás dentro de una sesión de soporte. Vuelve al SuperAdmin antes de entrar como otro usuario.'
            );
        }

        $actor = Auth::user();

        if (! $actor instanceof User || ! $actor->is_super_admin) {
            throw new RuntimeException('Solo un superadministrador puede abrir una sesión de soporte.');
        }

        if ($objetivo->getKey() === $actor->getKey()) {
            throw new RuntimeException('Ya estás dentro de tu propia cuenta.');
        }

        // Entrar como otro superadministrador no ayuda a ningún cliente y sí
        // abre un camino para que un panel de soporte se vuelva otro.
        if ($objetivo->is_super_admin) {
            throw new RuntimeException('No se puede entrar como otro superadministrador.');
        }

        $motivos = AccesoAlPanel::motivos($objetivo);
        if ($motivos !== []) {
            throw new RuntimeException(
                'Este usuario no puede entrar al sistema: '.implode(' ', $motivos)
            );
        }

        // Se escribe ANTES de cambiar de usuario, para que la línea quede
        // firmada por el superadministrador y no por el cliente.
        $this->bitacora->accion(
            $objetivo,
            AuditLog::EVENT_SUPPORT_SESSION_STARTED,
            array_filter([
                'usuario' => $objetivo->email,
                'soporte' => $actor->fullName().' <'.$actor->email.'>',
                // El motivo es opcional pero es lo que vuelve útil la línea
                // para el cliente: «entró por el caso del POS», no solo «entró».
                'motivo' => trim((string) $motivo) ?: null,
            ]),
            $objetivo->fullName().' <'.$objetivo->email.'>',
            $actor,
        );

        session()->put(self::CLAVE_ACTOR, $actor->getKey());
        session()->put(self::CLAVE_DESDE, now()->toDateTimeString());

        $this->autenticar($objetivo);

        return AccesoAlPanel::rutaDe($objetivo);
    }

    /**
     * Vuelve al superadministrador. Devuelve su ruta de panel.
     *
     * @throws RuntimeException
     */
    public function terminar(): string
    {
        $actor = $this->actor();

        if (! $actor) {
            throw new RuntimeException('No hay ninguna sesión de soporte abierta.');
        }

        $suplantado = Auth::user();
        $desde = $this->desde();

        if ($suplantado instanceof User) {
            $this->bitacora->accion(
                $suplantado,
                AuditLog::EVENT_SUPPORT_SESSION_ENDED,
                [
                    'usuario' => $suplantado->email,
                    'soporte' => $actor->fullName().' <'.$actor->email.'>',
                    'duracion' => $desde ? $desde->diffAsCarbonInterval(now())->forHumans() : null,
                ],
                $suplantado->fullName().' <'.$suplantado->email.'>',
                $actor,
            );
        }

        // Se vuelve a autenticar ANTES de borrar las claves de la sesión, no
        // después: mientras existan, el sistema sabe que este cambio de usuario
        // es parte de una sesión de soporte y no un ingreso de verdad. Al revés,
        // volver al SuperAdmin le estamparía al superadministrador una fecha de
        // «último ingreso» por cada caso que atiende.
        $this->autenticar($actor);

        session()->forget([self::CLAVE_ACTOR, self::CLAVE_DESDE]);

        return AccesoAlPanel::rutaDe($actor);
    }

    /**
     * Cambia el usuario de la sesión.
     *
     * El `put` del hash de la contraseña no es opcional: los paneles usan el
     * middleware `AuthenticateSession`, que en cada petición compara el hash
     * guardado en la sesión contra el del usuario autenticado y cierra la
     * sesión si no coinciden. Sin esta línea, entrar como el cliente funciona y
     * la siguiente página lo saca al login —con el superadministrador perdido
     * de paso, porque su id vivía en esa misma sesión.
     *
     * El `regenerate` evita que el identificador de sesión con el que se entró
     * siga sirviendo para el usuario nuevo. Conserva los datos, así que las
     * claves de arriba sobreviven.
     */
    protected function autenticar(User $usuario): void
    {
        session()->regenerate();

        // `Auth::login` dispara el evento Login, que la bitácora anota como
        // «Inició sesión». Esa línea aquí miente: diría que el cajero del
        // cliente entró a las once de la noche, y el administrador se pondría a
        // buscar a un empleado que estaba durmiendo. Lo que de verdad pasó ya
        // queda escrito arriba con nombre propio, así que este tramo se calla.
        $this->bitacora->pausar();

        try {
            Auth::login($usuario);
        } finally {
            $this->bitacora->reanudar();
        }

        session()->put(
            'password_hash_'.Auth::getDefaultDriver(),
            $usuario->getAuthPassword(),
        );
    }
}
