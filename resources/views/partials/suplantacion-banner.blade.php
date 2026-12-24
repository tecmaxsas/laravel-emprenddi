{{--
    Barra de sesión de soporte.

    Se pinta solo cuando un superadministrador entró como un usuario de una
    empresa. Es deliberadamente imposible de ignorar —ocupa el ancho completo,
    en rojo, encima de todo— porque el riesgo real de esta funcionalidad no es
    técnico: es que alguien olvide que está dentro de la cuenta de un cliente y
    opere creyendo que está en la suya.
--}}
@php
    $suplantacion = app(\App\Services\Support\Suplantacion::class);
    $actor = $suplantacion->actor();
    $usuario = auth()->user();
@endphp

@if ($actor && $usuario)
    <div style="position:sticky; top:0; z-index:9999; display:flex; gap:12px; align-items:center;
                justify-content:space-between; flex-wrap:wrap;
                background:#9f1239; color:#fff; padding:7px 16px;
                font-size:13px; line-height:1.4; box-shadow:0 1px 6px rgba(0,0,0,.25);">
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
            <span style="font-size:15px;">🛟</span>
            <span>
                <b>Sesión de soporte.</b>
                Estás dentro como <b>{{ $usuario->fullName() }}</b>
                <span style="opacity:.85;">({{ $usuario->email }})</span>
                @if ($usuario->company)
                    de <b>{{ $usuario->company->name }}</b>
                @endif
                · abierta por {{ $actor->fullName() }}
                @if ($desde = $suplantacion->desde())
                    {{ $desde->diffForHumans() }}
                @endif
            </span>
        </div>

        <form method="POST" action="{{ route('soporte.volver') }}" style="margin:0;">
            @csrf
            <button type="submit"
                    style="background:#fff; color:#9f1239; border:0; border-radius:6px;
                           padding:5px 12px; font-size:12.5px; font-weight:800; cursor:pointer;
                           white-space:nowrap;">
                ← Volver al SuperAdmin
            </button>
        </form>
    </div>
@endif
