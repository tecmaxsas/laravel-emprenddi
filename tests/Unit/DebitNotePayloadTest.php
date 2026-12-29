<?php

namespace Tests\Unit;

use App\Models\CreditDebitNote;
use App\Models\CreditDebitNoteLine;
use App\Services\Dian\CreditDebitNoteUblBuilder;
use Tests\TestCase;

/** Las notas viajan con los nombres de campo que el proveedor valida. No toca la base. */
class DebitNotePayloadTest extends TestCase
{
    public function test_la_nota_debito_usa_sus_propios_campos(): void
    {
        $p = $this->payload(CreditDebitNote::TYPE_DEBIT);

        $this->assertSame(5, $p['type_document_id']);
        $this->assertSame('1000.00', $p['requested_monetary_totals']['payable_amount']);
        $this->assertArrayNotHasKey('legal_monetary_totals', $p);
        $this->assertSame(3, $p['discrepancyresponsecode']);
        $this->assertSame('Cambio del valor', $p['discrepancyresponsedescription']);
        $this->assertCount(1, $p['debit_note_lines']);
    }

    public function test_la_nota_credito_manda_el_motivo(): void
    {
        $p = $this->payload(CreditDebitNote::TYPE_CREDIT);

        $this->assertSame(4, $p['type_document_id']);
        $this->assertArrayHasKey('legal_monetary_totals', $p);
        $this->assertArrayNotHasKey('requested_monetary_totals', $p);
        $this->assertArrayHasKey('credit_note_lines', $p);
        $this->assertSame(3, $p['discrepancyresponsecode']);
        $this->assertSame('Rebaja o descuento parcial o total', $p['discrepancyresponsedescription']);
    }

    /** El 5 era «Otros»: en una nota vieja no se transmite; en una nueva es pronto pago. */
    public function test_el_motivo_5_depende_de_cuando_se_hizo_la_nota(): void
    {
        $vieja = $this->payload(CreditDebitNote::TYPE_CREDIT, 5, '2026-11-03 15:38:26');
        $nueva = $this->payload(CreditDebitNote::TYPE_CREDIT, 5, '2027-01-15 08:00:00');

        $this->assertArrayNotHasKey('discrepancyresponsecode', $vieja);
        $this->assertSame(5, $nueva['discrepancyresponsecode']);
        $this->assertSame('Descuento comercial por pronto pago', $nueva['discrepancyresponsedescription']);
    }

    private function payload(string $tipo, int $motivo = 3, ?string $creada = null): array
    {
        $linea = (new CreditDebitNoteLine)->forceFill([
            'description' => 'Ajuste', 'quantity' => 1, 'unit_price' => 1000,
            'subtotal' => 1000, 'discount_amount' => 0, 'tax_amount' => 0,
        ])->setRelation('tax', null)->setRelation('product', null);

        $nota = (new CreditDebitNote)->forceFill([
            'type' => $tipo, 'prefix' => 'X', 'number' => 1, 'reason_code' => $motivo, 'created_at' => $creada,
        ]);

        foreach (['customer', 'location', 'saleInvoice', 'dianResolution'] as $r) {
            $nota->setRelation($r, null);
        }

        return (new CreditDebitNoteUblBuilder)->build($nota->setRelation('lines', $nota->newCollection([$linea])));
    }
}
