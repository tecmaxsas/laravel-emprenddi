<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Las pruebas tienen que elegir siempre la misma fila.
 *
 * Las pruebas de este proyecto corren contra la base de desarrollo, así que
 * casi todas empiezan buscando «un usuario cualquiera que tenga empresa»:
 *
 *     User::query()->whereNotNull('company_id')->firstOrFail();
 *
 * Sin `orderBy`, PostgreSQL devuelve la fila que le convenga —normalmente la
 * primera del archivo físico—, y ese orden **cambia cada vez que alguien
 * actualiza un registro**: un UPDATE reescribe la fila al final del montón.
 *
 * El resultado es un fallo que parece una regresión y no lo es. Ya pasó:
 * `EmployeePayrollSetupTest` empezó a fallar sin que nadie tocara nómina,
 * porque la consulta pasó a devolver a un CAJERO de otra empresa en vez del
 * administrador de la empresa demo. El cajero no tiene
 * `payroll.employees.manage`, así que el formulario respondía «no autorizado»
 * y la prueba culpaba al código de empleados. Lo que cambió fue el orden de
 * las filas, probablemente porque ahora se escribe `last_login_at` en cada
 * ingreso —y eso mueve la fila del usuario—.
 *
 * Media hora de buscar un error que no existía. De ahí este guardia.
 */
class PruebasDeterministasTest extends TestCase
{
    /**
     * Formas de «dame una fila cualquiera» que exigen desempate explícito.
     *
     * No se vigila cualquier `first()`: buscar por documento o por id ya es
     * determinista. Se vigilan los filtros que casan con muchas filas y de
     * los que se espera «la de siempre».
     *
     * @var list<string>
     */
    private const FILTROS_AMBIGUOS = [
        "whereNotNull('company_id')",
        "where('is_super_admin', true)",
        "where('is_super_admin', false)",
    ];

    public function test_ninguna_prueba_escoge_una_fila_al_azar(): void
    {
        $culpables = [];

        foreach ($this->archivosDePrueba() as $ruta) {
            foreach ($this->sentenciasDe(file_get_contents($ruta)) as $sentencia) {
                if (! $this->terminaEnUnaSolaFila($sentencia)) {
                    continue;
                }

                if (str_contains($sentencia, 'orderBy')) {
                    continue;
                }

                foreach (self::FILTROS_AMBIGUOS as $filtro) {
                    if (str_contains($sentencia, $filtro)) {
                        $culpables[] = str_replace(base_path().'/', '', $ruta)
                            .' → '.$this->resumir($sentencia);
                        break;
                    }
                }
            }
        }

        $this->assertSame([], $culpables,
            "Estas pruebas escogen una fila sin decir cuál, así que PostgreSQL puede\n"
            ."devolver otra en cualquier momento y el fallo parecerá una regresión.\n"
            ."Añade ->orderBy('id'):\n\n"
            .implode("\n", $culpables));
    }

    // --------------------------------------------------------- auxiliares

    private function terminaEnUnaSolaFila(string $sentencia): bool
    {
        return str_contains($sentencia, '->first()')
            || str_contains($sentencia, '->firstOrFail()')
            || str_contains($sentencia, '->value(');
    }

    /**
     * El fuente partido en sentencias, con los saltos de línea colapsados.
     *
     * Una consulta suele venir repartida en varias líneas, así que mirar
     * línea por línea no vería el `orderBy` que está dos renglones más abajo.
     *
     * @return list<string>
     */
    private function sentenciasDe(string $fuente): array
    {
        $plano = preg_replace('/\s+/', ' ', $fuente);

        return array_map('trim', explode(';', $plano));
    }

    private function resumir(string $sentencia): string
    {
        $sentencia = trim(substr($sentencia, max(0, strrpos($sentencia, '=') ?: 0), 160));

        return ltrim($sentencia, '= ');
    }

    /** @return list<string> */
    private function archivosDePrueba(): array
    {
        $rutas = [];

        $iterador = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('tests')),
        );

        foreach ($iterador as $archivo) {
            if (! $archivo->isFile() || ! str_ends_with($archivo->getFilename(), 'Test.php')) {
                continue;
            }

            // Este mismo archivo no: su comentario cita los patrones
            // prohibidos, y citarlos no es cometerlos.
            if ($archivo->getFilename() === 'PruebasDeterministasTest.php') {
                continue;
            }

            $rutas[] = $archivo->getPathname();
        }

        sort($rutas);

        return $rutas;
    }
}
