<?php

namespace App\Models\Dian;

use App\Models\PurchaseInvoice;
use App\Models\ThirdParty;
use App\Models\User;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una factura que otro nos emitió, traída de la DIAN.
 *
 * Es un HECHO, no una decisión: la DIAN dice que este proveedor nos facturó
 * esto. No se edita. Lo que sí se decide es qué hacer con él —causarlo como
 * factura de compra, o marcarlo como ignorado diciendo por qué—.
 */
class ReceivedDocument extends Model
{
    use BelongsToCompany;

    protected $table = 'dian_received_documents';

    public const STATUS_PENDING = 'pending';
    public const STATUS_CAUSADA = 'causada';
    public const STATUS_IGNORADA = 'ignorada';

    public const STATUSES = [
        self::STATUS_PENDING => 'Por causar',
        self::STATUS_CAUSADA => 'Causada',
        self::STATUS_IGNORADA => 'Ignorada',
    ];

    protected $fillable = [
        'company_id', 'cufe', 'environment', 'document_type',
        'prefix', 'number', 'folio', 'issue_date',
        'supplier_document', 'supplier_name',
        'subtotal', 'tax_total', 'total', 'currency',
        'radian_status', 'xml', 'payload',
        'status', 'ignore_reason',
        'purchase_invoice_id', 'third_party_id',
        'extracted_at', 'extracted_by_user_id',
        'causada_at', 'causada_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'extracted_at' => 'datetime',
            'causada_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'payload' => 'array',
        ];
    }

    public function purchaseInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(ThirdParty::class, 'third_party_id');
    }

    public function causadaBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'causada_by_user_id');
    }

    public function scopePendientes(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function estaCausada(): bool
    {
        return $this->status === self::STATUS_CAUSADA;
    }

    public function etiquetaDelEstado(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /**
     * Los renglones del documento, tal como los dio la DIAN.
     *
     * @return list<array<string, mixed>>
     */
    public function lineas(): array
    {
        $lineas = $this->payload['LineItems'] ?? [];

        return is_array($lineas) ? array_values($lineas) : [];
    }

    public function etiqueta(): string
    {
        return trim(($this->folio ?: $this->number ?: 'Documento').' — '.($this->supplier_name ?: $this->supplier_document));
    }
}
