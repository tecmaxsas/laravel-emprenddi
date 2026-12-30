<?php

namespace App\Services\Dian;

use DOMDocument;
use DOMNode;
use DOMXPath;

/**
 * Lee el XML de un documento recibido y lo entrega con las mismas claves que
 * usa el extractor del proveedor, para que el resto del sistema no note de
 * dónde salió el detalle.
 *
 * El extractor a veces devuelve solo la fila del listado de la DIAN (número,
 * emisor y CUFE), sin valores ni renglones: pide el XML por el endpoint de
 * eventos y la DIAN contesta «no encontrado». Pedido como documento normal
 * (`is_event: false`) el mismo XML sí existe.
 */
class ReceivedDocumentXmlReader extends DianApiClient
{
    /** El XML del documento, o null si la DIAN no lo entrega. */
    public function descargar(string $cufe): ?string
    {
        $r = $this->request('post', "/api/ubl2.1/xml/document/{$cufe}", ['is_event' => false]);

        return $r['ok'] ? self::xmlDelDocumento($r['data']) : null;
    }

    /**
     * @return array<string, mixed>|null  null si no es legible, no trae
     *                                    renglones o es de otro CUFE
     */
    public static function leer(string $xml, string $cufe): ?array
    {
        $dom = new DOMDocument;

        // El XML llega de la DIAN y a veces no es legible: eso es un caso
        // previsto, no un incidente. `@` silencia la salida pero el warning
        // igual llega al manejador de errores, así que PHPUnit marca WARN en
        // la prueba que a propósito le pasa basura. Con los errores internos
        // de libxml el fallo se queda donde corresponde: en el valor de
        // retorno.
        $erroresPropios = libxml_use_internal_errors(true);
        $legible = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($erroresPropios);

        if (! $legible || ! $dom->documentElement) {
            return null;
        }

        $raiz = $dom->documentElement->localName;
        $x = new DOMXPath($dom);

        if ($raiz === 'AttachedDocument') {
            // El sobre que se le manda al cliente: la factura va adentro.
            $interno = trim(self::texto($x, self::ruta('Attachment/ExternalReference/Description')));

            return $interno !== '' && ! str_contains($interno, '<AttachedDocument')
                ? self::leer($interno, $cufe)
                : null;
        }

        if (! in_array($raiz, ['Invoice', 'CreditNote', 'DebitNote'], true)
            || strcasecmp(trim(self::texto($x, self::ruta('UUID'))), $cufe) !== 0) {
            return null;
        }

        $renglones = [];

        foreach ($x->query(self::ruta($raiz.'Line')) as $linea) {
            $renglones[] = self::renglon($x, $linea);
        }

        if ($renglones === []) {
            return null;
        }

        $totales = $raiz === 'DebitNote' ? 'RequestedMonetaryTotal' : 'LegalMonetaryTotal';
        $impuestos = self::impuestos($x, $dom->documentElement);

        return [
            'TipoXml' => $raiz,
            'Fecha de Vencimiento' => self::texto($x, self::ruta('DueDate'))
                ?: (self::texto($x, self::ruta('PaymentMeans/PaymentDueDate')) ?: null),
            'Moneda' => self::texto($x, self::ruta('DocumentCurrencyCode')) ?: 'COP',
            'Metodo de Pago' => self::texto($x, self::ruta('PaymentMeans/ID')) ?: null,
            'Codigo Medio de Pago' => self::texto($x, self::ruta('PaymentMeans/PaymentMeansCode')) ?: null,
            'Sub Total' => self::numero($x, self::ruta($totales.'/LineExtensionAmount')),
            'Impuestos Cabecera' => self::suma($x, self::ruta('TaxTotal/TaxAmount')),
            'Retenciones' => self::suma($x, self::ruta('WithholdingTaxTotal/TaxAmount')),
            'Total a Pagar' => self::numero($x, self::ruta($totales.'/PayableAmount')),
            'TaxBreakdown' => $impuestos,
            'LineItems' => $renglones,
        ];
    }

    /** @return array<string, mixed> */
    private static function renglon(DOMXPath $x, DOMNode $linea): array
    {
        $descripcion = trim(preg_replace('/\s+/u', ' ',
            self::texto($x, self::ruta('Item/Description', false), $linea)) ?? '');

        $codigo = trim(self::texto($x, self::ruta('Item/SellersItemIdentification/ID', false), $linea))
            ?: trim(self::texto($x, self::ruta('Item/StandardItemIdentification/ID', false), $linea));

        $cantidad = '*[local-name()="InvoicedQuantity" or local-name()="CreditedQuantity" or local-name()="DebitedQuantity"]';

        return [
            'Nombre del Producto' => $descripcion,
            // Los servicios públicos y la telefonía no mandan código. Sin
            // uno, todos sus renglones se emparejarían como si fueran el
            // mismo; la descripción los distingue.
            'Referencia' => $codigo !== '' ? $codigo : mb_substr($descripcion, 0, 100),
            'Unidad de Medida' => self::texto($x, $cantidad.'/@unitCode', $linea) ?: null,
            'Cantidad' => self::numero($x, $cantidad, $linea),
            'Precio Unitario' => self::numero($x, self::ruta('Price/PriceAmount', false), $linea),
            'Total' => self::numero($x, self::ruta('LineExtensionAmount', false), $linea),
            'taxes' => self::impuestos($x, $linea),
            'total_tax_line' => self::suma($x, self::ruta('TaxTotal/TaxAmount', false), $linea),
        ];
    }

    /**
     * El IVA va primero: quien lee la tasa del renglón mira el primer impuesto.
     *
     * @return list<array<string, mixed>>
     */
    private static function impuestos(DOMXPath $x, DOMNode $nodo): array
    {
        $out = [];

        foreach ($x->query(self::ruta('TaxTotal/TaxSubtotal', false), $nodo) as $s) {
            $out[] = [
                'code' => self::texto($x, self::ruta('TaxCategory/TaxScheme/ID', false), $s),
                'name' => self::texto($x, self::ruta('TaxCategory/TaxScheme/Name', false), $s),
                'percent' => self::numero($x, self::ruta('TaxCategory/Percent', false), $s),
                'taxable_amount' => self::numero($x, self::ruta('TaxableAmount', false), $s),
                'amount' => self::numero($x, self::ruta('TaxAmount', false), $s),
            ];
        }

        usort($out, fn ($a, $b) => ($b['code'] === '01') <=> ($a['code'] === '01'));

        return $out;
    }

    /**
     * Ruta sin prefijos: cada proveedor declara los suyos. Desde la raíz va
     * anclada, para no leer nodos homónimos de las extensiones.
     */
    private static function ruta(string $ruta, bool $desdeLaRaiz = true): string
    {
        $pasos = array_map(fn ($p) => "*[local-name()='{$p}']", explode('/', $ruta));

        return ($desdeLaRaiz ? '/*/' : '').implode('/', $pasos);
    }

    private static function texto(DOMXPath $x, string $ruta, ?DOMNode $en = null): string
    {
        return (string) $x->evaluate("string({$ruta})", $en);
    }

    private static function numero(DOMXPath $x, string $ruta, ?DOMNode $en = null): float
    {
        return (float) self::texto($x, $ruta, $en);
    }

    private static function suma(DOMXPath $x, string $ruta, ?DOMNode $en = null): float
    {
        $total = 0.0;

        foreach ($x->query($ruta, $en) as $n) {
            $total += (float) $n->textContent;
        }

        return round($total, 6);
    }
}
