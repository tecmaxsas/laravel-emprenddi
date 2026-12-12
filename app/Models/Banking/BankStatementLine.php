<?php

namespace App\Models\Banking;

use App\Models\JournalEntryLine;
use App\Models\User;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un movimiento del extracto del banco.
 *
 * `amount` va con signo normalizado: positivo entra plata, negativo sale.
 * Es el mismo criterio que la cuenta en los libros —el banco es un activo—
 * así que cruzar es comparar dos números comparables.
 */
class BankStatementLine extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDIENTE = 'pendiente';
    public const STATUS_CONCILIADA = 'conciliada';
    public const STATUS_IGNORADA = 'ignorada';

    public const STATUSES = [
        self::STATUS_PENDIENTE => 'Sin cruzar',
        self::STATUS_CONCILIADA => 'Conciliada',
        self::STATUS_IGNORADA => 'Ignorada',
    ];

    public const MATCH_AUTO = 'automatico';
    public const MATCH_MANUAL = 'manual';

    protected $fillable = [
        'company_id', 'bank_statement_id',
        'date', 'description', 'reference', 'amount', 'balance',
        'status', 'ignore_reason',
        'journal_entry_line_id', 'journal_entry_id',
        'match_type', 'matched_at', 'matched_by_user_id',
        'raw',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'decimal:2',
            'balance' => 'decimal:2',
            'matched_at' => 'datetime',
            'raw' => 'array',
        ];
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    public function journalLine(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class, 'journal_entry_line_id');
    }

    /** El asiento que nació de esta línea, cuando se contabilizó desde aquí. */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(\App\Models\JournalEntry::class, 'journal_entry_id');
    }

    public function matchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_by_user_id');
    }

    public function scopePendientes(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDIENTE);
    }

    public function estaConciliada(): bool
    {
        return $this->status === self::STATUS_CONCILIADA;
    }

    /** Entró plata a la cuenta. */
    public function esEntrada(): bool
    {
        return (float) $this->amount > 0;
    }

    public function etiquetaDelEstado(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
