<?php

namespace Tests\Unit;

use App\Models\CreditDebitNote;
use App\Models\CreditDebitNoteLine;
use App\Models\Tax;
use App\Services\Dian\CreditDebitNoteUblBuilder;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Una nota sobre una factura con descuento y sin IVA la rechazaba la DIAN con
 * CAU04, CAU08 y CAU14: el descuento viajaba en la línea y otra vez en los
 * totales, y la base gravable incluía líneas sin impuesto. No toca la base.
 */
class CreditNoteDiscountTotalsTest extends TestCase
{
    public function test_descuento_de_linea_sin_impuesto(): void
    {
        $totales = $this->totales([$this->linea(5000000, 400000, 0)]);

        $this->assertSame('4600000.00', $totales['line_extension_amount']);
        $this->assertSame('0.00', $totales['tax_exclusive_amount']);
        $this->assertSame('4600000.00', $totales['tax_inclusive_amount']);
        $this->assertSame('0.00', $totales['allowance_total_amount']);
        $this->assertSame('4600000.00', $totales['payable_amount']);
    }

    public function test_solo_las_lineas_con_impuesto_son_base_gravable(): void
    {
        $totales = $this->totales([
            $this->linea(100000, 10000, 17100, new Tax(['type' => 'vat'])),
            $this->linea(50000, 0, 0),
        ]);

        $this->assertSame('140000.00', $totales['line_extension_amount']);
        $this->assertSame('90000.00', $totales['tax_exclusive_amount']);
        $this->assertSame('157100.00', $totales['tax_inclusive_amount']);
        $this->assertSame('157100.00', $totales['payable_amount']);
    }

    private function linea(float $subtotal, float $descuento, float $iva, ?Tax $tax = null): CreditDebitNoteLine
    {
        $linea = (new CreditDebitNoteLine)->forceFill([
            'subtotal' => $subtotal,
            'discount_amount' => $descuento,
            'tax_amount' => $iva,
        ]);

        return $linea->setRelation('tax', $tax);
    }

    /** @param list<CreditDebitNoteLine> $lineas */
    private function totales(array $lineas): array
    {
        $nota = (new CreditDebitNote)->setRelation('lines', collect($lineas));
        $metodo = new ReflectionMethod(CreditDebitNoteUblBuilder::class, 'buildLegalMonetaryTotals');

        return $metodo->invoke(new CreditDebitNoteUblBuilder, $nota);
    }
}
