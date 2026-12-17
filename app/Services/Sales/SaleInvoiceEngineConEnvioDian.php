<?php

namespace App\Services\Sales;

use App\Jobs\SendInvoiceToDian;
use App\Models\CustomerAdvance;
use App\Models\SaleInvoice;

/**
 * Al contabilizar una factura electronica, deja encolado su envio a la DIAN.
 *
 * Antes solo los POS transmitian: la factura hecha desde el formulario (o
 * desde un pedido, una remision o una cotizacion) quedaba en «Pendiente DIAN»
 * hasta que alguien pulsara «Enviar a DIAN», y nada en pantalla lo recordaba.
 * TRONITEC acumulo asi 713 facturas sin transmitir entre el 20-oct y el
 * 15-dic de 2026.
 *
 * Los origenes de POS se excluyen porque ya transmiten ellos mismos, de forma
 * sincronica (PosDianTransmitter), para imprimir el tiquete con CUFE. Encolar
 * tambien desde aqui podria mandar la factura dos veces a la vez.
 *
 * SaleInvoiceEngine.php es de root y no se puede editar; esta subclase se
 * registra en AppServiceProvider para que app(SaleInvoiceEngine::class) la
 * use. Si algun dia se puede editar el original, mover esto alla y borrarla.
 */
class SaleInvoiceEngineConEnvioDian extends SaleInvoiceEngine
{
    /** Origenes que transmiten por su cuenta al contabilizar. */
    private const ORIGENES_QUE_TRANSMITEN = [
        SaleInvoice::ORIGIN_POS,
        SaleInvoice::ORIGIN_RESTAURANT,
        SaleInvoice::ORIGIN_PARKING,
        SaleInvoice::ORIGIN_HOTEL,
        SaleInvoice::ORIGIN_BILLIARDS,
    ];

    public function post(SaleInvoice $invoice, bool $allowNegativeStock = false): SaleInvoice
    {
        $contabilizada = parent::post($invoice, $allowNegativeStock);

        // dispatchFor descarta las facturas POS, las ya aceptadas y las no
        // contabilizadas, y despacha afterCommit: si quien llama envuelve
        // esto en su propia transaccion, el job sale solo cuando se confirma.
        if (! in_array($contabilizada->origin, self::ORIGENES_QUE_TRANSMITEN, true)) {
            SendInvoiceToDian::dispatchFor($contabilizada);
        }

        return $contabilizada;
    }

    /**
     * Al corregir una venta, los pagos que venian de un anticipo devuelven
     * ese dinero al saldo a favor del cliente antes de borrarse.
     *
     * El original reversa el asiento del pago y lo borra, pero deja el
     * anticipo marcado como aplicado: el abono queda gastado en nada. Asi la
     * factura vuelve a mostrar saldo pendiente mientras el estado de cuenta
     * (que cuenta el anticipo completo) la da por pagada. PERFUM BY ALEJA
     * VELASQUEZ (empresa 21) quedo con $1.411.518 de diferencia el 19-nov-2026
     * por una correccion de L108-433 desde el POS. PaymentDeleter ya lo hacia.
     */
    protected function revertirPagos(SaleInvoice $invoice): void
    {
        foreach ($invoice->payments as $payment) {
            if (! $payment->customer_advance_id) {
                continue;
            }

            $anticipo = CustomerAdvance::withoutGlobalScopes()->find($payment->customer_advance_id);

            if ($anticipo) {
                // Nunca por debajo de cero, igual que PaymentDeleter.
                $anticipo->update([
                    'applied_amount' => max(0, round((float) $anticipo->applied_amount - (float) $payment->amount, 2)),
                ]);
            }
        }

        parent::revertirPagos($invoice);
    }
}
