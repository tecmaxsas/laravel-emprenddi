<?php

namespace App\Models\Dian;

use App\Models\Account;
use App\Models\Product;
use App\Models\ThirdParty;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * «El código X de este proveedor es este producto mío.»
 *
 * Es lo que hace que causar una factura electrónica valga la pena. La
 * factura trae los códigos del PROVEEDOR; emparejarlos a mano en cada
 * factura costaría más que teclearla. Emparejado una vez, la siguiente
 * factura de ese proveedor se causa sola.
 *
 * La llave es (proveedor, código): el mismo código significa cosas distintas
 * en dos proveedores, y dar por hecho que no sería meter el producto
 * equivocado en el inventario.
 *
 * Apunta a un producto O a una cuenta, no a los dos: lo que es inventario
 * tiene producto; el arriendo y la papelería tienen cuenta de gasto.
 */
class SupplierProductMap extends Model
{
    use BelongsToCompany;

    protected $table = 'dian_supplier_product_map';

    protected $fillable = [
        'company_id', 'third_party_id',
        'supplier_code', 'supplier_description',
        'product_id', 'account_id', 'created_by_user_id',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(ThirdParty::class, 'third_party_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function estaResuelto(): bool
    {
        return $this->product_id !== null || $this->account_id !== null;
    }
}
