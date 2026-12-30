<?php

namespace App\Models;

use App\Models\Dian\Resolution;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota de ajuste a un documento soporte ya aceptado por la DIAN.
 *
 * Usa los mismos estados y columnas DIAN que PurchaseInvoice, para que
 * SupportDocumentSender trate a los dos igual.
 */
class SupportDocumentNote extends Model
{
    use BelongsToCompany;

    public const DEVOLUCION = 1;

    public const ANULACION = 2;

    /** Conceptos de la DIAN (anexo del documento soporte, tabla 16.2.4). */
    public const REASONS = [
        self::ANULACION => 'Anulación del documento soporte',
        self::DEVOLUCION => 'Devolución parcial de bienes o no aceptación parcial del servicio',
        3 => 'Rebaja o descuento',
        4 => 'Ajuste de precio',
        5 => 'Otros',
    ];

    protected $fillable = [
        'company_id', 'purchase_invoice_id', 'dian_resolution_id', 'prefix', 'number',
        'reason_code', 'notes', 'lines', 'subtotal', 'tax_total', 'total', 'retention_total',
        'dian_status', 'dian_status_code', 'dian_sent_at', 'cufe', 'qr_url',
        'dian_error_message', 'dian_response', 'applied_at', 'journal_entry_id', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'reason_code' => 'integer',
            'lines' => 'array',
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'retention_total' => 'decimal:2',
            'dian_sent_at' => 'datetime',
            'dian_response' => 'array',
            'applied_at' => 'datetime',
        ];
    }

    public function supportDocument(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id');
    }

    public function dianResolution(): BelongsTo
    {
        return $this->belongsTo(Resolution::class, 'dian_resolution_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function esAnulacion(): bool
    {
        return $this->reason_code === self::ANULACION;
    }

    public function isAccepted(): bool
    {
        return $this->dian_status === PurchaseInvoice::DIAN_ACCEPTED;
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason_code] ?? (string) $this->reason_code;
    }

    public function fullNumber(): string
    {
        return $this->prefix.'-'.str_pad((string) $this->number, 6, '0', STR_PAD_LEFT);
    }
}
