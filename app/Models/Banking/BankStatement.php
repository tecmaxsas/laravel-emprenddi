<?php

namespace App\Models\Banking;

use App\Models\Account;
use App\Models\User;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un extracto bancario cargado: el lado del banco de la conciliación. */
class BankStatement extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'account_id', 'file_name',
        'period_from', 'period_to',
        'opening_balance', 'closing_balance', 'lines_count',
        'uploaded_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'period_from' => 'date',
            'period_to' => 'date',
            'opening_balance' => 'decimal:2',
            'closing_balance' => 'decimal:2',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function etiqueta(): string
    {
        return trim(($this->account?->code ?? '').' · '
            .($this->period_from?->format('Y-m-d') ?? '').' a '
            .($this->period_to?->format('Y-m-d') ?? ''));
    }
}
