<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Dian\CompanyConfig;
use App\Models\Dian\RadianEvent;
use App\Models\Dian\ReceivedDocument;
use App\Services\Dian\DianApiClient;
use App\Services\Dian\RadianEvents;
use App\Services\Dian\RadianEventSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Eventos RADIAN sobre las facturas que nos emitieron.
 *
 * Lo que de verdad se vigila aquí no es que la llamada salga, sino tres
 * cosas que pueden costar dinero:
 *
 *   - `success: true` del proveedor NO es «la DIAN lo aceptó»;
 *   - la aceptación expresa exige eventos previos, y saltársela convierte
 *     la factura en título valor sin pasar por donde debe;
 *   - si la DIAN registra un evento DISTINTO del que pedimos, hay que
 *     enterarse en el momento: un rechazo es irreversible.
 *
 * Usa la base de desarrollo y borra lo que crea en tearDown.
 */
class DianRadianTest extends TestCase
{
    private Company $empresa;

    private ReceivedDocument $documento;

    /** @var list<callable> */
    private array $limpiar = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->empresa = Company::create([
            'nit' => 'ZZ'.random_int(1000000, 9999999),
            'name' => 'Empresa ZZ radian',
            'document_type' => 'nit',
            'organization_type' => 'juridica',
            'regime_type' => 'comun',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'active' => true,
        ]);

        CompanyConfig::create([
            'company_id' => $this->empresa->id,
            'api_url' => 'https://apidian.pruebas.local',
            'api_token' => 'tok-empresa',
            'company_registered' => true,
            'environment' => CompanyConfig::ENV_PRODUCTION,
        ]);

        $this->documento = ReceivedDocument::create([
            'company_id' => $this->empresa->id,
            'cufe' => str_repeat('f', 60),
            'folio' => 'FEV568',
            'supplier_document' => '890206034',
            'supplier_name' => 'CONSTRUCCIONES ZZ',
            'total' => 92400,
            'status' => ReceivedDocument::STATUS_PENDING,
        ]);

        $this->limpiar[] = function () {
            DB::table('dian_radian_events')->where('company_id', $this->empresa->id)->delete();
            DB::table('dian_received_documents')->where('company_id', $this->empresa->id)->delete();
            DB::table('dian_company_configs')->where('company_id', $this->empresa->id)->delete();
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

    /** El acuse de recibo se manda con el cuerpo que el proveedor espera. */
    public function test_el_acuse_de_recibo_manda_el_cuerpo_correcto(): void
    {
        Http::fake(['*' => Http::response($this->respuestaAceptada('030'), 200)]);

        $evento = app(RadianEventSender::class)
            ->enviar($this->documento, RadianEvents::ACUSE_DE_RECIBO);

        Http::assertSent(function (Request $r) {
            return str_contains($r->url(), '/api/ubl2.1/send-event-data')
                && $r['event_id'] === RadianEvents::ACUSE_DE_RECIBO
                // Va explícito aunque sea null: omitirlo da error de validación.
                && array_key_exists('type_rejection_id', $r->data())
                && $r['type_rejection_id'] === null
                && $r['document_reference']['cufe'] === str_repeat('f', 60);
        });

        $this->assertTrue($evento->fueAceptado());
        $this->assertSame('030', $evento->dian_code);
        $this->assertNotNull($evento->cude);
    }

    /**
     * «success: true» no es «la DIAN lo aceptó».
     *
     * El proveedor devuelve éxito cuando procesó la petición. Lo que manda
     * es `IsValid`. Leer solo `success` da por registrado un evento que la
     * DIAN rechazó, y esa factura nunca llegará a ser título valor sin que
     * nadie se entere.
     */
    public function test_un_rechazo_de_la_dian_no_se_toma_por_exito(): void
    {
        Http::fake(['*' => Http::response([
            'success' => true,
            'message' => 'ApplicationResponse generada con éxito',
            'ResponseDian' => ['Envelope' => ['Body' => ['SendEventUpdateStatusResponse' => [
                'SendEventUpdateStatusResult' => [
                    'ErrorMessage' => ['string' => 'Regla: LGC62, Rechazo: La factura referenciada no es de tipo crédito, PaymentMeansID=2'],
                    'IsValid' => 'false',
                    'StatusCode' => '99',
                    'StatusDescription' => 'Documento con errores en campos mandatorios.',
                    'XmlFileName' => 'ar030090124923200026SETP',
                ],
            ]]]],
            'cude' => str_repeat('9', 40),
        ], 200)]);

        $evento = app(RadianEventSender::class)
            ->enviar($this->documento, RadianEvents::ACUSE_DE_RECIBO);

        $this->assertFalse($evento->fueAceptado());
        $this->assertSame(RadianEvent::STATUS_RECHAZADO, $evento->status);
        $this->assertStringContainsString('LGC62', (string) $evento->message,
            'La regla de la DIAN es lo único que explica por qué se rechazó.');
    }

    /** La aceptación expresa exige el acuse y el recibo del bien. */
    public function test_la_aceptacion_expresa_exige_los_eventos_previos(): void
    {
        Http::fake();

        $this->expectExceptionMessageMatches('/030.*032|032.*030/s');
        app(RadianEventSender::class)->enviar($this->documento, RadianEvents::ACEPTACION_EXPRESA);
    }

    /** Con los previos registrados, ya se puede aceptar. */
    public function test_con_los_previos_registrados_se_puede_aceptar(): void
    {
        $this->yaRegistrado('030', RadianEvents::ACUSE_DE_RECIBO);
        $this->yaRegistrado('032', RadianEvents::RECIBO_DEL_BIEN);

        Http::fake(['*' => Http::response($this->respuestaAceptada('033'), 200)]);

        $evento = app(RadianEventSender::class)
            ->enviar($this->documento, RadianEvents::ACEPTACION_EXPRESA);

        $this->assertTrue($evento->fueAceptado());
        $this->assertSame('033', $evento->dian_code);
    }

    /** El mismo evento no se registra dos veces. */
    public function test_el_mismo_evento_no_se_registra_dos_veces(): void
    {
        $this->yaRegistrado('030', RadianEvents::ACUSE_DE_RECIBO);

        Http::fake();

        $this->expectExceptionMessageMatches('/ya tiene registrado/i');
        app(RadianEventSender::class)->enviar($this->documento, RadianEvents::ACUSE_DE_RECIBO);
    }

    /** Un rechazo sin motivo no sale. */
    public function test_un_rechazo_exige_motivo(): void
    {
        Http::fake();

        $this->expectExceptionMessageMatches('/motivo/i');
        app(RadianEventSender::class)->enviar($this->documento, RadianEvents::RECHAZO);
    }

    /** Y con motivo, viaja el motivo. */
    public function test_el_rechazo_manda_el_motivo(): void
    {
        Http::fake(['*' => Http::response($this->respuestaAceptada('031'), 200)]);

        app(RadianEventSender::class)->enviar($this->documento, RadianEvents::RECHAZO, 1);

        Http::assertSent(fn (Request $r) => $r['event_id'] === RadianEvents::RECHAZO
            && $r['type_rejection_id'] === 1);
    }

    /**
     * Si la DIAN registra OTRO evento, se detecta.
     *
     * La documentación del proveedor se contradice sobre qué `event_id`
     * corresponde a cada código DIAN. Si el mapeo elegido estuviera mal,
     * esto lo delata en el primer envío —y no meses después, cuando una
     * factura resulte ser título valor sin que nadie lo pidiera—.
     */
    public function test_detecta_si_la_dian_registro_otro_evento(): void
    {
        // Pedimos el recibo del bien (032) y la DIAN confirma un ar033.
        Http::fake(['*' => Http::response($this->respuestaAceptada('033'), 200)]);

        $this->yaRegistrado('030', RadianEvents::ACUSE_DE_RECIBO);

        $evento = app(RadianEventSender::class)
            ->enviar($this->documento, RadianEvents::RECIBO_DEL_BIEN);

        $this->assertSame('032', $evento->dian_code, 'Es lo que pedimos.');
        $this->assertSame('033', $evento->dian_code_confirmado, 'Es lo que la DIAN registró.');
        $this->assertTrue($evento->registroOtroEvento(),
            'Un evento distinto del pedido puede convertir la factura en título valor: hay que saberlo ya.');
    }

    /** El código registrado se lee del nombre del ApplicationResponse. */
    public function test_lee_el_codigo_del_nombre_del_application_response(): void
    {
        $this->assertSame('033', DianApiClient::codigoRegistrado('ar033089020603400022FEVFEV568'));
        $this->assertSame('030', DianApiClient::codigoRegistrado('ar030090124923200026SETP'));
        $this->assertNull(DianApiClient::codigoRegistrado('otra-cosa.xml'));
        $this->assertNull(DianApiClient::codigoRegistrado(null));
    }

    /** El catálogo no tiene dos eventos con el mismo código DIAN. */
    public function test_el_catalogo_no_repite_codigos(): void
    {
        $codigos = array_values(RadianEvents::CODIGOS_DIAN);

        $this->assertSame($codigos, array_unique($codigos),
            'Dos eventos con el mismo código DIAN harían imposible saber cuál se registró.');

        foreach (RadianEvents::ENVIABLES as $id) {
            $this->assertArrayHasKey($id, RadianEvents::CODIGOS_DIAN);
            $this->assertArrayHasKey($id, RadianEvents::NOMBRES);
            $this->assertArrayHasKey($id, RadianEvents::EFECTOS,
                'Todo evento que se pueda pulsar tiene que explicar qué hace.');
        }
    }

    // --------------------------------------------------------- auxiliares

    private function yaRegistrado(string $codigo, int $eventId): void
    {
        RadianEvent::create([
            'company_id' => $this->empresa->id,
            'received_document_id' => $this->documento->id,
            'event_id' => $eventId,
            'dian_code' => $codigo,
            'status' => RadianEvent::STATUS_ENVIADO,
            'cude' => str_repeat('1', 40),
        ]);
    }

    /** @return array<string, mixed> */
    private function respuestaAceptada(string $codigo): array
    {
        return [
            'success' => true,
            'message' => 'ApplicationResponse generada con éxito',
            'ResponseDian' => ['Envelope' => ['Body' => ['SendEventUpdateStatusResponse' => [
                'SendEventUpdateStatusResult' => [
                    'ErrorMessage' => [],
                    'IsValid' => 'true',
                    'StatusCode' => '00',
                    'StatusDescription' => 'Procesado Correctamente.',
                    'StatusMessage' => "La Application response FEV568{$codigo}, ha sido autorizada.",
                    'XmlFileName' => "ar{$codigo}089020603400022FEVFEV568",
                ],
            ]]]],
            'cude' => str_repeat('c', 40),
            'invoice_number' => 'FEV568',
        ];
    }
}
