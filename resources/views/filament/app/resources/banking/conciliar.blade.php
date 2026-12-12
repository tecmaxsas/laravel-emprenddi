{{-- El cuadre arriba, los movimientos abajo.

     Las dos cifras de abajo son la salida de verdad de una conciliación:
     lo que el banco tiene y los libros no (una comisión sin registrar) y
     lo que los libros tienen y el banco no (un cheque sin cobrar). El saldo
     por sí solo no dice qué hay que hacer; esas dos sí. --}}
@php
    $c = $this->cuadre;
    $fmt = fn ($n) => '$ '.number_format((float) $n, 2, ',', '.');
    $cuadra = abs($c['diferencia']) < 0.01;
@endphp

<x-filament-panels::page>
    <div class="cb-cuadre">
        <div class="cb-caja">
            <span class="cb-rotulo">Saldo según el banco</span>
            <span class="cb-cifra">{{ $fmt($c['saldo_extracto']) }}</span>
        </div>
        <div class="cb-caja">
            <span class="cb-rotulo">Saldo en libros</span>
            <span class="cb-cifra">{{ $fmt($c['saldo_libros']) }}</span>
        </div>
        <div class="cb-caja {{ $cuadra ? 'cb-ok' : 'cb-mal' }}">
            <span class="cb-rotulo">Diferencia</span>
            <span class="cb-cifra">{{ $fmt($c['diferencia']) }}</span>
            <span class="cb-nota">{{ $cuadra ? 'Cuadra' : 'Hay que explicarla con lo de abajo' }}</span>
        </div>
    </div>

    <div class="cb-partidas">
        <div class="cb-partida">
            <div class="cb-partida-titulo">En el banco y no en los libros</div>
            <div class="cb-partida-cifra">{{ $fmt($c['banco_sin_libros']['valor']) }}</div>
            <div class="cb-partida-nota">
                {{ $c['banco_sin_libros']['cantidad'] }} movimiento(s) sin cruzar.
                Suelen ser comisiones, intereses o el 4x1000 que nadie registró:
                se contabilizan desde la tabla de abajo.
            </div>
        </div>
        <div class="cb-partida">
            <div class="cb-partida-titulo">En los libros y no en el banco</div>
            <div class="cb-partida-cifra">{{ $fmt($c['libros_sin_banco']['valor']) }}</div>
            <div class="cb-partida-nota">
                {{ $c['libros_sin_banco']['cantidad'] }} movimiento(s) contables sin conciliar
                hasta la fecha del extracto. Suelen ser cheques girados que el banco
                todavía no ha cobrado.
            </div>
        </div>
    </div>

    {{ $this->table }}

    <style>
        .cb-cuadre { display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:10px; margin-bottom:10px; }
        .cb-caja { background-color:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; display:flex; flex-direction:column; gap:2px; }
        .cb-rotulo { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#64748b; font-weight:700; }
        .cb-cifra { font-size:21px; font-weight:900; color:#0f172a; font-variant-numeric:tabular-nums; }
        .cb-nota { font-size:11px; color:#64748b; }
        .cb-ok { background-color:#f0fdf4; border-color:#86efac; }
        .cb-ok .cb-cifra { color:#15803d; }
        .cb-mal { background-color:#fef2f2; border-color:#fca5a5; }
        .cb-mal .cb-cifra { color:#b91c1c; }

        .cb-partidas { display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:10px; margin-bottom:14px; }
        .cb-partida { background-color:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; }
        .cb-partida-titulo { font-size:12px; font-weight:800; color:#0f172a; margin-bottom:2px; }
        .cb-partida-cifra { font-size:18px; font-weight:900; color:#b45309; font-variant-numeric:tabular-nums; }
        .cb-partida-nota { font-size:11.5px; color:#64748b; line-height:1.5; margin-top:3px; }

        /* Modo oscuro: sin esto el tema pone texto claro sobre estas
           tarjetas blancas y no se lee nada. */
        :is(.dark) .cb-caja,
        :is(.dark) .cb-partida { background-color:#1f2937; border-color:#374151; }
        :is(.dark) .cb-cifra,
        :is(.dark) .cb-partida-titulo { color:#f1f5f9; }
        :is(.dark) .cb-ok { background-color:#052e16; border-color:#166534; }
        :is(.dark) .cb-mal { background-color:#450a0a; border-color:#991b1b; }
    </style>
</x-filament-panels::page>
