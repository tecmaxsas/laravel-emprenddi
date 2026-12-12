{{-- El detalle que entregó la DIAN, renglón por renglón.

     El costo unitario que se muestra es el DERIVADO (base ÷ cantidad), no
     el «Precio Unitario» del documento: ese campo no cuadra con el total en
     buena parte de las facturas reales, y enseñarlo aquí haría dudar del
     número bueno. --}}
@php
    $fmt = fn ($n) => '$ '.number_format((float) $n, 2, ',', '.');
    $cant = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, ',', '.'), '0'), ',');
    $sumaBases = collect($lineas)->sum('base');
@endphp

<div class="dd-wrap">
    @unless ($cuadra)
        <div class="dd-alerta">
            <strong>Las líneas no suman el subtotal de la cabecera.</strong>
            La DIAN reporta {{ $fmt($documento->subtotal) }} y los renglones suman {{ $fmt($sumaBases) }}.
            Causarlo así metería en la contabilidad un total que no es el de la factura: revísalo primero.
        </div>
    @endunless

    <div class="dd-cabecera">
        <div><span>Proveedor</span><strong>{{ $documento->supplier_name ?: '—' }}</strong></div>
        <div><span>NIT</span><strong>{{ $documento->supplier_document ?: '—' }}</strong></div>
        <div><span>Factura</span><strong>{{ $documento->folio ?: '—' }}</strong></div>
        <div><span>Fecha</span><strong>{{ $documento->issue_date?->format('Y-m-d') ?: '—' }}</strong></div>
        <div><span>Base</span><strong>{{ $fmt($documento->subtotal) }}</strong></div>
        <div><span>IVA</span><strong>{{ $fmt($documento->tax_total) }}</strong></div>
        <div><span>Total</span><strong>{{ $fmt($documento->total) }}</strong></div>
    </div>

    @if (empty($lineas))
        <div class="dd-vacio">La DIAN no entregó renglones utilizables para este documento.</div>
    @else
        <table class="dd-tabla">
            <thead>
                <tr>
                    <th>Código</th>
                    <th>Descripción</th>
                    <th class="dd-r">Cantidad</th>
                    <th class="dd-r">Costo unitario</th>
                    <th class="dd-r">Base</th>
                    <th class="dd-r">IVA</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lineas as $l)
                    <tr>
                        <td class="dd-mono">{{ $l['codigo'] ?: '—' }}</td>
                        <td>{{ $l['descripcion'] }}</td>
                        <td class="dd-r">{{ $cant($l['cantidad']) }}</td>
                        <td class="dd-r">{{ $fmt($l['costo_unitario']) }}</td>
                        <td class="dd-r dd-b">{{ $fmt($l['base']) }}</td>
                        <td class="dd-r">{{ $fmt($l['iva']) }} <span class="dd-small">({{ $l['tasa_iva'] }}%)</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <p class="dd-nota">
            El costo unitario se calcula dividiendo la base gravable del renglón entre la cantidad.
            No se toma del campo «Precio Unitario» del documento porque en las facturas reales no
            siempre cuadra con el total.
        </p>
    @endif

    <style>
        .dd-wrap { font-size: 13px; }
        .dd-alerta { background-color:#fef2f2; border:1px solid #fca5a5; color:#7f1d1d; border-radius:8px; padding:10px 12px; margin-bottom:12px; line-height:1.5; }
        .dd-cabecera { display:grid; grid-template-columns:repeat(auto-fit, minmax(130px, 1fr)); gap:8px; margin-bottom:12px; }
        .dd-cabecera div { background-color:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:7px 10px; display:flex; flex-direction:column; }
        .dd-cabecera span { font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#64748b; font-weight:700; }
        .dd-cabecera strong { color:#0f172a; font-size:13px; }
        .dd-tabla { width:100%; border-collapse:collapse; }
        .dd-tabla th { text-align:left; padding:6px 8px; font-size:11px; text-transform:uppercase; color:#64748b; border-bottom:1px solid #e2e8f0; }
        .dd-tabla td { padding:6px 8px; border-bottom:1px solid #f1f5f9; color:#0f172a; }
        .dd-r { text-align:right; }
        .dd-b { font-weight:700; }
        .dd-mono { font-family:ui-monospace, monospace; }
        .dd-small { font-size:11px; color:#64748b; }
        .dd-nota { font-size:11.5px; color:#64748b; margin-top:10px; line-height:1.5; }
        .dd-vacio { padding:20px; text-align:center; color:#64748b; border:1px dashed #cbd5e1; border-radius:8px; }

        :is(.dark) .dd-cabecera div { background-color:#1f2937; border-color:#374151; }
        :is(.dark) .dd-cabecera strong,
        :is(.dark) .dd-tabla td { color:#f1f5f9; }
        :is(.dark) .dd-tabla td { border-color:#374151; }
    </style>
</div>
