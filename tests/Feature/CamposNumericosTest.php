<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * La rueda del ratón no puede cambiar una cifra.
 *
 * Un `<input type="number">` enfocado responde al scroll cambiando su valor.
 * El usuario termina de escribir el costo unitario, baja por el formulario
 * para revisar el resto, el puntero pasa por encima de ese campo y la cifra
 * cambia sin que nadie la toque. Nada avisa.
 *
 * Es el peor tipo de defecto de los que afectan dinero: el usuario hizo todo
 * bien, el sistema guardó otra cosa, y cuando aparece la diferencia la culpa
 * recae sobre quien digitó. Un cliente lo reportó como «no sé si quedó bien
 * o mal», que es exactamente lo que se siente.
 *
 * Se arregla con una línea por campo:
 *
 *     ->extraInputAttributes(['onwheel' => 'this.blur()'])
 *
 * El campo pierde el foco en cuanto la rueda lo toca, así que el scroll pasa
 * de largo y el valor se queda quieto.
 *
 * Solo aplica a `TextInput`: en `TextColumn` y `TextEntry`, `->numeric()` es
 * un formateador de salida y no acepta atributos de entrada.
 *
 * No toca la base de datos: lee los fuentes.
 */
class CamposNumericosTest extends TestCase
{
    private const GUARDIA = "'onwheel' => 'this.blur()'";

    public function test_ningun_campo_numerico_cambia_con_la_rueda(): void
    {
        $culpables = [];

        foreach ($this->archivosDe(app_path('Filament')) as $ruta) {
            foreach ($this->numericosSinGuardia($ruta) as $linea) {
                $culpables[] = str_replace(base_path().'/', '', $ruta).':'.$linea;
            }
        }

        $this->assertSame([], $culpables,
            "Estos campos numéricos cambian de valor si la rueda del ratón pasa por\n"
            ."encima. Añade ->extraInputAttributes(['onwheel' => 'this.blur()']):\n\n"
            .implode("\n", $culpables));
    }

    /**
     * Las líneas con `->numeric()` de un TextInput que no llevan el guardia.
     *
     * @return list<int>
     */
    private function numericosSinGuardia(string $ruta): array
    {
        $lineas = file($ruta, FILE_IGNORE_NEW_LINES);
        $pendientes = [];

        foreach ($lineas as $i => $linea) {
            if (! str_contains($linea, '->numeric()')) {
                continue;
            }

            if ($this->componenteDe($lineas, $i) !== 'TextInput') {
                continue;
            }

            if ($this->cadenaProtegida($lineas, $i)) {
                continue;
            }

            $pendientes[] = $i + 1;
        }

        return $pendientes;
    }

    /**
     * Si la cadena de este campo lleva el guardia en alguna parte.
     *
     * No basta con mirar la línea siguiente al `->numeric()`: el guardia
     * también se escribe al final de la cadena, y dar por desprotegido lo que
     * sí lo está termina en un guardia duplicado. Ya pasó.
     *
     * La cadena va desde su `::make(` hasta el del componente siguiente.
     *
     * @param  list<string>  $lineas
     */
    private function cadenaProtegida(array $lineas, int $numerico): bool
    {
        if (str_contains($lineas[$numerico], self::GUARDIA)) {
            return true;
        }

        // Hacia abajo, hasta donde empieza el componente siguiente.
        for ($i = $numerico + 1; $i < count($lineas); $i++) {
            if (str_contains($lineas[$i], '::make(')) {
                break;
            }
            if (str_contains($lineas[$i], self::GUARDIA)) {
                return true;
            }
        }

        // Y hacia arriba, hasta su propio `::make(`.
        for ($i = $numerico - 1; $i >= 0; $i--) {
            if (str_contains($lineas[$i], self::GUARDIA)) {
                return true;
            }
            if (str_contains($lineas[$i], '::make(')) {
                break;
            }
        }

        return false;
    }

    /**
     * De qué componente es una llamada encadenada.
     *
     * El `::make(` más cercano hacia arriba es el suyo, también dentro de un
     * formulario anidado: en `Grid::make(2)->schema([ TextInput::make('x')`
     * lo más cercano a la línea del `->numeric()` sigue siendo el TextInput.
     *
     * @param  list<string>  $lineas
     */
    private function componenteDe(array $lineas, int $desde): ?string
    {
        for ($i = $desde; $i >= 0; $i--) {
            if (preg_match('/([A-Za-z_][A-Za-z0-9_]*)::make\(/', $lineas[$i], $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function archivosDe(string $directorio): array
    {
        $rutas = [];

        $iterador = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directorio),
        );

        foreach ($iterador as $archivo) {
            if ($archivo->isFile() && $archivo->getExtension() === 'php') {
                $rutas[] = $archivo->getPathname();
            }
        }

        sort($rutas);

        return $rutas;
    }
}
