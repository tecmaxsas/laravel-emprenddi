<?php

namespace App\Models\Dian;

use App\Models\User;
use App\Services\Dian\RadianEvents;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un intento de registrar un evento RADIAN ante la DIAN.
 *
 * Se guardan también los que fallaron: el motivo del rechazo de la DIAN es
 * lo único que explica por qué una factura no llegó a ser título valor, y un
 * rechazo registrado es irreversible.
 */
class RadianEvent extends Model
{
    use BelongsToCompany;

    protected $table = 'dian_radian_events';

    public const STATUS_ENVIADO = 'enviado';
    public const STATUS_RECHAZADO = 'rechazado';
    public const STATUS_ERROR = 'error';

    public const STATUSES = [
        self::STATUS_ENVIADO => 'Aceptado por la DIAN',
        self::STATUS_RECHAZADO => 'Rechazado por la DIAN',
        self::STATUS_ERROR => 'No llegó a la DIAN',
    ];

    protected $fillable = [
        'company_id', 'received_document_id',
        'event_id', 'dian_code', 'type_rejection_id',
        'status', 'cude', 'xml_file_name', 'dian_code_confirmado',
        'message', 'response', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return ['response' => 'array'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ReceivedDocument::class, 'received_document_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function fueAceptado(): bool
    {
        return $this->status === self::STATUS_ENVIADO;
    }

    public function etiqueta(): string
    {
        return RadianEvents::etiqueta((int) $this->event_id);
    }

    /**
     * ¿La DIAN registró un evento distinto del que pedimos?
     *
     * Si pasa, el mapeo entre el `event_id` del proveedor y el código DIAN
     * está mal, y eso hay que saberlo de inmediato: un evento equivocado
     * puede convertir la factura en título valor o rechazarla para siempre.
     */
    public function registroOtroEvento(): bool
    {
        return $this->dian_code_confirmado !== null
            && $this->dian_code_confirmado !== $this->dian_code;
    }
}
