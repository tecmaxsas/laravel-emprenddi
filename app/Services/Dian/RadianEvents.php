<?php

namespace App\Services\Dian;

/**
 * El catálogo de eventos RADIAN: qué le pedimos al proveedor y cómo lo
 * conoce la DIAN.
 *
 * ---------------------------------------------------------------------
 * ESTE MAPEO SE TOMÓ DE UNA DOCUMENTACIÓN QUE SE CONTRADICE
 * ---------------------------------------------------------------------
 *
 * El manual del proveedor trae el mapeo tres veces y no coinciden. La tabla
 * de códigos, el diagrama de flujo y las reglas de negocio dicen lo mismo:
 *
 *   1 → 030 acuse de recibo · 2 → 031 rechazo · 3 → 032 recibo del bien
 *   4 → 033 aceptación expresa · 5 → 034 aceptación tácita
 *
 * Pero la sección de EJEMPLOS dice otra cosa: titula «Evento 031» un cuerpo
 * con `event_id: 2` llamándolo recibo del bien, «Evento 032» uno con
 * `event_id: 3` llamándolo aceptación expresa, y «Evento 034» uno con
 * `event_id: 5` llamándolo rechazo.
 *
 * Se eligió el primero —coincide en tres sitios y es el único internamente
 * coherente: la regla «el 033 exige el 030 y el 032» solo tiene sentido con
 * ese mapeo—. Pero equivocarse aquí no es un detalle:
 *
 *   - mandar sin querer un 033 convierte la factura en TÍTULO VALOR
 *     negociable;
 *   - mandar sin querer un 031 es IRREVERSIBLE: esa factura ya no puede
 *     ser título valor nunca.
 *
 * Por eso `RadianEventSender` comprueba DESPUÉS de enviar qué evento quedó
 * registrado de verdad —la DIAN lo dice en el nombre del ApplicationResponse,
 * que empieza por «ar» + el código— y avisa si no es el que se pidió. Si el
 * mapeo estuviera mal, se sabe en el primer envío y no meses después.
 */
class RadianEvents
{
    public const ACUSE_DE_RECIBO = 1;
    public const RECHAZO = 2;
    public const RECIBO_DEL_BIEN = 3;
    public const ACEPTACION_EXPRESA = 4;
    public const ACEPTACION_TACITA = 5;

    /** event_id del proveedor => código con el que la DIAN lo conoce. */
    public const CODIGOS_DIAN = [
        self::ACUSE_DE_RECIBO => '030',
        self::RECHAZO => '031',
        self::RECIBO_DEL_BIEN => '032',
        self::ACEPTACION_EXPRESA => '033',
        self::ACEPTACION_TACITA => '034',
    ];

    public const NOMBRES = [
        self::ACUSE_DE_RECIBO => 'Acuse de recibo de la factura',
        self::RECHAZO => 'Rechazo / reclamo de la factura',
        self::RECIBO_DEL_BIEN => 'Recibo del bien o servicio',
        self::ACEPTACION_EXPRESA => 'Aceptación expresa',
        self::ACEPTACION_TACITA => 'Aceptación tácita',
    ];

    /** Lo que de verdad hace cada uno, para que nadie pulse a ciegas. */
    public const EFECTOS = [
        self::ACUSE_DE_RECIBO => 'Confirma ante la DIAN que recibiste la factura. Es el primer paso y no compromete nada.',
        self::RECHAZO => '⚠️ IRREVERSIBLE: la factura deja de poder ser título valor. El proveedor tendrá que emitir una nota crédito o una factura nueva.',
        self::RECIBO_DEL_BIEN => 'Confirma que recibiste la mercancía o el servicio. Hace falta antes de aceptar.',
        self::ACEPTACION_EXPRESA => '⚠️ Convierte la factura en TÍTULO VALOR negociable: el proveedor podrá venderla o endosarla a un tercero.',
        self::ACEPTACION_TACITA => 'La registra la DIAN sola a los 3 días hábiles. No se envía a mano.',
    ];

    /** Los que un usuario puede registrar desde la pantalla. */
    public const ENVIABLES = [
        self::ACUSE_DE_RECIBO,
        self::RECIBO_DEL_BIEN,
        self::ACEPTACION_EXPRESA,
        self::RECHAZO,
    ];

    /**
     * Qué eventos tienen que estar registrados ANTES de cada uno.
     *
     * La DIAN rechaza el 033 si no están el 030 y el 032, así que más vale
     * decírselo al usuario aquí que gastar un envío para que lo diga la DIAN
     * con el código de una regla.
     *
     * @var array<int, list<string>>
     */
    public const REQUISITOS = [
        self::ACEPTACION_EXPRESA => ['030', '032'],
        self::RECIBO_DEL_BIEN => ['030'],
    ];

    public const MOTIVOS_DE_RECHAZO = [
        1 => 'Bienes no recibidos',
        2 => 'Servicio no prestado',
        3 => 'No se reconoce la operación',
        4 => 'Discrepancia en precio, cantidad o calidad',
    ];

    public static function codigo(int $eventId): ?string
    {
        return self::CODIGOS_DIAN[$eventId] ?? null;
    }

    public static function nombre(int $eventId): string
    {
        return self::NOMBRES[$eventId] ?? ('Evento '.$eventId);
    }

    /** «030 — Acuse de recibo de la factura», que es como hay que enseñarlo. */
    public static function etiqueta(int $eventId): string
    {
        return trim((self::codigo($eventId) ?? '').' — '.self::nombre($eventId));
    }

    public static function exigeMotivo(int $eventId): bool
    {
        return $eventId === self::RECHAZO;
    }
}
