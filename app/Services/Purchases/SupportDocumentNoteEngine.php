<?php

namespace App\Services\Purchases;

use App\Models\Company;
use App\Models\Dian\Resolution;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceLine;
use App\Models\SupportDocumentNote;
use App\Services\Accounting\JournalEntryNumberer;
use App\Services\Dian\SupportDocumentSender;
use App\Services\Inventory\InventoryEngine;
use App\Support\DefaultAccounts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Notas de ajuste: lo único que corrige un documento soporte ya aceptado.
 *
 * El orden importa. Primero se ensaya la contabilidad (y se deshace), después
 * se envía, y solo si la DIAN acepta se aplica de verdad. Al revés quedaría un
 * documento anulado aquí y vigente allá, o una nota aceptada que no se puede
 * aplicar porque la mercancía ya se vendió.
 */
class SupportDocumentNoteEngine
{
    /** Tipo de documento DIAN de la nota de ajuste. */
    public const TIPO_DIAN = 13;

    public function __construct(
        protected SupportDocumentSender $sender,
        protected PurchaseInvoiceEngine $compras,
        protected InventoryEngine $inventory,
        protected JournalEntryNumberer $numberer,
    ) {}

    /**
     * Crea la nota, la envía y, si la DIAN la acepta, la aplica.
     *
     * Una nota rechazada no se pierde: se corrige sobre ella misma y conserva
     * su número.
     *
     * @param  list<array{line_id: int, quantity: float|string|null, unit_value?: float|string|null}>  $lineas
     * @return array{ok: bool, message: string}
     */
    public function emitir(PurchaseInvoice $documento, int $motivo, array $lineas = [], ?string $notas = null): array
    {
        $candado = Cache::lock('nota-ds:'.$documento->id, 180);

        if (! $candado->get()) {
            throw new RuntimeException('Ya se está emitiendo una nota de este documento. Espera un momento.');
        }

        try {
            $documento = $documento->fresh();
            $this->validar($documento, $motivo);

            $detalle = $motivo === SupportDocumentNote::ANULACION ? null : $this->detalle($documento, $motivo, $lineas);
            $nota = $this->guardar($documento, $motivo, $detalle, $notas);
            $this->ensayar($nota);

            return $this->cerrar($nota, $this->sender->sendNote($nota));
        } finally {
            $candado->release();
        }
    }

    /**
     * Sigue con una nota de la que no se supo el resultado: la consulta si hay
     * CUDS y, si no, reenvía exactamente la misma.
     *
     * @return array{ok: bool, message: string}
     */
    public function reintentar(SupportDocumentNote $nota): array
    {
        if ($nota->isAccepted()) {
            return $this->cerrar($nota, ['ok' => true, 'message' => 'La DIAN ya la había aceptado.']);
        }

        if ($nota->cufe) {
            return $this->cerrar($nota, $this->sender->consultar($nota));
        }

        $this->ensayar($nota);

        return $this->cerrar($nota, $this->sender->sendNote($nota));
    }

    /** La nota que quedó sin terminar, si hay: enviada sin respuesta o aceptada sin aplicar. */
    public function enCurso(PurchaseInvoice $documento): ?SupportDocumentNote
    {
        return $this->notas($documento)
            ->where(fn ($q) => $q->where('dian_status', PurchaseInvoice::DIAN_SENT)
                ->orWhere(fn ($q) => $q->where('dian_status', PurchaseInvoice::DIAN_ACCEPTED)->whereNull('applied_at')))
            ->latest('id')->first();
    }

    /** Lo que queda por ajustar de cada línea, en plata sin IVA. @return array<int, float> */
    public function disponible(PurchaseInvoice $documento): array
    {
        $usado = $this->lineasAplicadas($documento)->groupBy('line_id')->map(fn ($l) => $l->sum('base'));

        return $documento->lines->mapWithKeys(fn ($l) => [
            $l->id => round($this->base($l) - (float) ($usado[$l->id] ?? 0), 2),
        ])->all();
    }

    private function validar(PurchaseInvoice $documento, int $motivo): void
    {
        if (! isset(SupportDocumentNote::REASONS[$motivo])) {
            throw new RuntimeException('Escoge el motivo de la nota.');
        }

        if (! $documento->isSupportDocument() || $documento->dian_status !== PurchaseInvoice::DIAN_ACCEPTED || ! $documento->cufe) {
            throw new RuntimeException('La nota de ajuste es para documentos soporte ya aceptados por la DIAN.');
        }

        if (! $documento->isPosted()) {
            throw new RuntimeException('Este documento ya está anulado.');
        }

        if ($pendiente = $this->enCurso($documento)) {
            throw new RuntimeException("La nota {$pendiente->fullNumber()} quedó sin terminar. Resuélvela antes de hacer otra.");
        }

        if ($motivo === SupportDocumentNote::ANULACION && $this->lineasAplicadas($documento)->isNotEmpty()) {
            throw new RuntimeException('Este documento ya tiene una nota parcial aplicada, así que no se puede anular completo: '
                .'se reversaría dos veces lo ya ajustado.');
        }
    }

    /** @return list<array<string, mixed>> */
    private function detalle(PurchaseInvoice $documento, int $motivo, array $lineas): array
    {
        $documento->load(['lines.product', 'lines.tax', 'retentions']);
        $porId = $documento->lines->keyBy('id');
        $disponible = $this->disponible($documento);
        $devuelto = $this->lineasAplicadas($documento, SupportDocumentNote::DEVOLUCION)
            ->groupBy('line_id')->map(fn ($l) => $l->sum('quantity'));
        $detalle = [];

        foreach ($lineas as $pedida) {
            $cantidad = round((float) ($pedida['quantity'] ?? 0), 4);

            if ($cantidad <= 0) {
                continue;
            }

            /** @var PurchaseInvoiceLine|null $linea */
            $linea = $porId->get((int) $pedida['line_id'])
                ?? throw new RuntimeException('Una de las líneas no es de este documento.');

            if (isset($detalle[$linea->id])) {
                throw new RuntimeException("La línea «{$linea->description}» está repetida.");
            }

            $deInventario = (bool) $linea->product?->track_inventory;

            if ($motivo === SupportDocumentNote::DEVOLUCION) {
                $queda = round((float) $linea->quantity - (float) ($devuelto[$linea->id] ?? 0), 4);

                if ($cantidad > $queda + 0.0001) {
                    throw new RuntimeException("De «{$linea->description}» solo quedan {$queda} por devolver.");
                }

                if ($deInventario && $linea->product->tracks_serials) {
                    throw new RuntimeException("«{$linea->description}» se maneja por seriales: no admite devolución parcial. Anula el documento completo.");
                }

                $valor = round($this->base($linea) / (float) $linea->quantity, 2);
            } else {
                // Bajarle el costo a mercancía ya recibida descuadra el kardex
                // contra la cuenta de inventario: el motor no revalúa.
                if ($deInventario) {
                    throw new RuntimeException("«{$linea->description}» es de inventario: una rebaja dejaría el kardex con otro costo. "
                        .'Usa devolución, o anula y vuelve a hacer el documento.');
                }

                $valor = round((float) ($pedida['unit_value'] ?? 0), 2);

                if ($valor <= 0) {
                    throw new RuntimeException("Escribe el valor a rebajar de «{$linea->description}».");
                }
            }

            $base = round($cantidad * $valor, 2);

            if ($base > $disponible[$linea->id] + 0.01) {
                throw new RuntimeException(sprintf('El ajuste de «%s» es de $ %s y solo quedan $ %s por ajustar.',
                    $linea->description, number_format($base, 2, ',', '.'), number_format($disponible[$linea->id], 2, ',', '.')));
            }

            $detalle[$linea->id] = [
                'line_id' => $linea->id,
                'description' => $linea->description,
                'quantity' => $cantidad,
                'unit_value' => $valor,
                'base' => $base,
                'tax' => $this->base($linea) > 0
                    ? round((float) $linea->tax_amount * $base / $this->base($linea), 2)
                    : 0.0,
            ];
        }

        if ($detalle === []) {
            throw new RuntimeException('Indica cuánto se ajusta en al menos una línea.');
        }

        if (array_sum($disponible) - array_sum(array_column($detalle, 'base')) < 0.01) {
            throw new RuntimeException('Con esta nota el documento queda en cero. Para eso usa el motivo «Anulación».');
        }

        return array_values($detalle);
    }

    private function guardar(PurchaseInvoice $documento, int $motivo, ?array $detalle, ?string $notas): SupportDocumentNote
    {
        return DB::transaction(function () use ($documento, $motivo, $detalle, $notas) {
            $nota = $this->notas($documento)
                ->where(fn ($q) => $q->whereNull('dian_status')->orWhere('dian_status', PurchaseInvoice::DIAN_REJECTED))
                ->latest('id')->first() ?? $this->nueva($documento);

            $subtotal = $detalle === null
                ? $documento->lines->sum(fn ($l) => $this->base($l))
                : array_sum(array_column($detalle, 'base'));
            $iva = $detalle === null ? (float) $documento->tax_total : array_sum(array_column($detalle, 'tax'));

            $nota->fill([
                'reason_code' => $motivo,
                'notes' => filled($notas) ? trim($notas) : null,
                'lines' => $detalle,
                'subtotal' => round($subtotal, 2),
                'tax_total' => round($iva, 2),
                'total' => round($subtotal + $iva, 2),
                'retention_total' => $detalle === null
                    ? $documento->retention_total
                    : $this->retenciones($documento, $subtotal, $iva)->sum('amount'),
            ])->save();

            return $nota;
        });
    }

    private function nueva(PurchaseInvoice $documento): SupportDocumentNote
    {
        $resolucion = Resolution::withoutGlobalScopes()
            ->where('company_id', $documento->company_id)
            ->where('document_type_id', self::TIPO_DIAN)
            ->where('active', true)->latest('id')->first()
            ?? throw new RuntimeException('La empresa no tiene activada la numeración de notas de ajuste. Pídela a soporte.');

        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ["nota-ds-{$documento->company_id}-{$resolucion->prefix}"]);

        $ultimo = (int) SupportDocumentNote::withoutGlobalScopes()
            ->where('company_id', $documento->company_id)->where('prefix', $resolucion->prefix)->max('number');
        $numero = max($ultimo + 1, (int) $resolucion->range_from);

        if ($numero > (int) $resolucion->range_to) {
            throw new RuntimeException('El rango de notas de ajuste se agotó.');
        }

        return new SupportDocumentNote([
            'company_id' => $documento->company_id,
            'purchase_invoice_id' => $documento->id,
            'dian_resolution_id' => $resolucion->id,
            'prefix' => $resolucion->prefix,
            'number' => $numero,
            'created_by_user_id' => Auth::id(),
        ]);
    }

    /** Aplica la nota y la deshace: si algo lo impide, se sabe antes de enviarla. */
    private function ensayar(SupportDocumentNote $nota): void
    {
        DB::beginTransaction();

        try {
            $this->aplicar($nota->fresh());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  array{ok: bool, message: string}  $r
     * @return array{ok: bool, message: string}
     */
    private function cerrar(SupportDocumentNote $nota, array $r): array
    {
        if (! $r['ok']) {
            return $r;
        }

        try {
            $this->aplicar($nota->fresh());
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'message' => "La DIAN aceptó la nota {$nota->fullNumber()}, pero no se pudo aplicar en la "
                .'contabilidad: '.$e->getMessage().' No hagas otra: corrige eso y usa «Terminar nota».'];
        }

        return ['ok' => true, 'message' => "La DIAN aceptó la nota de ajuste {$nota->fullNumber()} y quedó contabilizada."];
    }

    private function aplicar(SupportDocumentNote $nota): void
    {
        DB::transaction(function () use ($nota) {
            $nota = SupportDocumentNote::withoutGlobalScopes()->lockForUpdate()->findOrFail($nota->id);

            if ($nota->applied_at) {
                return;
            }

            $documento = PurchaseInvoice::withoutGlobalScopes()->lockForUpdate()->findOrFail($nota->purchase_invoice_id);

            if ($nota->esAnulacion()) {
                $this->compras->cancel($documento);
                $nota->update(['applied_at' => now()]);

                return;
            }

            $documento->load(['lines.product', 'retentions.tax', 'supplier', 'location']);

            if ($nota->reason_code === SupportDocumentNote::DEVOLUCION) {
                $this->sacarInventario($nota, $documento);
            }

            $asiento = $this->asiento($nota, $documento);

            // El saldo de una compra es neto − pagado en todas las pantallas:
            // bajar el neto es lo que hace que cartera y tablero se enteren.
            $documento->update([
                'net_payable' => round((float) $documento->net_payable - $this->neto($nota), 2),
            ]);
            $this->compras->recomputePaymentStatus($documento);
            $nota->update(['applied_at' => now(), 'journal_entry_id' => $asiento->id]);
        });
    }

    private function sacarInventario(SupportDocumentNote $nota, PurchaseInvoice $documento): void
    {
        foreach ($nota->lines as $ajuste) {
            $linea = $documento->lines->firstWhere('id', $ajuste['line_id']);

            if (! $linea?->product?->track_inventory) {
                continue;
            }

            $this->inventory->addMovement($linea->product, $documento->location, [
                'type' => 'return_to_supplier',
                'quantity' => (float) $ajuste['quantity'],
                'unit_cost' => (float) $ajuste['unit_value'],
                'date' => now(),
                'reference_type' => SupportDocumentNote::class,
                'reference_id' => $nota->id,
                'reference_number' => $nota->fullNumber(),
                'third_party_id' => $documento->third_party_id,
                'description' => "Nota de ajuste {$nota->fullNumber()} a {$documento->fullNumber()}",
            ]);
        }
    }

    /** El espejo del asiento de la compra, por la parte ajustada. */
    private function asiento(SupportDocumentNote $nota, PurchaseInvoice $documento): JournalEntry
    {
        $empresa = (int) $documento->company_id;
        $porPagar = $documento->supplier?->default_payable_account_id ?? DefaultAccounts::porCodigo('220505', $empresa)
            ?? throw new RuntimeException('Falta la cuenta por pagar (220505 o la del proveedor).');

        $renglones = [[$porPagar, "Menor valor por pagar a {$documento->supplier->name}", $this->neto($nota), 0]];

        foreach ($this->retenciones($documento, (float) $nota->subtotal, (float) $nota->tax_total) as $r) {
            $renglones[] = [
                $r['account_id'] ?? throw new RuntimeException("La retención «{$r['name']}» no tiene cuenta de compra configurada."),
                "Reversa retención {$r['name']}", $r['amount'], 0,
            ];
        }

        foreach ($nota->lines as $ajuste) {
            $linea = $documento->lines->firstWhere('id', $ajuste['line_id']);
            $cuenta = $linea->account_id ?? $linea->product?->effectiveInventoryAccountId()
                ?? DefaultAccounts::porCodigo('6135', $empresa)
                ?? throw new RuntimeException("La línea «{$linea->description}» no tiene cuenta contable.");
            $renglones[] = [$cuenta, "Ajuste: {$linea->description}", 0, (float) $ajuste['base']];
        }

        if ((float) $nota->tax_total > 0) {
            $renglones[] = [
                DefaultAccounts::porCodigo('240810', $empresa)
                    ?? throw new RuntimeException('Falta cuenta IVA descontable (240810) en el PUC.'),
                'Reversa IVA descontable', 0, (float) $nota->tax_total,
            ];
        }

        $asiento = JournalEntry::create([
            'company_id' => $empresa,
            'prefix' => 'AS',
            'number' => $this->numberer->next(Company::findOrFail($empresa), 'AS'),
            'date' => now()->toDateString(),
            'type' => 'adjustment',
            'reference' => $nota->fullNumber(),
            'third_party_id' => $documento->third_party_id,
            'description' => "Nota de ajuste {$nota->fullNumber()} al documento soporte {$documento->fullNumber()}",
            'status' => 'posted',
            'posted_at' => now(),
            'posted_by_user_id' => Auth::id(),
            'created_by_user_id' => Auth::id(),
            'total_debit' => $nota->total,
            'total_credit' => $nota->total,
        ]);

        foreach ($renglones as $i => [$cuenta, $descripcion, $debito, $credito]) {
            JournalEntryLine::create([
                'journal_entry_id' => $asiento->id,
                'line_number' => $i + 1,
                'account_id' => $cuenta,
                'third_party_id' => $documento->third_party_id,
                'description' => $descripcion,
                'debit' => $debito,
                'credit' => $credito,
            ]);
        }

        return $asiento;
    }

    /**
     * Las retenciones que se devuelven, en proporción a lo ajustado: el ReteIVA
     * sobre el IVA y las demás sobre la base.
     *
     * @return Collection<int, array{account_id: ?int, name: string, amount: float}>
     */
    private function retenciones(PurchaseInvoice $documento, float $base, float $iva): Collection
    {
        $baseTotal = (float) $documento->lines->sum(fn ($l) => $this->base($l));
        $ivaTotal = (float) $documento->tax_total;

        return $documento->retentions->map(function ($r) use ($base, $iva, $baseTotal, $ivaTotal) {
            $parte = $r->tax_type === 'vat_withholding'
                ? ($ivaTotal > 0 ? $iva / $ivaTotal : 0)
                : ($baseTotal > 0 ? $base / $baseTotal : 0);

            return [
                'account_id' => $r->tax?->purchase_account_id,
                'name' => $r->tax_name,
                'amount' => round((float) $r->amount * $parte, 2),
            ];
        })->filter(fn ($r) => $r['amount'] > 0)->values();
    }

    private function neto(SupportDocumentNote $nota): float
    {
        return round((float) $nota->total - (float) $nota->retention_total, 2);
    }

    private function base(PurchaseInvoiceLine $linea): float
    {
        return round((float) $linea->subtotal - (float) $linea->discount_amount, 2);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function lineasAplicadas(PurchaseInvoice $documento, ?int $motivo = null): Collection
    {
        return $this->notas($documento)
            ->where('dian_status', PurchaseInvoice::DIAN_ACCEPTED)
            ->when($motivo, fn ($q) => $q->where('reason_code', $motivo))
            ->get()->flatMap(fn (SupportDocumentNote $n) => $n->lines ?? []);
    }

    private function notas(PurchaseInvoice $documento)
    {
        return SupportDocumentNote::withoutGlobalScopes()
            ->where('company_id', $documento->company_id)
            ->where('purchase_invoice_id', $documento->id);
    }
}
