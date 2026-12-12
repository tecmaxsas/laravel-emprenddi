<?php

namespace App\Services\Banking;

use App\Models\Account;
use App\Models\Banking\BankConceptRule;
use App\Models\Banking\BankStatementLine;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\Accounting\FiscalPeriodGuard;
use App\Services\Accounting\JournalEntryNumberer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Crea el asiento de un movimiento que está en el banco y no en los libros.
 *
 * Son la comisión de manejo, el 4x1000, los intereses, la cuota de
 * administración: aparecen en el extracto todos los meses y nadie los
 * registra hasta que toca conciliar. Poder contabilizarlos desde la misma
 * pantalla es lo que convierte la conciliación en algo que se termina.
 *
 * ---------------------------------------------------------------------
 * ESTO GENERA CONTABILIDAD, ASÍ QUE TIENE FRENOS
 * ---------------------------------------------------------------------
 *
 *  - **Respeta los períodos cerrados.** Un extracto de enero no puede meter
 *    un asiento en un mes que el contador ya cerró y firmó. Lo comprueba
 *    `FiscalPeriodGuard`, el mismo que usa el resto de la contabilidad.
 *  - **La fecha es la del BANCO**, no la de hoy. Un movimiento del 31 de
 *    enero contabilizado con fecha de hoy descuadra los dos meses.
 *  - **Queda enlazado** a la línea del extracto que lo originó, para poder
 *    deshacerlo sin adivinar cuál era.
 *  - **Se concilia solo**, porque acaba de nacer de esa misma línea: dejarlo
 *    pendiente obligaría a cruzarlo a mano con lo que uno mismo creó.
 *
 * El signo sale del movimiento del banco, no de una elección: si salió plata
 * (negativo), el banco va al HABER y la contrapartida al DEBE; si entró, al
 * revés. Dejarlo a criterio de quien contabiliza es cómo se registran
 * comisiones como ingresos.
 */
class BankStatementPosting
{
    public function contabilizar(
        BankStatementLine $linea,
        int $cuentaContrapartidaId,
        ?string $descripcion = null,
        ?int $terceroId = null,
        bool $recordarRegla = true,
    ): JournalEntry {
        if ($linea->estaConciliada()) {
            throw new RuntimeException('Esa línea del extracto ya está conciliada.');
        }

        if ($linea->journal_entry_id) {
            throw new RuntimeException('Esa línea ya generó un asiento contable.');
        }

        $extracto = $linea->statement;

        if (! $extracto) {
            throw new RuntimeException('La línea no pertenece a ningún extracto.');
        }

        $contrapartida = Account::query()
            ->where('company_id', $extracto->company_id)
            ->where('accepts_movements', true)
            ->find($cuentaContrapartidaId);

        if (! $contrapartida) {
            throw new RuntimeException(
                'Esa cuenta no existe o no recibe movimientos. Elige una cuenta de último nivel.'
            );
        }

        if ((int) $contrapartida->id === (int) $extracto->account_id) {
            throw new RuntimeException(
                'La contrapartida no puede ser la misma cuenta del banco: el asiento no diría nada.'
            );
        }

        // La fecha del movimiento es la del banco, así que es ESA la que
        // tiene que estar en un período abierto.
        FiscalPeriodGuard::ensureOpen($extracto->company_id, $linea->date);

        $monto = round(abs((float) $linea->amount), 2);

        if ($monto < 0.005) {
            throw new RuntimeException('El movimiento no tiene valor.');
        }

        $entraPlata = $linea->esEntrada();
        $concepto = trim($descripcion ?: ($linea->description ?: 'Movimiento bancario'));

        $asiento = DB::transaction(function () use (
            $linea, $extracto, $contrapartida, $monto, $entraPlata, $concepto, $terceroId
        ) {
            $empresa = $extracto->company;

            $asiento = JournalEntry::create([
                'company_id' => $extracto->company_id,
                'prefix' => 'CB',
                'number' => app(JournalEntryNumberer::class)->next($empresa, 'CB'),
                'date' => $linea->date->toDateString(),
                'type' => 'manual',
                'reference' => $linea->reference,
                'third_party_id' => $terceroId,
                'description' => 'Conciliación bancaria — '.$concepto,
                'status' => 'posted',
                'total_debit' => $monto,
                'total_credit' => $monto,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'created_by_user_id' => Auth::id(),
            ]);

            // El lado del banco. Si entró plata, el banco aumenta (debe).
            $lineaBanco = JournalEntryLine::create([
                'journal_entry_id' => $asiento->id,
                'line_number' => 1,
                'account_id' => $extracto->account_id,
                'third_party_id' => $terceroId,
                'description' => $concepto,
                'debit' => $entraPlata ? $monto : 0,
                'credit' => $entraPlata ? 0 : $monto,
            ]);

            JournalEntryLine::create([
                'journal_entry_id' => $asiento->id,
                'line_number' => 2,
                'account_id' => $contrapartida->id,
                'third_party_id' => $terceroId,
                'description' => $concepto,
                'debit' => $entraPlata ? 0 : $monto,
                'credit' => $entraPlata ? $monto : 0,
            ]);

            // Nace conciliado: el asiento ES esta línea del extracto.
            $linea->update(['journal_entry_id' => $asiento->id]);
            app(BankStatementMatcher::class)->enlazar($linea->fresh(), $lineaBanco, BankStatementLine::MATCH_MANUAL);

            return $asiento;
        });

        if ($recordarRegla && $linea->description) {
            $this->recordar($extracto->account_id, $extracto->company_id, $linea->description, $contrapartida->id, $terceroId);
        }

        return $asiento->fresh();
    }

    /**
     * La cuenta que el sistema propone para esta línea, si ya la aprendió.
     *
     * Busca una regla cuyo patrón esté contenido en la descripción del
     * movimiento. Gana la más larga: entre «COMISION» y «COMISION MANEJO
     * CUENTA», la segunda es más específica y seguramente más correcta.
     */
    public function cuentaSugerida(BankStatementLine $linea): ?BankConceptRule
    {
        if (! $linea->description || ! $linea->statement) {
            return null;
        }

        $texto = BankConceptRule::normalizar($linea->description);

        return BankConceptRule::query()
            ->where('company_id', $linea->company_id)
            ->where('account_id', $linea->statement->account_id)
            ->get()
            ->filter(fn (BankConceptRule $r) => $r->pattern !== '' && str_contains($texto, $r->pattern))
            ->sortByDesc(fn (BankConceptRule $r) => mb_strlen($r->pattern))
            ->first();
    }

    /**
     * Contabiliza de una vez todas las líneas pendientes que el sistema ya
     * sabe clasificar.
     *
     * Es lo que hace que el segundo mes cueste un clic: las comisiones y el
     * 4x1000 se repiten idénticos.
     *
     * @return array{contabilizadas: int, sin_regla: int, errores: list<string>}
     */
    public function contabilizarLoConocido(\App\Models\Banking\BankStatement $extracto): array
    {
        $resumen = ['contabilizadas' => 0, 'sin_regla' => 0, 'errores' => []];

        $pendientes = $extracto->lines()
            ->where('status', BankStatementLine::STATUS_PENDIENTE)
            ->whereNull('journal_entry_id')
            ->orderBy('date')->get();

        foreach ($pendientes as $linea) {
            $regla = $this->cuentaSugerida($linea);

            if (! $regla) {
                $resumen['sin_regla']++;

                continue;
            }

            try {
                $this->contabilizar(
                    $linea,
                    $regla->counterpart_account_id,
                    null,
                    $regla->third_party_id,
                    recordarRegla: false,
                );

                $regla->increment('veces_usada');
                $resumen['contabilizadas']++;
            } catch (\Throwable $e) {
                $resumen['errores'][] = ($linea->description ?: 'Movimiento').': '.$e->getMessage();
            }
        }

        return $resumen;
    }

    /**
     * Deshace un asiento creado desde la conciliación.
     *
     * Solo los que nacieron aquí: un asiento hecho a mano no se borra desde
     * esta pantalla, y uno de un período ya cerrado tampoco.
     */
    public function deshacer(BankStatementLine $linea): void
    {
        if (! $linea->journal_entry_id) {
            throw new RuntimeException('Esa línea no generó ningún asiento.');
        }

        FiscalPeriodGuard::ensureOpen($linea->company_id, $linea->date);

        $asientoId = $linea->journal_entry_id;

        DB::transaction(function () use ($linea, $asientoId) {
            app(BankStatementMatcher::class)->desenlazar($linea);

            $linea->update(['journal_entry_id' => null]);

            JournalEntryLine::where('journal_entry_id', $asientoId)->delete();
            JournalEntry::whereKey($asientoId)->delete();
        });
    }

    /* ------------------------------------------------------------------ */

    protected function recordar(
        int $cuentaBancoId,
        int $companyId,
        string $descripcion,
        int $contrapartidaId,
        ?int $terceroId,
    ): void {
        $patron = BankConceptRule::normalizar($descripcion);

        if ($patron === '') {
            return;
        }

        BankConceptRule::updateOrCreate(
            [
                'company_id' => $companyId,
                'account_id' => $cuentaBancoId,
                'pattern' => $patron,
            ],
            [
                'counterpart_account_id' => $contrapartidaId,
                'third_party_id' => $terceroId,
                'created_by_user_id' => Auth::id(),
            ],
        );
    }
}
