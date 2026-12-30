<?php

namespace App\Services\Dian;

use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceLine;
use App\Models\SupportDocumentNote;
use App\Models\ThirdParty;
use App\Support\DianDvCalculator;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Arma el documento soporte para el proveedor, según el Anexo Técnico 1.1
 * (Resolución DIAN 000167 de 2021).
 *
 * En qué se diferencia de una factura de venta:
 *
 *  - El tercero es el VENDEDOR. Si reside en Colombia, la DIAN exige que se
 *    identifique con NIT y DV aunque tenga cédula (DSAJ24a, DSAJ25a).
 *  - Solo admite ReteIVA y ReteRenta (tabla 16.2.2). El ReteICA se contabiliza
 *    y se descuenta del pago, pero no viaja.
 *  - Cada línea lleva la fecha de compra: la de hoy si es «por operación»
 *    (DSFC02b) o hasta 6 días atrás si es «acumulado semanal» (DSFC02c).
 *  - Las retenciones no reducen el total: se informan aparte.
 */
class SupportDocumentUblBuilder
{
    private const POR_OPERACION = 1;

    private const ACUMULADO_SEMANAL = 2;

    private const DIAS_ACUMULADO = 6;

    /** El anexo define la nota de texto libre de 15 a 5000 caracteres. */
    private const NOTA_MINIMA = 15;

    private const TIPO_NIT = 6;

    private const RESIDENTE = 23;

    /** Tributos retenidos que admite el documento soporte. */
    private const RETENCIONES = ['vat_withholding' => 5, 'income_withholding' => 6];

    /** @return array<string, mixed> */
    public function build(PurchaseInvoice $documento, CarbonInterface $emision): array
    {
        $documento->loadMissing(['lines.product', 'lines.tax', 'retentions', 'supplier', 'payments', 'dianResolution']);

        if ($faltantes = $this->faltantes($documento, $emision)) {
            throw new RuntimeException(implode(' ', $faltantes));
        }

        $payload = [
            'type_document_id' => 11,
            'type_operation_id' => self::RESIDENTE,
            'resolution_number' => $documento->dianResolution->resolution_number,
            'prefix' => $documento->prefix,
            'number' => (int) $documento->number,
            'date' => $emision->format('Y-m-d'),
            'time' => $emision->format('H:i:s'),
            'sendmail' => false,
            'seller' => $this->vendedor($documento->supplier),
            'payment_form' => $this->formaDePago($documento, $emision),
            'tax_totals' => $this->impuestos($documento),
            'legal_monetary_totals' => $this->totales($documento),
            'invoice_lines' => $documento->lines
                ->map(fn ($linea) => $this->linea($linea, $documento, $emision))->values()->all(),
        ];

        if (mb_strlen((string) $documento->notes) >= self::NOTA_MINIMA) {
            $payload['notes'] = $documento->notes;
        }

        if ($retenciones = $this->retenciones($documento)) {
            $payload['with_holding_tax_total'] = $retenciones;
        }

        return $payload;
    }

    /**
     * La nota de ajuste. No lleva retenciones —el anexo no las admite aquí— ni
     * fecha de compra por línea.
     *
     * @return array<string, mixed>
     */
    public function buildNote(SupportDocumentNote $nota, CarbonInterface $emision): array
    {
        $documento = $nota->supportDocument()->with(['lines.product', 'lines.tax', 'supplier'])->firstOrFail();

        if ($faltantes = $this->faltantesDelVendedor($documento->supplier)) {
            throw new RuntimeException(implode(' ', $faltantes));
        }

        $ajustado = $nota->esAnulacion() ? $documento : $this->soloLoAjustado($documento, $nota->lines ?? []);

        $payload = [
            'type_document_id' => 13,
            'type_operation_id' => self::RESIDENTE,
            'prefix' => $nota->prefix,
            'number' => (int) $nota->number,
            'date' => $emision->format('Y-m-d'),
            'time' => $emision->format('H:i:s'),
            'sendmail' => false,
            'discrepancyresponsecode' => $nota->reason_code,
            'discrepancyresponsedescription' => $nota->reasonLabel(),
            'billing_reference' => [
                'number' => $documento->prefix.$documento->number,
                'uuid' => $documento->cufe,
                // La fecha con que viajó, que no siempre es la de la compra.
                'issue_date' => $documento->dian_sent_at->format('Y-m-d'),
            ],
            'seller' => $this->vendedor($documento->supplier),
            'payment_form' => [
                'payment_form_id' => 1,
                'payment_method_id' => 1,
                'payment_due_date' => $emision->format('Y-m-d'),
                'duration_measure' => 0,
            ],
            'tax_totals' => $this->impuestos($ajustado),
            'legal_monetary_totals' => $this->totales($ajustado),
            'credit_note_lines' => $ajustado->lines->map(fn ($linea) => array_diff_key(
                $this->linea($linea, $documento, $emision),
                array_flip(['type_generation_transmition_id', 'start_date']),
            ))->values()->all(),
        ];

        if (mb_strlen((string) $nota->notes) >= self::NOTA_MINIMA) {
            $payload['notes'] = $nota->notes;
        }

        if ($nota->dianResolution?->resolution_number) {
            $payload['resolution_number'] = $nota->dianResolution->resolution_number;
        }

        return $payload;
    }

    /** Copia sin guardar del documento, solo con las líneas y valores ajustados. */
    private function soloLoAjustado(PurchaseInvoice $documento, array $ajustes): PurchaseInvoice
    {
        $lineas = collect($ajustes)->map(function (array $a) use ($documento) {
            $original = $documento->lines->firstWhere('id', $a['line_id']);

            return $original->replicate()->fill([
                'quantity' => $a['quantity'],
                'unit_cost' => $a['unit_value'],
                'subtotal' => $a['base'],
                'discount_amount' => 0,
                'tax_amount' => $a['tax'],
            ])->setRelation('product', $original->product)->setRelation('tax', $original->tax);
        });

        return $documento->replicate()->setRelation('lines', $documento->lines->make($lineas));
    }

    /**
     * Todo lo que impediría que la DIAN lo acepte, de una vez: corregir un
     * dato, reenviar y enterarse del siguiente es lo que agota a la gente.
     *
     * @return list<string>
     */
    public function faltantes(PurchaseInvoice $documento, CarbonInterface $emision): array
    {
        $faltan = [];

        if (! $documento->dianResolution?->resolution_number) {
            $faltan[] = 'El documento no tiene número de una resolución de documento soporte. '
                .'Usa «Corregir» y vuelve a contabilizarlo para que lo tome.';
        }

        if (($documento->currency ?: 'COP') !== 'COP') {
            $faltan[] = 'Por ahora solo se envían documentos soporte en pesos (COP).';
        }

        $dias = (int) $documento->date->copy()->startOfDay()->diffInDays($emision->copy()->startOfDay(), false);

        if ($dias < 0) {
            $faltan[] = 'La fecha del documento es futura: la DIAN no lo recibe antes de ese día.';
        } elseif ($dias > self::DIAS_ACUMULADO) {
            $faltan[] = "La compra es de hace {$dias} días y la DIAN solo recibe documentos soporte del mismo día "
                .'o de hasta '.self::DIAS_ACUMULADO.' días atrás. Consúltalo con el contador.';
        }

        return [...$faltan, ...$this->faltantesDelVendedor($documento->supplier)];
    }

    /** @return list<string> */
    private function faltantesDelVendedor(?ThirdParty $v): array
    {
        if (! $v) {
            return ['El documento no tiene proveedor.'];
        }

        if (! in_array(strtoupper(trim((string) ($v->country ?: 'CO'))), ['CO', 'COL', 'COLOMBIA'], true)) {
            return ['Por ahora solo se envían documentos soporte de proveedores residentes en Colombia.'];
        }

        $campos = array_filter([
            'número de documento' => $this->digitos($v->document_number) === '',
            'dirección' => blank($v->address),
            'teléfono' => blank($v->phone) && blank($v->mobile),
            'municipio DIAN' => ! $v->dian_municipality_id,
            'código postal (6 dígitos)' => ! preg_match('/^\d{6}$/', trim((string) $v->postal_code)),
        ]);

        return $campos === [] ? [] : [
            "Al proveedor {$v->name} le falta: ".implode(', ', array_keys($campos)).'. Complétalo en Terceros.',
        ];
    }

    /** @return array<string, mixed> */
    private function vendedor(ThirdParty $v): array
    {
        $numero = $this->digitos($v->document_number);

        $vendedor = [
            'identification_number' => $numero,
            'dv' => DianDvCalculator::calculate($numero),
            'type_document_identification_id' => self::TIPO_NIT,
            'type_organization_id' => $v->person_type === 'juridica' ? 1 : 2,
            'type_regime_id' => SaleInvoiceUblBuilder::REGIME_MAP[$v->regime_type] ?? SaleInvoiceUblBuilder::DEFAULT_REGIME_ID,
            'type_liability_id' => SaleInvoiceUblBuilder::DEFAULT_LIABILITY_ID,
            'municipality_id' => (int) $v->dian_municipality_id,
            'postal_zone_code' => trim((string) $v->postal_code),
            'name' => $v->name,
            'phone' => mb_substr(trim((string) ($v->phone ?: $v->mobile)), 0, 20),
            'address' => $v->address,
            'merchant_registration' => '0000000-00',
        ];

        if (filter_var($v->email, FILTER_VALIDATE_EMAIL)) {
            $vendedor['email'] = $v->email;
        }

        return $vendedor;
    }

    /** @return array<string, mixed> */
    private function formaDePago(PurchaseInvoice $d, CarbonInterface $emision): array
    {
        $hoy = $emision->format('Y-m-d');
        $vence = max($d->due_date?->format('Y-m-d') ?? $hoy, $hoy);
        $pago = $d->payments->sortByDesc('amount')->first();
        $credito = ! $d->isFullyPaid() && ($pago !== null || $vence > $hoy);

        return [
            'payment_form_id' => $credito ? 2 : 1,
            'payment_method_id' => match ($pago?->payment_method) {
                'cash' => 10,
                'check' => 20,
                'bank_transfer' => 30,
                'electronic' => 47,
                'credit_card' => 48,
                'debit_card' => 49,
                default => 1, // Instrumento no definido
            },
            'payment_due_date' => $credito ? $vence : $hoy,
            'duration_measure' => $credito
                ? (int) $emision->copy()->startOfDay()->diffInDays(\Carbon\Carbon::parse($vence)->startOfDay())
                : 0,
        ];
    }

    /** @return array<string, mixed> */
    private function linea(PurchaseInvoiceLine $linea, PurchaseInvoice $d, CarbonInterface $emision): array
    {
        $payload = [
            'unit_measure_id' => SaleInvoiceUblBuilder::UNIT_MEASURE_MAP[$linea->product?->unit_of_measure] ?? 70,
            'invoiced_quantity' => $this->num($linea->quantity, 4),
            'line_extension_amount' => $this->num($this->base($linea)),
            'free_of_charge_indicator' => false,
            'description' => $linea->description,
            'code' => $linea->product?->code ?: 'ITEM-'.$linea->line_number,
            'type_item_identification_id' => 4,
            'price_amount' => $this->num($linea->unit_cost),
            'base_quantity' => $this->num($linea->quantity, 4),
            'type_generation_transmition_id' => $d->date->isSameDay($emision)
                ? self::POR_OPERACION
                : self::ACUMULADO_SEMANAL,
            'start_date' => $d->date->format('Y-m-d'),
        ];

        if ((float) $linea->discount_amount > 0) {
            $payload['allowance_charges'] = [[
                'discount_id' => 10,
                'charge_indicator' => false,
                'allowance_charge_reason' => 'Descuento línea',
                'amount' => $this->num($linea->discount_amount),
                'base_amount' => $this->num($linea->subtotal),
            ]];
        }

        if ($this->declaraIva($linea)) {
            $payload['tax_totals'] = [[
                'tax_id' => 1,
                'tax_amount' => $this->num($linea->tax_amount),
                'percent' => (float) $linea->tax_rate,
                'taxable_amount' => $this->num($this->base($linea)),
            ]];
        }

        return $payload;
    }

    /** @return list<array<string, mixed>> */
    private function impuestos(PurchaseInvoice $d): array
    {
        return $d->lines
            ->filter(fn ($l) => $this->declaraIva($l))
            ->groupBy(fn ($l) => (string) (float) $l->tax_rate)
            ->map(fn ($lineas) => [
                'tax_id' => 1,
                'tax_amount' => $this->num($lineas->sum(fn ($l) => (float) $l->tax_amount)),
                'percent' => (float) $lineas->first()->tax_rate,
                'taxable_amount' => $this->num($lineas->sum(fn ($l) => $this->base($l))),
            ])
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function retenciones(PurchaseInvoice $d): array
    {
        return $d->retentions
            ->filter(fn ($r) => isset(self::RETENCIONES[$r->tax_type]) && (float) $r->amount > 0)
            ->groupBy(fn ($r) => $r->tax_type.'_'.(float) $r->rate)
            ->map(fn ($grupo) => [
                'tax_id' => self::RETENCIONES[$grupo->first()->tax_type],
                'tax_amount' => $this->num($grupo->sum(fn ($r) => (float) $r->amount)),
                'percent' => (float) $grupo->first()->rate,
                'taxable_amount' => $this->num($grupo->sum(fn ($r) => (float) $r->base_amount)),
            ])
            ->values()->all();
    }

    /** @return array<string, string> */
    private function totales(PurchaseInvoice $d): array
    {
        $bruto = $d->lines->sum(fn ($l) => $this->base($l));
        $gravable = $d->lines->filter(fn ($l) => $this->declaraIva($l))->sum(fn ($l) => $this->base($l));
        $total = $bruto + $d->lines->sum(fn ($l) => $this->declaraIva($l) ? (float) $l->tax_amount : 0.0);

        return [
            'line_extension_amount' => $this->num($bruto),
            'tax_exclusive_amount' => $this->num($gravable),
            'tax_inclusive_amount' => $this->num($total),
            'allowance_total_amount' => '0.00',
            'charge_total_amount' => '0.00',
            'payable_amount' => $this->num($total),
        ];
    }

    private function declaraIva(PurchaseInvoiceLine $linea): bool
    {
        return $linea->tax?->type === 'vat';
    }

    private function base(PurchaseInvoiceLine $linea): float
    {
        return (float) $linea->subtotal - (float) $linea->discount_amount;
    }

    private function digitos(?string $valor): string
    {
        return preg_replace('/\D/', '', (string) $valor);
    }

    private function num(mixed $valor, int $decimales = 2): string
    {
        return number_format((float) $valor, $decimales, '.', '');
    }
}
