<?php

namespace App\Models\Banking;

use App\Models\Account;
use App\Models\ThirdParty;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * «Cuando el extracto diga esto, va contra esta cuenta.»
 *
 * El patrón se guarda normalizado —mayúsculas y sin tildes— para que
 * «Comisión» y «COMISION» sean la misma regla. Si se guardara tal cual, el
 * banco cambiaría una tilde un mes cualquiera y la regla dejaría de aplicar
 * sin que nadie entendiera por qué.
 */
class BankConceptRule extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'account_id', 'pattern',
        'counterpart_account_id', 'third_party_id',
        'veces_usada', 'created_by_user_id',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function counterpart(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counterpart_account_id');
    }

    public function thirdParty(): BelongsTo
    {
        return $this->belongsTo(ThirdParty::class);
    }

    /**
     * Deja el texto comparable: sin tildes, en mayúsculas y sin espacios de
     * más.
     */
    public static function normalizar(string $texto): string
    {
        $sinTildes = strtr(mb_strtoupper(trim($texto)), [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);

        return preg_replace('/\s+/', ' ', $sinTildes) ?? $sinTildes;
    }
}
