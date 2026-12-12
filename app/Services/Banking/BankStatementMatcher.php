<?php

namespace App\Services\Banking;

use App\Models\Banking\BankStatement;
use App\Models\Banking\BankStatementLine;
use App\Models\JournalEntryLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Cruza el extracto del banco contra los libros.
 *
 * ---------------------------------------------------------------------
 * LA REGLA QUE DEFINE TODO: AUTOMÁTICO SOLO SI NO HAY DUDA
 * ---------------------------------------------------------------------
 *
 * Una conciliación automática que se equivoca es peor que no tenerla. Si el
 * sistema cruza un pago con el movimiento equivocado, los dos quedan
 * marcados como conciliados, las cifras cuadran, y el error no se ve: ya no
 * hay nada pendiente que delate que algo está mal.
 *
 * Por eso aquí el cruce automático exige que **haya exactamente un
 * candidato**. Mismo valor exacto, dentro de la ventana de días, y uno solo.
 * En cuanto hay dos movimientos del mismo valor en esas fechas —algo tan
 * común como dos transferencias iguales en la misma semana— el sistema NO
 * elige: los propone y que decida la persona, que es la única que sabe
 * cuál es cuál.
 *
 * El valor tiene que ser EXACTO. En conciliación bancaria no existe el
 * «casi»: una diferencia de un peso es una diferencia, y taparla con una
 * tolerancia esconde justamente el error que la conciliación busca.
 *
 * ---------------------------------------------------------------------
 * LOS SIGNOS
 * ---------------------------------------------------------------------
 *
 * La cuenta del banco es un activo: en los libros, DEBE aumenta y HABER
 * disminuye. En el extracto normalizado, positivo entra y negativo sale.
 * Así que el movimiento contable equivalente de una línea del extracto es
 * `debit - credit`, y se comparan dos números con el mismo criterio. Sin
 * esta normalización, un retiro de $100.000 cruzaría con una consignación
 * de $100.000.
 */
class BankStatementMatcher
{
    /** Días de diferencia tolerados entre la fecha del banco y la del libro. */
    public const VENTANA_DIAS = 5;

    /**
     * Cruza todo lo que se pueda sin ambigüedad.
     *
     * @return array{conciliadas: int, ambiguas: int, sin_candidato: int}
     */
    public function conciliar(BankStatement $extracto, int $ventanaDias = self::VENTANA_DIAS): array
    {
        $resumen = ['conciliadas' => 0, 'ambiguas' => 0, 'sin_candidato' => 0];

        $pendientes = $extracto->lines()
            ->where('status', BankStatementLine::STATUS_PENDIENTE)
            ->orderBy('date')->orderBy('id')
            ->get();

        foreach ($pendientes as $linea) {
            $candidatos = $this->candidatos($linea, $ventanaDias);

            if ($candidatos->isEmpty()) {
                $resumen['sin_candidato']++;

                continue;
            }

            if ($candidatos->count() > 1) {
                // Dos movimientos del mismo valor en la misma semana es
                // corriente. Elegir uno al azar marcaría los dos lados como
                // conciliados y el error quedaría invisible.
                $resumen['ambiguas']++;

                continue;
            }

            $this->enlazar($linea, $candidatos->first(), BankStatementLine::MATCH_AUTO);
            $resumen['conciliadas']++;
        }

        return $resumen;
    }

    /**
     * Las líneas contables que podrían ser esta línea del extracto.
     *
     * @return Collection<int, JournalEntryLine>
     */
    public function candidatos(BankStatementLine $linea, int $ventanaDias = self::VENTANA_DIAS): Collection
    {
        $extracto = $linea->statement;

        if (! $extracto) {
            return collect();
        }

        $monto = round((float) $linea->amount, 2);
        $desde = $linea->date->copy()->subDays($ventanaDias)->toDateString();
        $hasta = $linea->date->copy()->addDays($ventanaDias)->toDateString();

        return JournalEntryLine::query()
            ->where('account_id', $extracto->account_id)
            ->where('bank_reconciled', false)
            // `debit - credit` es el movimiento con el mismo signo que el
            // extracto normalizado. Comparado con round() a dos decimales
            // porque son columnas decimales y la igualdad exacta de floats
            // en SQL depende del tipo.
            ->whereRaw('ROUND(debit - credit, 2) = ?', [$monto])
            ->whereHas('entry', fn ($q) => $q
                ->where('company_id', $extracto->company_id)
                ->whereDate('date', '>=', $desde)
                ->whereDate('date', '<=', $hasta)
                // Un asiento anulado no es un movimiento del banco.
                ->where('status', '!=', 'cancelled'))
            ->with('entry:id,date,description,number')
            ->get();
    }

    /**
     * Enlaza una línea del extracto con una del libro.
     *
     * Escribe en `journal_entry_lines.bank_reconciled`, que es la bandera
     * que ya usaba la conciliación manual. No se inventa un estado paralelo:
     * dos verdades sobre si una línea está conciliada acabarían discrepando
     * y ninguna de las dos pantallas sería de fiar.
     */
    public function enlazar(
        BankStatementLine $linea,
        JournalEntryLine $contable,
        string $tipo = BankStatementLine::MATCH_MANUAL,
    ): void {
        if ($linea->estaConciliada()) {
            throw new RuntimeException('Esa línea del extracto ya está conciliada.');
        }

        if ($contable->bank_reconciled) {
            throw new RuntimeException(
                'Ese movimiento del libro ya está conciliado con otra línea del extracto.'
            );
        }

        DB::transaction(function () use ($linea, $contable, $tipo) {
            $linea->update([
                'status' => BankStatementLine::STATUS_CONCILIADA,
                'journal_entry_line_id' => $contable->id,
                'match_type' => $tipo,
                'matched_at' => now(),
                'matched_by_user_id' => Auth::id(),
            ]);

            $contable->forceFill([
                'bank_reconciled' => true,
                'bank_reconciled_at' => now(),
                'bank_reconciled_by_user_id' => Auth::id(),
                'bank_reference' => mb_substr((string) ($linea->reference ?: $linea->description), 0, 100),
            ])->save();
        });
    }

    /**
     * Deshace un cruce.
     *
     * Hace falta de verdad: el cruce automático puede acertar el valor y la
     * fecha y aun así ser el movimiento equivocado, y eso solo lo ve una
     * persona mirando el concepto.
     */
    public function desenlazar(BankStatementLine $linea): void
    {
        $contable = $linea->journalLine;

        DB::transaction(function () use ($linea, $contable) {
            $contable?->forceFill([
                'bank_reconciled' => false,
                'bank_reconciled_at' => null,
                'bank_reconciled_by_user_id' => null,
            ])->save();

            $linea->update([
                'status' => BankStatementLine::STATUS_PENDIENTE,
                'journal_entry_line_id' => null,
                'match_type' => null,
                'matched_at' => null,
                'matched_by_user_id' => null,
            ]);
        });
    }

    /**
     * El cuadre: qué dice el banco, qué dicen los libros y qué falta.
     *
     * Las dos cifras que de verdad importan son las de abajo: lo que el
     * banco tiene y los libros no (una comisión que nadie registró) y lo
     * que los libros tienen y el banco no (un cheque que no han cobrado).
     * Son las partidas conciliatorias, y son la salida de la conciliación.
     *
     * @return array{
     *     saldo_extracto: float, saldo_libros: float, diferencia: float,
     *     banco_sin_libros: array{cantidad: int, valor: float},
     *     libros_sin_banco: array{cantidad: int, valor: float}
     * }
     */
    public function cuadre(BankStatement $extracto): array
    {
        $pendientesDelBanco = $extracto->lines()
            ->where('status', BankStatementLine::STATUS_PENDIENTE)
            ->selectRaw('COUNT(*) as cantidad, COALESCE(SUM(amount), 0) as valor')
            ->first();

        $librosSinBanco = JournalEntryLine::query()
            ->where('account_id', $extracto->account_id)
            ->where('bank_reconciled', false)
            ->whereHas('entry', fn ($q) => $q
                ->where('company_id', $extracto->company_id)
                ->where('status', '!=', 'cancelled')
                ->when($extracto->period_to, fn ($qq) => $qq->whereDate('date', '<=', $extracto->period_to)))
            ->selectRaw('COUNT(*) as cantidad, COALESCE(SUM(debit - credit), 0) as valor')
            ->first();

        $saldoLibros = (float) JournalEntryLine::query()
            ->where('account_id', $extracto->account_id)
            ->whereHas('entry', fn ($q) => $q
                ->where('company_id', $extracto->company_id)
                ->where('status', '!=', 'cancelled')
                ->when($extracto->period_to, fn ($qq) => $qq->whereDate('date', '<=', $extracto->period_to)))
            ->sum(DB::raw('debit - credit'));

        $saldoExtracto = (float) ($extracto->closing_balance ?? 0);

        return [
            'saldo_extracto' => round($saldoExtracto, 2),
            'saldo_libros' => round($saldoLibros, 2),
            'diferencia' => round($saldoExtracto - $saldoLibros, 2),
            'banco_sin_libros' => [
                'cantidad' => (int) ($pendientesDelBanco->cantidad ?? 0),
                'valor' => round((float) ($pendientesDelBanco->valor ?? 0), 2),
            ],
            'libros_sin_banco' => [
                'cantidad' => (int) ($librosSinBanco->cantidad ?? 0),
                'valor' => round((float) ($librosSinBanco->valor ?? 0), 2),
            ],
        ];
    }
}
