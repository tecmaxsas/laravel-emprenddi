<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Jobs\ExtraerDocumentosDian;
use App\Models\Dian\CompanyConfig;
use App\Models\Dian\ReceivedDocument;
use App\Models\Location;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\ThirdParty;
use App\Services\Dian\DianApiClient;
use App\Services\Dian\ReceivedDocumentCausation;
use App\Services\Dian\ReceivedDocumentImporter;
use App\Services\Purchases\PurchaseInvoiceEngine;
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

        Location::create([
            'company_id' => $this->empresa->id,
            'name' => 'Sede ZZ extractor',
            'code' => 'ZZE'.random_int(100, 999),
            'is_main' => true,
            'active' => true,
        ]);

        $this->limpiar[] = function () {
            DB::table('dian_supplier_product_map')->where('company_id', $this->empresa->id)->delete();
            DB::table('dian_received_documents')->where('company_id', $this->empresa->id)->delete();
            DB::table('third_parties')->where('company_id', $this->empresa->id)->delete();
            DB::table('locations')->where('company_id', $this->empresa->id)->delete();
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

    // ------------------------------------------------------- la causación

    /** Causar deja una factura de compra EN BORRADOR con sus renglones. */
    public function test_causar_deja_una_factura_en_borrador(): void
    {
        $doc = $this->documentoImportado();

        $r = app(ReceivedDocumentCausation::class)->causar($doc);
        $factura = $r['factura'];
        $this->olvidarFactura($factura);

        $this->assertSame(PurchaseInvoice::STATUS_DRAFT, $factura->status,
            'Causar nunca contabiliza: eso es una decisión del usuario.');
        $this->assertSame('FEBC24', $factura->supplier_invoice_number);
        $this->assertSame($doc->cufe, $factura->cufe);
        $this->assertCount(1, $factura->lines);

        $this->assertSame(ReceivedDocument::STATUS_CAUSADA, $doc->fresh()->status);
        $this->assertSame($factura->id, $doc->fresh()->purchase_invoice_id);
    }

    /** El proveedor se crea si no existía, con lo poco que trae la factura. */
    public function test_crea_el_proveedor_si_no_existia(): void
    {
        $doc = $this->documentoImportado();

        $r = app(ReceivedDocumentCausation::class)->causar($doc);
        $this->olvidarFactura($r['factura']);

        $proveedor = ThirdParty::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)
            ->where('document_number', '901846280')
            ->first();

        $this->assertNotNull($proveedor);
        $this->assertTrue((bool) $proveedor->is_supplier);
        $this->assertSame('DIGITAL BÚHO SAS', $proveedor->name);
    }

    /** Sin emparejar, el renglón queda marcado y la factura no se puede contabilizar. */
    public function test_un_renglon_sin_emparejar_bloquea_la_contabilizacion(): void
    {
        $doc = $this->documentoImportado();

        $r = app(ReceivedDocumentCausation::class)->causar($doc);
        $factura = $r['factura'];
        $this->olvidarFactura($factura);

        $this->assertSame(1, $r['sin_resolver']);

        $linea = $factura->lines->first();
        $this->assertNull($linea->product_id);
        $this->assertNull($linea->account_id,
            'Sin producto ni cuenta: así se reconoce un renglón pendiente.');

        $this->assertNotNull(
            app(ReceivedDocumentCausation::class)->porQueNoSePuedeContabilizar($factura),
        );

        // Y el motor de compras lo impide de verdad, no solo la pantalla.
        $this->expectExceptionMessageMatches('/sin producto ni cuenta/i');
        app(PurchaseInvoiceEngine::class)->post($factura->fresh('lines'));
    }

    /**
     * Emparejar resuelve el renglón de la factura que YA se causó.
     *
     * Si solo valiera para la próxima factura, habría que emparejar y
     * además corregir a mano la que se está mirando.
     */
    public function test_emparejar_resuelve_la_factura_ya_causada(): void
    {
        $doc = $this->documentoImportado();
        $r = app(ReceivedDocumentCausation::class)->causar($doc);
        $factura = $r['factura'];
        $this->olvidarFactura($factura);

        $producto = $this->producto();

        app(ReceivedDocumentCausation::class)
            ->emparejar($doc->fresh(), 'CFC-A', $producto->id, null, 'Certificado digital');

        $this->assertSame($producto->id, (int) $factura->fresh('lines')->lines->first()->product_id);
        $this->assertNull(
            app(ReceivedDocumentCausation::class)->porQueNoSePuedeContabilizar($factura->fresh('lines')),
            'Resuelto el renglón, ya no hay nada que impida contabilizar.',
        );
    }

    /** Y lo aprendido se aplica solo en la siguiente factura del mismo proveedor. */
    public function test_lo_emparejado_se_aplica_a_la_siguiente_factura(): void
    {
        $doc = $this->documentoImportado();
        $primera = app(ReceivedDocumentCausation::class)->causar($doc);
        $this->olvidarFactura($primera['factura']);

        $producto = $this->producto();
        app(ReceivedDocumentCausation::class)
            ->emparejar($doc->fresh(), 'CFC-A', $producto->id, null);

        // Otra factura del mismo proveedor, con el mismo código.
        $otra = $this->facturaDeEjemplo();
        $otra['CUFE'] = str_repeat('c', 40);
        $otra['Numero de Factura'] = 'FEBC99';
        app(ReceivedDocumentImporter::class)->importar($this->empresa, [$otra]);

        $segundoDoc = ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)
            ->where('cufe', str_repeat('c', 40))->firstOrFail();

        $segunda = app(ReceivedDocumentCausation::class)->causar($segundoDoc);
        $this->olvidarFactura($segunda['factura']);

        $this->assertSame(0, $segunda['sin_resolver'],
            'Emparejado una vez, la siguiente factura de ese proveedor se causa sola.');
        $this->assertSame($producto->id, (int) $segunda['factura']->lines->first()->product_id);
    }

    /** Un documento no se causa dos veces. */
    public function test_no_se_causa_dos_veces(): void
    {
        $doc = $this->documentoImportado();
        $r = app(ReceivedDocumentCausation::class)->causar($doc);
        $this->olvidarFactura($r['factura']);

        $this->expectExceptionMessageMatches('/ya se causó/i');
        app(ReceivedDocumentCausation::class)->causar($doc->fresh());
    }

    // --------------------------------------------------------- el job

    /**
     * El job hace el polling hasta el final.
     *
     * Es la trampa de este API: cada consulta AVANZA el proceso 5
     * documentos, y sin polling el job del proveedor se queda quieto. Si
     * esto lo hiciera el navegador, cerrar la pestaña dejaría la extracción
     * a medias sin que nadie se enterara.
     */
    public function test_el_job_insiste_hasta_que_la_extraccion_termina(): void
    {
        $this->configDeLaEmpresa();

        $llamadas = 0;

        Http::fake([
            '*/api/extractor/company' => Http::response(['success' => true, 'jobId' => 'job-1'], 202),
            '*/api/extractor/company/jobs/*' => function () use (&$llamadas) {
                $llamadas++;

                // Las dos primeras dicen «en proceso»; la tercera entrega.
                return $llamadas < 3
                    ? Http::response(['success' => true, 'status' => 'running', 'total' => 9, 'processed' => $llamadas * 5], 200)
                    : Http::response(['success' => true, 'status' => 'done', 'data' => [$this->facturaDeEjemplo()]], 200);
            },
        ]);

        (new ExtraerDocumentosDian(
            $this->empresa->id, 'https://catalogo.dian.gov.co/User/AuthToken?x', '2026-01-01', '2026-01-31'
        ))->handle(app(ReceivedDocumentImporter::class));

        $this->assertSame(3, $llamadas, 'Tiene que seguir preguntando hasta que el proveedor diga «done».');
        $this->assertSame(1, ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->count());

        $avance = ExtraerDocumentosDian::avance($this->empresa->id);
        $this->assertSame('done', $avance['estado']);
    }

    /** Si el proveedor reporta error, se publica y no se inventa nada. */
    public function test_el_job_publica_el_error_del_proveedor(): void
    {
        $this->configDeLaEmpresa();

        Http::fake([
            '*/api/extractor/company' => Http::response(['success' => true, 'jobId' => 'job-2'], 202),
            '*/api/extractor/company/jobs/*' => Http::response([
                'success' => true, 'status' => 'error', 'message' => 'El token de la DIAN caducó.',
            ], 200),
        ]);

        (new ExtraerDocumentosDian(
            $this->empresa->id, 'https://x', '2026-01-01', '2026-01-31'
        ))->handle(app(ReceivedDocumentImporter::class));

        $avance = ExtraerDocumentosDian::avance($this->empresa->id);

        $this->assertSame('error', $avance['estado']);
        $this->assertStringContainsString('caducó', $avance['mensaje']);
        $this->assertSame(0, ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->count());
    }

    /** Sin facturación electrónica configurada, no se intenta nada. */
    public function test_sin_configuracion_dian_el_job_no_llama_a_nadie(): void
    {
        Http::fake();

        (new ExtraerDocumentosDian(
            $this->empresa->id, 'https://x', '2026-01-01', '2026-01-31'
        ))->handle(app(ReceivedDocumentImporter::class));

        Http::assertNothingSent();
        $this->assertSame('error', ExtraerDocumentosDian::avance($this->empresa->id)['estado']);
    }

    // --------------------------------------------------------- auxiliares

    private function configDeLaEmpresa(): CompanyConfig
    {
        $config = CompanyConfig::create([
            'company_id' => $this->empresa->id,
            'api_url' => 'https://apidian.pruebas.local',
            'api_token' => 'tok-empresa',
            'company_registered' => true,
            'environment' => CompanyConfig::ENV_PRODUCTION,
        ]);

        $this->limpiar[] = fn () => DB::table('dian_company_configs')->where('id', $config->id)->delete();

        return $config;
    }

    private function documentoImportado(): ReceivedDocument
    {
        app(ReceivedDocumentImporter::class)->importar($this->empresa, [$this->facturaDeEjemplo()]);

        return ReceivedDocument::withoutGlobalScopes()
            ->where('company_id', $this->empresa->id)->firstOrFail();
    }

    private function producto(): Product
    {
        $producto = Product::withoutGlobalScopes()->create([
            'company_id' => $this->empresa->id,
            'code' => 'ZZCFC'.random_int(1000, 9999),
            'name' => 'Certificado ZZ',
            'type' => 'service',
            'unit_of_measure' => 'service',
            'track_inventory' => false,
            'is_purchasable' => true,
            'active' => true,
        ]);

        $this->limpiar[] = fn () => DB::table('products')->where('id', $producto->id)->delete();

        return $producto;
    }

    private function olvidarFactura(PurchaseInvoice $factura): void
    {
        $this->limpiar[] = function () use ($factura) {
            DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $factura->id)->delete();
            DB::table('purchase_invoices')->where('id', $factura->id)->delete();
        };
    }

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
