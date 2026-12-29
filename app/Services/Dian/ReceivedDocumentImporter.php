<?php

namespace App\Services\Dian;

use App\Models\Company;
use App\Models\Dian\ReceivedDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Guarda lo que devuelve el extractor de la DIAN.
 *
 * ---------------------------------------------------------------------
 * LO QUE HAY QUE SABER DE ESTOS DATOS
 * ---------------------------------------------------------------------
 *
 * Las claves vienen en español, con espacios y tildes («Numero de Factura»,
 * «Razon Social del Emisor»). No se normalizan en la tabla por capricho:
 * leerlas tal cual en todas partes sería repetir esas cadenas por medio
 * sistema, y la primera vez que el proveedor cambie una mayúscula se rompe
 * en diez sitios en vez de en uno. Aquí se traducen una sola vez; el resto
 * del sistema ve columnas normales.
 *
 * **El precio unitario de las líneas NO es de fiar.** Comprobado contra los
 * ejemplos del propio manual del proveedor:
 *
 *   Cantidad 1 · «Precio Unitario» 143.273,95 · «Total» 99.495,80
 *   Cantidad 1 · «Precio Unitario» 148.000,00 · «Total» 124.369,75
 *   Cantidad 2 · «Precio Unitario» 148.000,00 · «Total» 248.739,50
 *
 * En los tres, `Total` es la BASE GRAVABLE y cuadra exactamente con el total
 * del documento dividido por el IVA. `Precio Unitario` a veces trae el
 * precio con impuesto y a veces un número que no cuadra con nada. Por eso el
 * costo unitario se DERIVA (`Total / Cantidad`) y nunca se lee de ahí: usar
 * ese campo metería costos inventados en el inventario.
 *
 * ---------------------------------------------------------------------
 * SOLO LO QUE ES NUESTRO
 * ---------------------------------------------------------------------
 *
 * Se descarta todo documento cuyo «NIT del Receptor» no sea el de la
 * empresa. El extractor puede devolver cosas de otro —y causar la factura de
 * un tercero sería meter en nuestra contabilidad un gasto que no existe—.
 */
class ReceivedDocumentImporter
{
    /**
     * Tope para buscar los XML que falten. El job tiene su propio límite y
     * pasarlo perdería el resumen; lo que quede se completa al repetir.
     */
    protected const SEGUNDOS_BUSCANDO_XML = 600;

    /**
     * @param  array<int, array<string, mixed>>  $documentos  El `data` del extractor
     * @param  ReceivedDocumentXmlReader|null  $lector  Con qué buscar el XML de los que llegan sin detalle
     * @return array{guardados: int, repetidos: int, ajenos: int, invalidos: int, completados: int, sin_detalle: int}
     */
    public function importar(
        Company $empresa,
        array $documentos,
        string $ambiente = 'production',
        ?ReceivedDocumentXmlReader $lector = null,
    ): array {
        $resumen = ['guardados' => 0, 'repetidos' => 0, 'ajenos' => 0, 'invalidos' => 0,
            'completados' => 0, 'sin_detalle' => 0];
        $limite = microtime(true) + self::SEGUNDOS_BUSCANDO_XML;
        $nitPropio = $this->soloDigitos((string) $empresa->nit);

        foreach ($documentos as $documento) {
            if (! is_array($documento)) {
                $resumen['invalidos']++;

                continue;
            }

            $cufe = trim((string) ($documento['CUFE'] ?? ''));

            if ($cufe === '') {
                // Sin CUFE no hay documento: no se puede identificar, ni
                // evitar que entre dos veces, ni consultar su XML.
                $resumen['invalidos']++;

                continue;
            }

            $receptor = $this->soloDigitos((string) ($documento['NIT del Receptor'] ?? ''));

            if ($nitPropio !== '' && $receptor !== '' && $receptor !== $nitPropio) {
                $resumen['ajenos']++;

                continue;
            }

            $yaEstaba = ReceivedDocument::query()
                ->where('company_id', $empresa->id)
                ->where('cufe', $cufe)
                ->first();

            if ($yaEstaba) {
                // No se pisa: puede estar ya causado, y reescribirlo
                // borraría el enlace con su factura de compra. La excepción
                // es el que quedó sin detalle: a ese hay que completarlo.
                $resumen['repetidos']++;

                if ($yaEstaba->status === ReceivedDocument::STATUS_PENDING && self::sinDetalle($yaEstaba)) {
                    $completo = $this->completar($yaEstaba, microtime(true) < $limite ? $lector : null, $documento);
                    $resumen[$completo ? 'completados' : 'sin_detalle']++;
                }

                continue;
            }

            $nuevo = DB::transaction(fn () => ReceivedDocument::create([
                'company_id' => $empresa->id,
                'cufe' => $cufe,
                'environment' => $ambiente,
                'document_type' => $documento['TipoDocumento'] ?? null,
                'number' => $this->texto($documento['Numero de Factura'] ?? null, 40),
                'folio' => $this->texto($documento['Numero de Factura'] ?? null, 60),
                'issue_date' => $this->fecha($documento['Fecha de Creación'] ?? null),
                'supplier_document' => $this->soloDigitos((string) ($documento['NIT del Emisor'] ?? '')) ?: null,
                'supplier_name' => $this->texto($documento['Razon Social del Emisor'] ?? null, 255),
                'subtotal' => $this->numero($documento['Sub Total'] ?? null),
                'tax_total' => $this->numero($documento['Impuestos Cabecera'] ?? null),
                'total' => $this->numero($documento['Total a Pagar'] ?? null),
                'currency' => $this->texto($documento['Moneda'] ?? 'COP', 5) ?: 'COP',
                'payload' => $documento,
                'status' => ReceivedDocument::STATUS_PENDING,
                'extracted_at' => now(),
                'extracted_by_user_id' => Auth::id(),
            ]));

            $resumen['guardados']++;

            if (self::sinDetalle($nuevo)
                && ! $this->completar($nuevo, microtime(true) < $limite ? $lector : null)) {
                $resumen['sin_detalle']++;
            }
        }

        return $resumen;
    }

    /** Llegó del listado de la DIAN pero sin valores o sin renglones. */
    public static function sinDetalle(ReceivedDocument $documento): bool
    {
        return $documento->total === null || $documento->lineas() === [];
    }

    /** 91 es el código de la DIAN; el tipo del XML cubre los demás. */
    public static function esNotaCredito(ReceivedDocument $documento): bool
    {
        return in_array($documento->document_type, ['91', 'CreditNote'], true)
            || ($documento->payload['TipoXml'] ?? null) === 'CreditNote';
    }

    /**
     * Le pone valores y renglones a un documento que llegó sin ellos.
     *
     * Primero con lo que traiga la extracción nueva y, si tampoco viene ahí,
     * con el XML de la DIAN. Devuelve si quedó completo.
     *
     * @param  array<string, mixed>  $reciente
     */
    public function completar(
        ReceivedDocument $documento,
        ?ReceivedDocumentXmlReader $lector,
        array $reciente = [],
    ): bool {
        $xml = null;
        $datos = ! empty($reciente['LineItems']) && is_numeric($reciente['Total a Pagar'] ?? null)
            ? $reciente
            : null;

        if ($datos === null && $lector) {
            $xml = $lector->descargar($documento->cufe);
            $datos = $xml !== null ? ReceivedDocumentXmlReader::leer($xml, $documento->cufe) : null;

            if ($datos !== null) {
                $datos['Estado extracción'] = 'completado';
                $datos['Detalle extracción'] = 'Detalle leído del XML de la DIAN.';
            }
        }

        if ($datos === null) {
            return false;
        }

        $documento->update([
            'subtotal' => $this->numero($datos['Sub Total'] ?? null),
            'tax_total' => $this->numero($datos['Impuestos Cabecera'] ?? null),
            'total' => $this->numero($datos['Total a Pagar'] ?? null),
            'currency' => $this->texto($datos['Moneda'] ?? null, 5) ?: 'COP',
            'xml' => $xml ?? $documento->xml,
            'payload' => array_merge($documento->payload ?? [], $datos),
        ]);

        return true;
    }

    /**
     * Las líneas del documento, ya normalizadas y con el costo derivado.
     *
     * @return list<array{codigo: string, descripcion: string, cantidad: float,
     *                    base: float, costo_unitario: float, tasa_iva: float, iva: float}>
     */
    public function lineasNormalizadas(ReceivedDocument $documento): array
    {
        $out = [];

        foreach ($documento->lineas() as $linea) {
            if (! is_array($linea)) {
                continue;
            }

            $cantidad = (float) ($linea['Cantidad'] ?? 0);
            $base = (float) ($linea['Total'] ?? 0);

            if ($cantidad <= 0) {
                // Una línea sin cantidad no se puede costear ni inventariar.
                // Se deja fuera en vez de inventarle un 1.
                continue;
            }

            $impuestos = is_array($linea['taxes'] ?? null) ? $linea['taxes'] : [];
            $tasa = (float) ($impuestos[0]['percent'] ?? 0);

            $out[] = [
                // Sin código, la descripción hace de código: con '' todos los
                // renglones sin código se emparejarían como si fueran el mismo.
                'codigo' => $this->texto($linea['Referencia'] ?? null, 100)
                    ?: ($this->texto($linea['Nombre del Producto'] ?? null, 100) ?: ''),
                'descripcion' => $this->texto($linea['Nombre del Producto'] ?? null, 255) ?: '',
                'cantidad' => $cantidad,
                'base' => round($base, 2),
                // Derivado, NUNCA leído de «Precio Unitario»: ese campo no
                // cuadra con el documento (ver la cabecera de esta clase).
                'costo_unitario' => round($base / $cantidad, 4),
                'tasa_iva' => $tasa,
                'iva' => round((float) ($linea['total_tax_line'] ?? 0), 2),
            ];
        }

        return $out;
    }

    /**
     * ¿Las líneas suman lo que dice la cabecera?
     *
     * Si no cuadran, el documento se puede guardar igual —es un hecho de la
     * DIAN— pero no se debería causar a ciegas: significaría meter en la
     * contabilidad un total que no es el de la factura. Quien cause tiene
     * que verlo.
     */
    public function cuadra(ReceivedDocument $documento, float $tolerancia = 1.0): bool
    {
        $lineas = $this->lineasNormalizadas($documento);

        if ($lineas === []) {
            return false;
        }

        $base = array_sum(array_column($lineas, 'base'));

        return abs($base - (float) $documento->subtotal) <= $tolerancia;
    }

    /* ------------------------------------------------------------------ */

    protected function soloDigitos(string $valor): string
    {
        return preg_replace('/\D/', '', $valor) ?? '';
    }

    protected function texto(mixed $valor, int $max): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : mb_substr($texto, 0, $max);
    }

    protected function numero(mixed $valor): ?float
    {
        return is_numeric($valor) ? round((float) $valor, 2) : null;
    }

    protected function fecha(mixed $valor): ?string
    {
        if (! $valor) {
            return null;
        }

        try {
            return Carbon::parse((string) $valor)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
