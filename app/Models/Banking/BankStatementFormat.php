<?php

namespace App\Models\Banking;

use App\Models\Account;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cómo se lee el archivo del banco de esta cuenta.
 *
 * Se recuerda por cuenta bancaria: cada cuenta es de un banco y el formato
 * no cambia de un mes al siguiente. Sin esto habría que volver a decirle al
 * sistema qué es cada columna en cada carga, y entonces «automático» sería
 * un decir.
 */
class BankStatementFormat extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'account_id', 'name', 'header_row',
        'date_column', 'description_column', 'reference_column',
        'amount_column', 'debit_column', 'credit_column', 'balance_column',
        'date_format',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * ¿El banco separa débito y crédito en dos columnas?
     *
     * Unos traen un solo valor con signo y otros dos columnas. Saberlo
     * decide cómo se calcula el signo del movimiento, que es lo que hace
     * que un retiro no se cruce con una consignación del mismo valor.
     */
    public function usaDebitoYCredito(): bool
    {
        return $this->debit_column !== null || $this->credit_column !== null;
    }

    public function estaCompleto(): bool
    {
        return $this->date_column !== null
            && ($this->amount_column !== null || $this->usaDebitoYCredito());
    }
}
