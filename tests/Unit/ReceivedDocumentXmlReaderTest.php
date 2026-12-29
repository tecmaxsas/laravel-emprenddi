<?php

namespace Tests\Unit;

use App\Services\Dian\ReceivedDocumentXmlReader;
use PHPUnit\Framework\TestCase;

/** El detalle leído del XML sale con las claves del extractor. No toca la base. */
class ReceivedDocumentXmlReaderTest extends TestCase
{
    public function test_lee_totales_renglones_y_pone_el_iva_primero(): void
    {
        $d = ReceivedDocumentXmlReader::leer($this->xml(), 'abc');

        $this->assertSame('Invoice', $d['TipoXml']);
        $this->assertSame(200.0, $d['Sub Total']);
        $this->assertSame(46.0, $d['Impuestos Cabecera']);
        $this->assertSame(246.0, $d['Total a Pagar']);
        $this->assertSame(2.0, $d['LineItems'][0]['Cantidad']);
        $this->assertSame('01', $d['LineItems'][0]['taxes'][0]['code']);
        // Sin código del proveedor, la descripción identifica el renglón.
        $this->assertSame('Cargo fijo', $d['LineItems'][0]['Referencia']);
    }

    public function test_no_acepta_el_xml_de_otro_cufe_ni_uno_ilegible(): void
    {
        $this->assertNull(ReceivedDocumentXmlReader::leer($this->xml(), 'otro'));
        $this->assertNull(ReceivedDocumentXmlReader::leer('no es xml', 'abc'));
    }

    private function xml(): string
    {
        $imp = fn ($id, $p, $v) => "<c:TaxTotal><b:TaxAmount>$v</b:TaxAmount><c:TaxSubtotal><b:TaxableAmount>200</b:TaxableAmount>"
            ."<b:TaxAmount>$v</b:TaxAmount><c:TaxCategory><b:Percent>$p</b:Percent><c:TaxScheme><b:ID>$id</b:ID></c:TaxScheme>"
            .'</c:TaxCategory></c:TaxSubtotal></c:TaxTotal>';
        $impuestos = $imp('04', 4, 8).$imp('01', 19, 38);

        return '<Invoice xmlns="urn:i" xmlns:b="urn:b" xmlns:c="urn:c"><b:UUID>ABC</b:UUID>'.$impuestos
            .'<c:LegalMonetaryTotal><b:LineExtensionAmount>200</b:LineExtensionAmount><b:PayableAmount>246</b:PayableAmount></c:LegalMonetaryTotal>'
            .'<c:InvoiceLine><b:InvoicedQuantity unitCode="94">2</b:InvoicedQuantity><b:LineExtensionAmount>200</b:LineExtensionAmount>'
            .$impuestos.'<c:Item><b:Description>Cargo fijo</b:Description></c:Item></c:InvoiceLine></Invoice>';
    }
}
