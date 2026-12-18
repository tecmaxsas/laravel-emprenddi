<?php

namespace App\Services\Sales;

use App\Models\CashRegisterSession;
use App\Models\CustomerAdvance;
use App\Models\Hotel\Reservation;
use App\Models\Payment;
use App\Models\ThirdParty;
use App\Support\ClockFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Borrar o corregir un abono (o anticipo) registrado desde el estado de cuenta.
 *
 * Un abono no es una fila suelta. Al registrarlo se reparte entre lo que el
 * cliente debe —primero el saldo de apertura, luego las facturas de la mas
 * vieja a la mas nueva— y cada pedazo aplicado a una factura es un cobro con
 * su asiento. Borrarlo con un `delete()` dejaria esas facturas pagadas con
 * plata que ya no existe.
 *
 * Asi que borrar es deshacer, en orden:
 *
 *   1. Cada cobro que salio del abono, por PaymentDeleter: reversa su asiento,
 *      devuelve el monto al abono y vuelve a subir el saldo de la factura.
 *   2. Lo que se aplico al saldo de apertura, que no tiene cobro propio: lo
 *      que le queda aplicado al abono despues del paso 1 es exactamente eso.
 *   3. El abono mismo. Al desaparecer, el turno de caja en que entro deja de
 *      contarlo (CashSessionSummary suma los abonos vivos del turno).
 *
 * Corregir es borrar y volver a registrar con los datos nuevos, igual que
 * PaymentEditor hace con los cobros: el abono nuevo se reparte otra vez por el
 * camino normal y nada queda apuntando a una cifra vieja.
 *
 * Todo en una transaccion: si algo falla, el abono queda como estaba.
 */
class CustomerAdvanceEditor
{
    public function __construct(
        private readonly PaymentDeleter $cobros,
        private readonly CustomerAdvanceService $abonos,
    ) {}

    /** Por que no se puede borrar ni corregir este abono, o null si si se puede. */
    public function motivoParaNoTocar(CustomerAdvance $abono): ?string
    {
        // El abono es plata que entro a un turno. Si el turno ya se arqueo,
        // quitarlo deja ese cierre descuadrado para siempre.
        $turno = $abono->cash_register_session_id
            ? CashRegisterSession::withoutGlobalScopes()->find($abono->cash_register_session_id)
            : null;

        if ($turno && $turno->status !== CashRegisterSession::STATUS_OPEN) {
            return sprintf(
                'Este %s entró en un turno de caja ya cerrado (%s). Borrarlo dejaría descuadrado '
                .'el arqueo de ese turno.',
                mb_strtolower($abono->etiquetaDelTipo()),
                $turno->closed_at?->format(ClockFormat::datetime()) ?? 'cerrado',
            );
        }

        if ($this->esDepositoDeHotel($abono)) {
            return 'Este anticipo es el depósito de una reserva del hotel. Corrígelo desde la reserva.';
        }

        foreach ($this->cobrosDe($abono) as $cobro) {
            if ($razon = $this->cobros->motivoParaNoBorrar($cobro)) {
                $factura = $this->cobros->documento($cobro)?->fullNumber() ?? 'una factura';

                return "Parte de este abono pagó {$factura} y ese cobro no se puede deshacer: {$razon}";
            }
        }

        return null;
    }

    /**
     * Que va a pasar si se borra, en palabras, para la confirmacion.
     *
     * @return list<string>
     */
    public function consecuencias(CustomerAdvance $abono): array
    {
        $consecuencias = [];

        foreach ($this->cobrosDe($abono) as $cobro) {
            $factura = $this->cobros->documento($cobro);
            $consecuencias[] = 'El saldo de '.($factura?->fullNumber() ?? 'la factura')
                .' sube $'.$this->pesos((float) $cobro->amount).' y su asiento se reversa.';
        }

        $aApertura = $this->aplicadoAApertura($abono);

        if ($aApertura > 0.009) {
            $consecuencias[] = 'El saldo de apertura del cliente vuelve a subir $'.$this->pesos($aApertura).'.';
        }

        if ($abono->available > 0.009) {
            $consecuencias[] = 'El saldo a favor del cliente baja $'.$this->pesos($abono->available).'.';
        }

        if ($abono->cash_register_session_id) {
            $consecuencias[] = 'El turno de caja deja de contar estos $'.$this->pesos((float) $abono->amount)
                .', así que el esperado en caja baja.';
        }

        return $consecuencias;
    }

    /** Borra el abono y deshace todo lo que movio. */
    public function delete(CustomerAdvance $abono, ?string $motivo = null): void
    {
        if ($razon = $this->motivoParaNoTocar($abono)) {
            throw new RuntimeException($razon);
        }

        DB::transaction(function () use ($abono, $motivo) {
            $nota = 'Abono '.$abono->etiquetaDelTipo().' #'.$abono->id.' borrado'
                .($motivo ? ' — '.$motivo : '');

            foreach ($this->cobrosDe($abono) as $cobro) {
                $this->cobros->delete($cobro, $nota);
            }

            $abono->refresh();

            // Lo que sigue aplicado ya no tiene cobro: es lo que fue al saldo
            // de apertura. Se le devuelve al cliente.
            $aApertura = round((float) $abono->applied_amount, 2);

            if ($aApertura > 0.009) {
                $cliente = ThirdParty::withoutGlobalScopes()->lockForUpdate()->find($abono->third_party_id);

                if ($cliente) {
                    $cliente->forceFill([
                        'opening_balance_applied' => max(0, round(
                            (float) $cliente->opening_balance_applied - $aApertura, 2
                        )),
                    ])->save();
                }
            }

            // La fila desaparece; la bitacora (AuditObserver) guarda los
            // valores que tenia, con quien lo borro y cuando.
            $abono->delete();
        });
    }

    /**
     * Reemplaza el abono por uno nuevo con estos datos.
     *
     * @param  array<string, mixed>  $datos  amount, date, payment_method, reference, notes
     */
    public function replace(CustomerAdvance $abono, array $datos): CustomerAdvance
    {
        $monto = round((float) ($datos['amount'] ?? 0), 2);

        if ($monto <= 0) {
            throw new RuntimeException('El valor debe ser mayor que cero.');
        }

        $cliente = ThirdParty::withoutGlobalScopes()->find($abono->third_party_id);

        if (! $cliente) {
            throw new RuntimeException('El cliente del abono ya no existe.');
        }

        return DB::transaction(function () use ($abono, $datos, $monto, $cliente) {
            $viejo = $abono->id;
            $tipo = $abono->kind ?: CustomerAdvance::ABONO;
            $turno = $abono->cash_register_session_id;

            $this->delete($abono, 'Reemplazado por una corrección');

            $nuevo = $this->abonos->register($cliente->fresh(), [
                'amount' => $monto,
                'date' => $datos['date'] ?? $abono->date?->toDateString(),
                'payment_method' => $datos['payment_method'] ?? $abono->payment_method,
                'account_id' => $abono->account_id,
                'reference' => $datos['reference'] ?? null,
                'notes' => trim(($datos['notes'] ?? '')."\nCorrige el abono #{$viejo}."),
                'kind' => $tipo,
                // Sigue siendo plata de ese mismo turno (que esta abierto: si
                // no, motivoParaNoTocar lo habria impedido).
                'cash_register_session_id' => $turno,
            ]);

            // Si el original no tenia turno, el nuevo tampoco: register()
            // tomaria el turno abierto de hoy y lo sumaria a un arqueo al que
            // esa plata nunca entro.
            if (! $turno && $nuevo->cash_register_session_id) {
                $nuevo->forceFill(['cash_register_session_id' => null])->save();
            }

            return $nuevo;
        });
    }

    /** @return \Illuminate\Support\Collection<int, Payment> */
    public function cobrosDe(CustomerAdvance $abono)
    {
        // withoutGlobalScopes() tambien quita SoftDeletes. Sin el whereNull
        // entraban los cobros ya borrados (p. ej. al corregir la venta en el
        // POS, que borra el cobro y reaplica el anticipo a la factura nueva) y
        // el abono quedaba imposible de borrar: «Este pago ya está borrado».
        return Payment::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('customer_advance_id', $abono->id)
            ->orderBy('id')
            ->get();
    }

    /** Lo aplicado que no salio como cobro de una factura: fue al saldo de apertura. */
    public function aplicadoAApertura(CustomerAdvance $abono): float
    {
        return max(0, round(
            (float) $abono->applied_amount - (float) $this->cobrosDe($abono)->sum('amount'), 2
        ));
    }

    private function esDepositoDeHotel(CustomerAdvance $abono): bool
    {
        if (! class_exists(Reservation::class)) {
            return false;
        }

        $tabla = (new Reservation)->getTable();

        return Schema::hasColumn($tabla, 'deposit_advance_id')
            && Reservation::withoutGlobalScopes()->where('deposit_advance_id', $abono->id)->exists();
    }

    private function pesos(float $valor): string
    {
        return number_format($valor, 0, ',', '.');
    }
}
