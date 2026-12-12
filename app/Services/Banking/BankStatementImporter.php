<?php

namespace App\Services\Banking;

use App\Models\Account;
use App\Models\Banking\BankStatement;
use App\Models\Banking\BankStatementFormat;
use App\Models\Banking\BankStatementLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;

/**
 * Lee el archivo del extracto y lo convierte en movimientos.
 *
 * ---------------------------------------------------------------------
 * POR QUÉ HAY UN MAPEO DE COLUMNAS Y NO SE ADIVINA
 * ---------------------------------------------------------------------
 *
 * Cada banco colombiano exporta a su manera: distinto orden de columnas,
 * distintas cabeceras, unos con débito y crédito separados y otros con un
 * solo valor con signo, y filas de membrete antes de la tabla. Adivinarlo
 * acierta casi siempre, y «casi siempre» en conciliación bancaria significa
 * que un día los movimientos entran invertidos y nadie lo nota hasta que no
 * cuadra.
 *
 * Así que se le pregunta una vez por cuenta y se recuerda. A partir de ahí
 * las cargas son de un clic.
 *
 * ---------------------------------------------------------------------
 * LAS DOS TRAMPAS DE LOS NÚMEROS Y LAS FECHAS COLOMBIANAS
 * ---------------------------------------------------------------------
 *
 * **Los montos vienen como «1.234.567,89»**: punto de miles y coma decimal.
 * Un `(float)` de PHP sobre esa cadena devuelve 1 —se para en el primer
 * punto— y el movimiento entra por un peso. Hay que normalizarlo.
 *
 * **Las fechas 03/04/2026 son ambiguas**: dd/mm o mm/dd no se distinguen
 * solas, y equivocarse mueve el movimiento tres semanas de sitio, fuera de
 * la ventana de cruce. Por eso el formato es parte del mapeo y no se
 * deduce.
 */
class BankStatementImporter
{
    /**
     * @param  string  $ruta  Archivo .xlsx o .csv ya subido
     * @return array{extracto: BankStatement, leidas: int, descartadas: int}
     */
    public function importar(
        Account $cuenta,
        string $ruta,
        BankStatementFormat $formato,
        ?string $nombreArchivo = null,
        ?float $saldoFinal = null,
    ): array {
        if (! $formato->estaCompleto()) {
            throw new RuntimeException(
                'Falta decir qué columna es la fecha y cuál el valor. Sin eso no se puede leer el archivo.'
            );
        }

        $filas = $this->leerFilas($ruta);
        $movimientos = [];
        $descartadas = 0;

        foreach ($filas as $numero => $fila) {
            // Las filas de membrete y la de cabecera se saltan por posición,
            // no por su contenido: un extracto puede traer un movimiento cuya
            // descripción sea «Fecha» y se perdería.
            if ($numero < $formato->header_row) {
                continue;
            }

            $fecha = $this->fecha($this->celda($fila, $formato->date_column), $formato->date_format);
            $monto = $this->montoDe($fila, $formato);

            if (! $fecha || $monto === null || abs($monto) < 0.005) {
                // Filas de totales, separadores y renglones en blanco: un
                // extracto trae varios y no son movimientos.
                $descartadas++;

                continue;
            }

            $movimientos[] = [
                'date' => $fecha,
                'description' => $this->texto($this->celda($fila, $formato->description_column), 255),
                'reference' => $this->texto($this->celda($fila, $formato->reference_column), 100),
                'amount' => $monto,
                'balance' => $this->numero($this->celda($fila, $formato->balance_column)),
                'raw' => array_slice($fila, 0, 20),
            ];
        }

        if ($movimientos === []) {
            throw new RuntimeException(
                'No se encontró ningún movimiento. Revisa desde qué fila empiezan los datos '
                .'y qué columnas son la fecha y el valor.'
            );
        }

        $fechas = array_column($movimientos, 'date');
        sort($fechas);

        return DB::transaction(function () use ($cuenta, $movimientos, $fechas, $nombreArchivo, $saldoFinal, $descartadas) {
            $extracto = BankStatement::create([
                'company_id' => $cuenta->company_id,
                'account_id' => $cuenta->id,
                'file_name' => $nombreArchivo,
                'period_from' => $fechas[0],
                'period_to' => end($fechas),
                'closing_balance' => $saldoFinal,
                'lines_count' => count($movimientos),
                'uploaded_by_user_id' => Auth::id(),
            ]);

            foreach ($movimientos as $m) {
                $extracto->lines()->create(array_merge($m, [
                    'company_id' => $cuenta->company_id,
                    'status' => BankStatementLine::STATUS_PENDIENTE,
                ]));
            }

            return ['extracto' => $extracto->fresh('lines'), 'leidas' => count($movimientos), 'descartadas' => $descartadas];
        });
    }

    /**
     * Las primeras filas del archivo, para que el usuario vea qué es cada
     * columna mientras arma el mapeo.
     *
     * @return array<int, array<int, string>>
     */
    public function vistaPrevia(string $ruta, int $filas = 12): array
    {
        return array_slice($this->leerFilas($ruta, $filas), 0, $filas, true);
    }

    /* ------------------------------------------------------------------ */

    /** @return array<int, array<int, string>> indexado desde 1, como en Excel */
    protected function leerFilas(string $ruta, ?int $tope = null): array
    {
        $extension = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));

        $lector = match ($extension) {
            'csv', 'txt' => new CsvReader,
            'xlsx' => new XlsxReader,
            default => throw new RuntimeException(
                'Solo se pueden leer archivos .xlsx y .csv. Si el banco entrega PDF, '
                .'hay que exportarlo a Excel primero.'
            ),
        };

        $filas = [];

        try {
            $lector->open($ruta);

            foreach ($lector->getSheetIterator() as $hoja) {
                $n = 0;

                foreach ($hoja->getRowIterator() as $fila) {
                    $n++;
                    $filas[$n] = array_map(
                        fn ($celda) => is_scalar($celda) || $celda === null
                            ? trim((string) $celda)
                            : ($celda instanceof \DateTimeInterface ? $celda->format('Y-m-d') : ''),
                        $fila->toArray(),
                    );

                    if ($tope !== null && $n >= $tope) {
                        break;
                    }
                }

                // Solo la primera hoja: los extractos traen a veces hojas de
                // resumen detrás, y mezclarlas duplicaría movimientos.
                break;
            }
        } finally {
            $lector->close();
        }

        return $filas;
    }

    /** @param  array<int, string>  $fila */
    protected function celda(array $fila, ?int $columna): ?string
    {
        if ($columna === null) {
            return null;
        }

        // Las columnas se piden en base 1 porque es como las ve el usuario
        // en Excel; el array viene en base 0.
        return $fila[$columna - 1] ?? null;
    }

    /** @param  array<int, string>  $fila */
    protected function montoDe(array $fila, BankStatementFormat $formato): ?float
    {
        if ($formato->usaDebitoYCredito()) {
            $debe = $this->numero($this->celda($fila, $formato->debit_column)) ?? 0.0;
            $haber = $this->numero($this->celda($fila, $formato->credit_column)) ?? 0.0;

            // En el extracto de un banco, la columna «débito» es lo que SALE
            // de la cuenta del cliente: el banco lo mira desde su lado, donde
            // el depósito del cliente es un pasivo suyo. Normalizado al
            // nuestro: lo que sale es negativo.
            $monto = $haber - $debe;

            return abs($monto) < 0.005 ? null : round($monto, 2);
        }

        return $this->numero($this->celda($fila, $formato->amount_column));
    }

    /**
     * Un número colombiano: «1.234.567,89».
     *
     * `(float) '1.234.567,89'` devuelve 1 —se para en el primer punto— así
     * que el movimiento entraría por un peso en vez de por un millón.
     * También admite el formato anglosajón por si el banco exporta así.
     */
    protected function numero(?string $valor): ?float
    {
        if ($valor === null) {
            return null;
        }

        $limpio = trim(str_replace(['$', ' ', "\u{A0}"], '', $valor));

        if ($limpio === '' || $limpio === '-') {
            return null;
        }

        // Los paréntesis son negativos en los extractos contables.
        $negativo = str_starts_with($limpio, '(') && str_ends_with($limpio, ')');
        $limpio = trim($limpio, '()');

        $ultimaComa = strrpos($limpio, ',');
        $ultimoPunto = strrpos($limpio, '.');

        if ($ultimaComa !== false && ($ultimoPunto === false || $ultimaComa > $ultimoPunto)) {
            // Coma decimal: los puntos son de miles.
            $limpio = str_replace('.', '', $limpio);
            $limpio = str_replace(',', '.', $limpio);
        } else {
            // Punto decimal: las comas son de miles.
            $limpio = str_replace(',', '', $limpio);
        }

        if (! is_numeric($limpio)) {
            return null;
        }

        $numero = (float) $limpio;

        return round($negativo ? -$numero : $numero, 2);
    }

    protected function fecha(?string $valor, string $formato): ?string
    {
        if (! $valor) {
            return null;
        }

        $valor = trim($valor);

        // Si la celda ya venía como fecha de Excel, llega normalizada.
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $valor)) {
            return substr($valor, 0, 10);
        }

        try {
            $fecha = Carbon::createFromFormat($formato, $valor);

            return $fecha ? $fecha->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    protected function texto(?string $valor, int $max): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim($valor);

        return $texto === '' ? null : mb_substr($texto, 0, $max);
    }
}
