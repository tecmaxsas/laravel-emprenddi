<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Dian\CompanyConfig;
use App\Models\Dian\ReceivedDocument;
use App\Services\Dian\DianApiClient;
use App\Services\Dian\ReceivedDocumentImporter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * El extractor de facturas de compra de la DIAN.
 *
 * Trae lo que OTROS nos emitieron. Lo que esta prueba vigila no es que la
 * llamada salga —eso es lo fácil— sino las tres trampas de estos datos:
 *
 *   - el «Precio Unitario» de las líneas NO cuadra con el documento, así
 *     que el costo hay que derivarlo;
 *   - el extractor puede devolver facturas de OTRA empresa;
 *   - y el mismo documento puede llegar dos veces.
 *
 * Los datos de ejemplo salen del manual del proveedor, sin retocar: si se
 * «arreglaran» para que cuadren, la prueba dejaría de probar lo que de
 * verdad llega.
 *
 * Usa la base de desarrollo y borra lo que crea en tearDown.
 */
class DianExtractorTest extends TestCase
{
    private Company $empresa;

    /** @var list<callable> */
    private array $limpiar = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->empresa = Company::create([
            'nit' => 'ZZ'.random_int(1000000, 9999999),
            'name' => 'Empresa ZZ extractor',
            'document_type' => 'nit',
            'organization_type' => 'juridica',
            'regime_type' => 'comun',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'active' => true,
        ]);

        $this->limpiar[] = function () {
            DB::table('dian_received_documents')->where('company_id', $this->empresa->id)->delete();
            DB::table('companies')->where('id', $this->empresa->id)->delete();
        };
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->limpiar) as $fn) {
            $fn();
        }

        $this->limpiar = [];

        parent::tearDown();
    }

    // ------------------------------------------------------- el transporte

    /** La extracción manda lo que el proveedor pide y con el token de la empresa. */
    public function test_la_extraccion_manda_el_cuerpo_y_el_token_que_el_proveedor_espera(): void
    {
        Http::fake(['*' => Http::response(['log' => [], 'data' => []], 200)]);

        $this->cliente()->extraerDocumentos('https://catalogo-vpfe.dian.gov.co/User/AuthToken?x', '2026-01-01', '2026-01-31');

        Http::assertSent(function (Request $r) {
            return str_contains($r->url(), '/api/extractor/company/stream')
                && $r->hasHeader('Authorization', 'Bearer tok-empresa')
                && $r['tipo'] === 'Received'
                && $r['fechaDesde'] === '2026-01-01'
                && $r['fechaHasta'] === '2026-01-31';
        });
    }

    /**
     * Un `tipo` que el proveedor no entiende se corrige antes de salir.
     *
     * Su API responde 502 —no 422— a un cuerpo inválido, con un mensaje que
     * no dice cuál es el campo malo. Más vale no mandárselo.
     */
    public function test_un_tipo_desconocido_se_corrige_a_recibidos(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 200)]);

        $this->cliente()->extraerDocumentos('https://x', '2026-01-01', '2026-01-31', 'Cualquiera');

        Http::assertSent(fn (Request $r) => $r['tipo'] === 'Received');
    }

    /** El XML viene en base64 a cinco niveles dentro del sobre de la DIAN. */
    public function test_saca_el_xml_del_sobre_de_la_dian(): void
    {
        $xml = '<?xml version="1.0"?><Invoice>hola</Invoice>';

        $respuesta = ['ResponseDian' => ['Envelope' => ['Body' => [
            'GetXmlByDocumentKeyResponse' => ['GetXmlByDocumentKeyResult' => [
                'Code' => '100',
                'XmlBytesBase64' => base64_encode($xml),
            ]],
        ]]]];

        $this->assertSame($xml, DianApiClient::xmlDelDocumento($respuesta));
    }

    /** Y si la DIAN rechaza la consulta, no revienta: devuelve null. */
    public function test_si_la_dian_rechaza_la_consulta_no_revienta(): void
    {
        $this->assertNull(DianApiClient::xmlDelDocumento(['success' => false]));
        $this->assertNull(DianApiClient::xmlDelDocumento([]));
    }

    // ------------------------------------------------------- la importación

    /** Un documento del extractor queda guardado con sus datos. */
    public function test_guarda_el_documento_con_sus_datos(): void
    {
        $resumen = app(ReceivedDocumentImporter::class)
            ->importar($this->empresa, [$this->facturaDeEjemplo()]);

        $this->assertSame(1, $resumen['guardados']);

        $doc = ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->firstOrFail();

        $this->assertSame('FEBC24', $doc->number);
        $this->assertSame('901846280', $doc->supplier_document);
        $this->assertSame('DIGITAL BÚHO SAS', $doc->supplier_name);
        $this->assertEqualsWithDelta(118400, (float) $doc->total, 0.01);
        $this->assertSame(ReceivedDocument::STATUS_PENDING, $doc->status);
    }

    /**
     * El costo unitario se DERIVA, no se lee.
     *
     * En este documento del manual: cantidad 1, «Precio Unitario»
     * 143.273,95 y «Total» 99.495,80. El bueno es el segundo —cuadra con el
     * total del documento dividido por el IVA— y el primero no cuadra con
     * nada. Leerlo metería un costo inventado en el inventario.
     */
    public function test_el_costo_unitario_sale_de_la_base_y_no_del_precio_unitario(): void
    {
        app(ReceivedDocumentImporter::class)->importar($this->empresa, [$this->facturaDeEjemplo()]);

        $doc = ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->firstOrFail();

        $lineas = app(ReceivedDocumentImporter::class)->lineasNormalizadas($doc);

        $this->assertCount(1, $lineas);
        $this->assertEqualsWithDelta(99495.8, $lineas[0]['costo_unitario'], 0.01,
            'El costo sale de la base gravable entre la cantidad.');
        $this->assertNotEqualsWithDelta(143273.95, $lineas[0]['costo_unitario'], 0.01,
            'Si vuelve a leerse «Precio Unitario», el inventario queda con costos que no son.');
    }

    /** Y las líneas cuadran contra la cabecera. */
    public function test_detecta_si_las_lineas_no_cuadran_con_la_cabecera(): void
    {
        $buena = $this->facturaDeEjemplo();

        $mala = $this->facturaDeEjemplo();
        $mala['CUFE'] = str_repeat('b', 40);
        $mala['LineItems'][0]['Total'] = 1;   // ya no suma lo que dice la cabecera

        app(ReceivedDocumentImporter::class)->importar($this->empresa, [$buena, $mala]);

        $importador = app(ReceivedDocumentImporter::class);
        $docs = ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->get()->keyBy('cufe');

        $this->assertTrue($importador->cuadra($docs[$this->facturaDeEjemplo()['CUFE']]));
        $this->assertFalse($importador->cuadra($docs[str_repeat('b', 40)]),
            'Causar un documento que no cuadra mete en la contabilidad un total que no es el de la factura.');
    }

    /**
     * Una factura de OTRA empresa no entra.
     *
     * El extractor puede devolverlas, y causarla metería en nuestra
     * contabilidad un gasto que no existe.
     */
    public function test_no_entra_la_factura_de_otra_empresa(): void
    {
        $ajena = $this->facturaDeEjemplo();
        $ajena['NIT del Receptor'] = '999999999';

        $resumen = app(ReceivedDocumentImporter::class)->importar($this->empresa, [$ajena]);

        $this->assertSame(1, $resumen['ajenos']);
        $this->assertSame(0, $resumen['guardados']);
        $this->assertSame(0, ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->count());
    }

    /** El mismo documento dos veces no se duplica ni se pisa. */
    public function test_el_mismo_documento_no_entra_dos_veces(): void
    {
        $importador = app(ReceivedDocumentImporter::class);

        $importador->importar($this->empresa, [$this->facturaDeEjemplo()]);

        // Se marca como causada; una segunda extracción no puede borrar eso.
        ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)
            ->update(['status' => ReceivedDocument::STATUS_CAUSADA]);

        $resumen = $importador->importar($this->empresa, [$this->facturaDeEjemplo()]);

        $this->assertSame(1, $resumen['repetidos']);
        $this->assertSame(1, ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->count());
        $this->assertSame(ReceivedDocument::STATUS_CAUSADA, ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->value('status'),
            'Reimportar no puede deshacer una causación.');
    }

    /** Un documento sin CUFE no se puede identificar: no entra. */
    public function test_un_documento_sin_cufe_no_entra(): void
    {
        $sinCufe = $this->facturaDeEjemplo();
        unset($sinCufe['CUFE']);

        $resumen = app(ReceivedDocumentImporter::class)->importar($this->empresa, [$sinCufe]);

        $this->assertSame(1, $resumen['invalidos']);
        $this->assertSame(0, $resumen['guardados']);
    }

    // --------------------------------------------------------- auxiliares

    private function cliente(): DianApiClient
    {
        return new DianApiClient(new CompanyConfig([
            'company_id' => $this->empresa->id,
            'api_url' => 'https://apidian.pruebas.local',
            'api_token' => 'tok-empresa',
        ]));
    }

    /**
     * Factura FEBC24 del manual del proveedor, sin retocar.
     *
     * Es la que tiene el «Precio Unitario» que no cuadra. Se deja tal cual a
     * propósito: arreglarla aquí sería probar unos datos que no existen.
     */
    private function facturaDeEjemplo(): array
    {
        return [
            'TipoDocumento' => 'Invoice',
            'TipoBusqueda' => 'Received',
            'Numero de Factura' => 'FEBC24',
            'CUFE' => str_repeat('a', 40),
            'Fecha de Creación' => '2025-08-05',
            'Fecha de Vencimiento' => '2025-08-05',
            'Moneda' => 'COP',
            'NIT del Emisor' => '901846280',
            'Razon Social del Emisor' => 'DIGITAL BÚHO SAS',
            'NIT del Receptor' => preg_replace('/\D/', '', $this->empresa->nit),
            'Razon Social del Receptor' => 'Empresa ZZ extractor',
            'Metodo de Pago' => '10',
            'Sub Total' => 99495.8,
            'Impuestos Cabecera' => 18904.2,
            'Retenciones' => 0,
            'Total a Pagar' => 118400,
            'TaxBreakdown' => [[
                'code' => '01', 'name' => 'IVA', 'percent' => 19,
                'taxable_amount' => 99495.8, 'amount' => 18904.2,
            ]],
            'LineItems' => [[
                'Nombre del Producto' => 'Certificados Firma Digital - DIAN Colombia - Anual',
                'Referencia' => 'CFC-A',
                'Unidad de Medida' => '94',
                'Cantidad' => 1,
                'Precio Unitario' => 143273.95,
                'Total' => 99495.8,
                'taxes' => [[
                    'code' => '01', 'name' => 'IVA', 'percent' => 19,
                    'taxable_amount' => 99495.8, 'amount' => 18904.2,
                ]],
                'total_tax_line' => 18904.2,
            ]],
        ];
    }
}
