<?php

namespace Tests\Feature;

use App\Models\Dian\CompanyConfig;
use App\Services\Dian\DianApiClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * La llave de administración de apidian en el registro de una empresa.
 *
 * El registro es la única ruta del API que no lleva token propio —el token
 * per-empresa NACE de esa llamada— así que el proveedor la protege con una
 * llave de administración en el header `X-Admin-Token`. Antes la ruta era
 * abierta, el proveedor la cerró, y el paso 1 de la configuración empezó a
 * responder 403 hablando de un header que este código nunca había enviado.
 *
 * Lo que de verdad vigila este archivo es que la llave NO se pasee: es la
 * credencial con la que se dan de alta todas las empresas de la instalación,
 * y solo tiene que viajar en la llamada que la pide.
 *
 * No toca la base: el cliente lee la configuración de un modelo que no hace
 * falta guardar.
 */
class DianAdminTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /** El registro manda la llave en el header. */
    public function test_el_registro_de_empresa_manda_la_llave_de_administracion(): void
    {
        config(['services.dian.admin_token' => 'llave-de-prueba']);

        Http::fake(['*' => Http::response(['token' => 'tok-empresa'], 200)]);

        $resultado = $this->cliente()->registerCompany('900123456', 7, ['type_document_identification_id' => 6]);

        $this->assertTrue($resultado['ok']);

        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Admin-Token', 'llave-de-prueba'));
    }

    /**
     * Sin la llave configurada, no se llama al API.
     *
     * El 403 del proveedor habla de un header, no de lo que al operador le
     * falta hacer: quien lo lee en pantalla se queda sin saber qué tocar. Se
     * corta antes y se explica.
     */
    public function test_sin_la_llave_no_se_llama_al_api_y_se_explica_que_falta(): void
    {
        config(['services.dian.admin_token' => null]);

        Http::fake();

        $resultado = $this->cliente()->registerCompany('900123456', 7, []);

        $this->assertFalse($resultado['ok']);
        $this->assertStringContainsString('DIAN_ADMIN_TOKEN', (string) $resultado['error']);

        Http::assertNothingSent();
    }

    /** Una llave en blanco cuenta como ausente. */
    public function test_una_llave_en_blanco_cuenta_como_que_falta(): void
    {
        config(['services.dian.admin_token' => '   ']);

        Http::fake();

        $this->assertFalse($this->cliente()->registerCompany('900123456', 7, [])['ok']);

        Http::assertNothingSent();
    }

    /**
     * Y la llave NO viaja en las demás llamadas.
     *
     * Es la credencial con la que se dan de alta todas las empresas de la
     * instalación. Mandarla en cada factura la pasearía por llamadas que no
     * la necesitan y multiplicaría por mil las oportunidades de que quede
     * registrada en el log de alguien.
     */
    public function test_la_llave_no_viaja_en_las_demas_llamadas(): void
    {
        config(['services.dian.admin_token' => 'llave-de-prueba']);

        Http::fake(['*' => Http::response(['success' => true], 200)]);

        $cliente = $this->cliente();
        $cliente->saveSoftware(['id' => 'x', 'pin' => 1]);
        $cliente->sendInvoice(['number' => 1]);

        Http::assertSent(fn (Request $r) => ! $r->hasHeader('X-Admin-Token'));
    }

    /** Las demás llamadas siguen yendo con el token de la empresa. */
    public function test_las_demas_llamadas_siguen_usando_el_token_de_la_empresa(): void
    {
        config(['services.dian.admin_token' => 'llave-de-prueba']);

        Http::fake(['*' => Http::response(['success' => true], 200)]);

        $this->cliente()->saveSoftware(['id' => 'x', 'pin' => 1]);

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer tok-empresa'));
    }

    private function cliente(): DianApiClient
    {
        // Sin guardar: el cliente solo lee la URL y el token de la config.
        return new DianApiClient(new CompanyConfig([
            'company_id' => 1,
            'api_url' => 'https://apidian.pruebas.local',
            'api_token' => 'tok-empresa',
        ]));
    }
}
