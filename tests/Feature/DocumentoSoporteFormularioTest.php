<?php

namespace Tests\Feature;

use App\Filament\App\Resources\SupportDocumentResource;
use App\Filament\App\Resources\SupportDocumentResource\Pages\CreateSupportDocument;
use App\Models\Company;
use App\Models\Location;
use App\Models\ThirdParty;
use App\Models\User;
use App\Support\CurrentCompany;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El formulario del Documento Soporte: que se pueda leer lo que se digita.
 *
 * Un cliente reportó que no alcanzaba a ver los valores que escribía y no
 * sabía si el documento había quedado bien. No era una impresión suya: la
 * rejilla de las líneas repartía **dieciséis** columnas fijas, así que
 * «Cant.» y «Desc. %» ocupaban 1/16 del ancho —unos 60 px en un portátil, y
 * menos en una tablet— y el costo unitario 1/8. En pesos colombianos, donde
 * una cifra corriente tiene siete dígitos, ahí no cabe el valor: se ve un
 * pedazo y el resto hay que adivinarlo.
 *
 * El detalle revelador es que las facturas de compra —el mismo formulario,
 * el mismo modelo, el mismo motor contable— **ya estaban arregladas** con una
 * rejilla que se adapta al ancho de la pantalla. El documento soporte se
 * quedó con la versión vieja. Es el mismo patrón que lleva mordiendo todo el
 * proyecto: dos copias de la misma regla, se corrige una y la otra sigue
 * rota, callada, hasta que la encuentra un cliente.
 *
 * Por eso estas pruebas vigilan las dos cosas: que la aritmética que se le
 * muestra al usuario sea exactamente la que se guarda, y que la rejilla no
 * vuelva a nacer con columnas fijas.
 *
 * No toca la base de datos: todo lo que comprueba es la aritmética pura y el
 * código fuente del formulario.
 */
class DocumentoSoporteFormularioTest extends TestCase
{
    /** @var list<callable> */
    private array $limpiar = [];

    protected function tearDown(): void
    {
        $fallos = [];

        foreach (array_reverse($this->limpiar) as $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $fallos[] = $e->getMessage();
            }
        }

        $this->limpiar = [];

        parent::tearDown();

        $this->assertSame([], $fallos, 'La limpieza falló: '.implode(' · ', $fallos));
    }

    // ------------------------------------------------- la aritmética

    /** Una línea simple: cantidad por costo, sin descuento ni impuesto. */
    public function test_la_linea_mas_simple(): void
    {
        $d = SupportDocumentResource::desglose(3, 1_500_000);

        $this->assertSame(4_500_000.0, $d['subtotal']);
        $this->assertSame(0.0, $d['discount']);
        $this->assertSame(0.0, $d['tax']);
        $this->assertSame(4_500_000.0, $d['total']);
    }

    /**
     * El IVA se calcula sobre la base YA descontada, no sobre el subtotal.
     *
     * Aplicarlo antes del descuento infla el impuesto, y con él el total y el
     * asiento contable. Es un error que no se ve de frente —el total «parece
     * razonable»— y solo aparece cuando el proveedor reclama.
     */
    public function test_el_impuesto_va_despues_del_descuento(): void
    {
        $d = SupportDocumentResource::desglose(1, 1_000_000, descuentoPct: 10, tarifaImpuesto: 19);

        $this->assertSame(1_000_000.0, $d['subtotal']);
        $this->assertSame(100_000.0, $d['discount']);
        $this->assertSame(900_000.0, $d['taxable'], 'El IVA se calcula sobre lo que queda tras el descuento.');
        $this->assertSame(171_000.0, $d['tax'], '19 % de 900.000, no de 1.000.000.');
        $this->assertSame(1_071_000.0, $d['total']);
    }

    /** Tarifas con decimales: el INC del 8 %, el ICA del 0,414 %. */
    public function test_tarifas_con_decimales(): void
    {
        $d = SupportDocumentResource::desglose(1, 250_000, tarifaImpuesto: 8);

        $this->assertSame(20_000.0, $d['tax']);
        $this->assertSame(270_000.0, $d['total']);
    }

    /** Una línea vacía no revienta ni inventa cifras. */
    public function test_una_linea_sin_datos_da_cero(): void
    {
        $d = SupportDocumentResource::desglose(0, 0);

        $this->assertSame(0.0, $d['subtotal']);
        $this->assertSame(0.0, $d['total']);
    }

    /**
     * Los centavos se redondean en cada paso, no al final.
     *
     * Es lo que hace que la suma de las líneas cuadre con el total del
     * documento. Si una línea guarda 1.904,7619 y se muestra 1.904,76, el
     * documento termina descuadrado contra su propio asiento por unos pesos
     * —suficiente para que la contabilidad no cierre—.
     */
    public function test_los_centavos_quedan_redondeados(): void
    {
        $d = SupportDocumentResource::desglose(3, 1_666.666, tarifaImpuesto: 19);

        foreach (['subtotal', 'discount', 'taxable', 'tax', 'total'] as $campo) {
            $this->assertSame(
                round($d[$campo], 2),
                $d[$campo],
                "El campo «{$campo}» quedó con más de dos decimales: {$d[$campo]}",
            );
        }
    }

    /**
     * Lo que se le muestra al usuario sale del mismo cálculo que se guarda.
     *
     * Esta es la razón de que `desglose()` exista como función aparte. Antes
     * la fórmula estaba escrita dentro del formulario; al añadir el desglose
     * visible quedaron dos copias, y dos copias de una fórmula es como el
     * usuario termina viendo un número y la base guardando otro.
     */
    public function test_el_desglose_y_lo_guardado_salen_del_mismo_sitio(): void
    {
        $fuente = file_get_contents(app_path('Filament/App/Resources/SupportDocumentResource.php'));

        $this->assertSame(
            1,
            substr_count($fuente, '$cantidad * $costoUnitario'),
            'La fórmula de la línea aparece más de una vez: vuelve a haber dos copias que se pueden desalinear.',
        );

        foreach (['recomputeLine', 'lineBreakdown'] as $metodo) {
            $cuerpo = $this->cuerpoDe($fuente, $metodo);
            $this->assertStringContainsString(
                'desgloseDe($get)',
                $cuerpo,
                "«{$metodo}» no usa el cálculo compartido.",
            );
        }
    }

    // ------------------------------------------- la rejilla y los campos

    /**
     * La rejilla de las líneas se adapta al ancho de la pantalla.
     *
     * `columns(12)` a secas reparte doce columnas también en un celular. La
     * forma con `default` deja un campo por renglón cuando no hay ancho, que
     * es lo que hace legible el formulario en la tablet del almacén.
     */
    public function test_la_rejilla_de_lineas_se_adapta_a_la_pantalla(): void
    {
        $fuente = file_get_contents(app_path('Filament/App/Resources/SupportDocumentResource.php'));

        $this->assertStringContainsString(
            "->columns(['default' => 1, 'md' => 6, 'xl' => 12])",
            $fuente,
            'La rejilla de líneas volvió a columnas fijas.',
        );

        $this->assertStringNotContainsString(
            '->columns(16)',
            $fuente,
            'Volvieron las dieciséis columnas: ahí los valores en pesos no caben.',
        );
    }

    /**
     * Ningún campo del documento soporte reparte columnas fijas.
     *
     * Vale para la cabecera, las líneas y los totales. Un `columns(4)` suelto
     * en una pantalla angosta deja cuatro cajas de 150 px.
     */
    public function test_ninguna_seccion_reparte_columnas_fijas(): void
    {
        $culpables = [];

        foreach ($this->archivosDelDocumentoSoporte() as $ruta) {
            $fuente = file_get_contents($ruta);

            if (preg_match_all('/->columns\(\d+\)/', $fuente, $m)) {
                $culpables[] = str_replace(base_path().'/', '', $ruta).': '.implode(', ', $m[0]);
            }
        }

        $this->assertSame([], $culpables,
            "Estas secciones reparten columnas fijas y se aprietan en pantallas angostas:\n"
            .implode("\n", $culpables));
    }

    /**
     * La rueda del ratón no cambia los valores.
     *
     * Un `<input type="number">` enfocado responde al scroll cambiando su
     * valor. El usuario baja por el formulario para revisar, el puntero pasa
     * por encima del costo unitario y la cifra cambia sin que nadie la toque.
     * Es exactamente la queja de «no sé si quedó bien»: quedó mal, y no por
     * culpa de quien digitó.
     */
    public function test_la_rueda_del_raton_no_cambia_las_cifras(): void
    {
        $fuente = file_get_contents(app_path('Filament/App/Resources/SupportDocumentResource.php'));

        $numericos = substr_count($fuente, '->numeric()');
        $guardados = substr_count($fuente, "'onwheel' => 'this.blur()'");

        $this->assertGreaterThan(0, $numericos);
        $this->assertSame(
            $numericos,
            $guardados,
            "Hay {$numericos} campos numéricos y solo {$guardados} con el guardia de la rueda.",
        );
    }

    /**
     * Las cifras se escriben como se escriben en Colombia.
     *
     * `number_format($v, 2)` deja «1,500,000.00». Aquí el punto es el
     * separador de miles, así que esa cifra se lee a primera vista como mil
     * quinientos con cero decimales: justo el malentendido que el cliente
     * reportó.
     */
    public function test_los_pesos_llevan_punto_de_miles_y_coma_decimal(): void
    {
        $metodo = new \ReflectionMethod(SupportDocumentResource::class, 'pesos');
        $metodo->setAccessible(true);

        $this->assertSame('$ 1.500.000,00', $metodo->invoke(null, 1_500_000.0));
        $this->assertSame('$ 0,00', $metodo->invoke(null, 0.0));
        $this->assertSame('$ 1.071.000,50', $metodo->invoke(null, 1_071_000.5));
    }

    /** El porcentaje no arrastra los ceros que la base guarda. */
    public function test_el_porcentaje_no_muestra_ceros_de_sobra(): void
    {
        $metodo = new \ReflectionMethod(SupportDocumentResource::class, 'porcentaje');
        $metodo->setAccessible(true);

        $this->assertSame('19 %', $metodo->invoke(null, 19.0));
        $this->assertSame('3,5 %', $metodo->invoke(null, 3.5));
        $this->assertSame('0 %', $metodo->invoke(null, 0.0));
    }

    // --------------------------------------------- que el formulario abra

    /**
     * El formulario abre y muestra el desglose de la línea.
     *
     * Las dos pruebas de arriba leen el código fuente, y eso no basta: una
     * rejilla responsiva mal escrita o un `Placeholder` con HTML que Filament
     * no acepte pasan el grep y revientan al abrir la pantalla. Esta es la
     * que comprueba que el formulario de verdad se arma.
     */
    public function test_el_formulario_abre_y_muestra_el_desglose(): void
    {
        [$usuario, $empresa] = $this->usuarioQuePuedeCrear();

        $this->actingAs($usuario);
        app(CurrentCompany::class)->set($empresa);

        $sede = Location::withoutGlobalScopes()
            ->where('company_id', $empresa->id)->orderBy('id')->firstOrFail();

        $proveedor = ThirdParty::withoutGlobalScopes()
            ->where('company_id', $empresa->id)->orderBy('id')->firstOrFail();

        $pantalla = Livewire::test(CreateSupportDocument::class)->assertOk();

        // El repetidor guarda sus renglones con una clave propia, así que hay
        // que escribir sobre la que ya existe y no sobre la posición 0.
        $renglon = array_key_first($pantalla->get('data')['lines']);

        $pantalla
            ->set('data.third_party_id', $proveedor->id)
            ->set('data.location_id', $sede->id)
            ->set('data.date', now()->toDateString())
            ->set("data.lines.{$renglon}.description", 'ZZDS Servicio de prueba')
            ->set("data.lines.{$renglon}.quantity", 3)
            ->set("data.lines.{$renglon}.unit_cost", 1_500_000)
            ->assertOk()
            // 3 × 1.500.000 = 4.500.000, escrito como se escribe en Colombia.
            ->assertSee('Base $ 4.500.000,00')
            ->assertSee('4.500.000,00');

        $linea = $pantalla->get('data')['lines'][$renglon];

        $this->assertSame(4_500_000.0, (float) $linea['subtotal'],
            'Lo que se guarda tiene que ser lo mismo que se le muestra.');
        $this->assertSame(4_500_000.0, (float) $linea['total']);
    }

    // --------------------------------------------------------- auxiliares

    /**
     * Un usuario que pueda crear documentos soporte, y su empresa.
     *
     * Si ninguno de la base de desarrollo lo puede, se le da el permiso y se
     * le quita al terminar: una prueba saltada por falta de datos no
     * demuestra nada.
     *
     * @return array{0: User, 1: Company}
     */
    private function usuarioQuePuedeCrear(): array
    {
        $usuarios = User::query()->whereNotNull('company_id')->orderBy('id')->get();

        $usuario = $usuarios->first(fn (User $u) => $u->can('support_documents.create')
            && $u->can('support_documents.view'));

        if (! $usuario) {
            $usuario = $usuarios->firstOrFail();
            $usuario->givePermissionTo(['support_documents.view', 'support_documents.create']);

            $this->limpiar[] = fn () => $usuario->revokePermissionTo(
                ['support_documents.view', 'support_documents.create']);
        }

        return [$usuario, Company::findOrFail($usuario->company_id)];
    }

    /** @return list<string> */
    private function archivosDelDocumentoSoporte(): array
    {
        $rutas = [app_path('Filament/App/Resources/SupportDocumentResource.php')];

        $directorio = app_path('Filament/App/Resources/SupportDocumentResource');

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directorio)) as $archivo) {
            if ($archivo->isFile() && $archivo->getExtension() === 'php') {
                $rutas[] = $archivo->getPathname();
            }
        }

        return $rutas;
    }

    /** El cuerpo de un método, para mirar qué usa por dentro. */
    private function cuerpoDe(string $fuente, string $metodo): string
    {
        $inicio = strpos($fuente, "function {$metodo}(");
        $this->assertNotFalse($inicio, "No se encontró el método «{$metodo}».");

        // Hasta el siguiente «protected static function» o «public static
        // function», que es como está escrita la clase.
        $siguiente = preg_match(
            '/\n    (?:protected|public|private) /',
            substr($fuente, $inicio),
            $m,
            PREG_OFFSET_CAPTURE,
        );

        return $siguiente
            ? substr($fuente, $inicio, $m[0][1])
            : substr($fuente, $inicio);
    }
}
