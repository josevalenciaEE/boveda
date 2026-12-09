<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
@include('mercado.pdf._estilos', ['tamano' => 10])
</head>
<body>
<h1>{{ config('empresa.nombre') }} — Mercado Público: análisis de demanda pública</h1>
<div class="subtitle">
    Filtros:
    @foreach ($filtros as $k => $v)
        {{ str_replace('_', ' ', $k) }}: «{{ $v }}»@if (! $loop->last), @endif
    @endforeach
    &nbsp;·&nbsp; Generado el {{ now(config('mercado_publico.zona_horaria'))->format('d/m/Y H:i') }}
</div>

<h2>Básicas</h2>
<div class="stats">
    <div class="stat-box"><div class="stat-num">{{ $resultado['basicas']['total_procesos'] }}</div>Total procesos</div>
    <div class="stat-box"><div class="stat-num">{{ $resultado['basicas']['abiertos'] }}</div>Abiertos</div>
    <div class="stat-box"><div class="stat-num">{{ $resultado['basicas']['cerrados'] }}</div>Cerrados</div>
    <div class="stat-box"><div class="stat-num">{{ $resultado['basicas']['adjudicados'] }}</div>Adjudicados</div>
</div>
<div class="stats">
    <div class="stat-box"><div class="stat-num">${{ number_format($resultado['basicas']['monto_total'],0,',','.') }}</div>Monto total</div>
    <div class="stat-box"><div class="stat-num">${{ number_format($resultado['basicas']['precio_min'] ?? 0,0,',','.') }}</div>Precio mín.</div>
    <div class="stat-box"><div class="stat-num">${{ number_format($resultado['basicas']['precio_max'] ?? 0,0,',','.') }}</div>Precio máx.</div>
    <div class="stat-box"><div class="stat-num">${{ number_format($resultado['basicas']['precio_mediana'] ?? 0,0,',','.') }}</div>Mediana</div>
</div>

<h2>Territoriales</h2>
<div class="row-half">
    <div class="col-half">
        <strong>Regiones por cantidad de procesos</strong>
        <table><thead><tr><th>Región</th><th>Total</th></tr></thead><tbody>
        @forelse($resultado['territoriales']['regiones_por_conteo'] as $region => $total)
        <tr><td>{{ $region }}</td><td class="n">{{ $total }}</td></tr>
        @empty
        <tr><td colspan="2">Sin datos</td></tr>
        @endforelse
        </tbody></table>
    </div>
    <div class="col-half">
        <strong>Regiones por monto adjudicado</strong>
        <table><thead><tr><th>Región</th><th>Monto</th></tr></thead><tbody>
        @forelse($resultado['territoriales']['regiones_por_monto'] as $region => $monto)
        <tr><td>{{ $region }}</td><td class="n">${{ number_format($monto,0,',','.') }}</td></tr>
        @empty
        <tr><td colspan="2">Sin datos</td></tr>
        @endforelse
        </tbody></table>
    </div>
</div>
<div class="row-half">
    <div class="col-half">
        <strong>Comunas que más compran</strong>
        <table><thead><tr><th>Comuna</th><th>Total</th></tr></thead><tbody>
        @forelse($resultado['territoriales']['comunas_por_conteo'] as $comuna => $total)
        <tr><td>{{ $comuna }}</td><td class="n">{{ $total }}</td></tr>
        @empty
        <tr><td colspan="2">Sin datos</td></tr>
        @endforelse
        </tbody></table>
    </div>
    <div class="col-half">
        <strong>Regiones con mayor recurrencia</strong>
        <table><thead><tr><th>Región</th><th>Meses</th></tr></thead><tbody>
        @forelse($resultado['territoriales']['regiones_recurrencia'] as $region => $meses)
        <tr><td>{{ $region }}</td><td class="n">{{ $meses }}</td></tr>
        @empty
        <tr><td colspan="2">Sin datos</td></tr>
        @endforelse
        </tbody></table>
    </div>
</div>

<h2>Compradores</h2>
<div class="row-half">
    <div class="col-half">
        <strong>Instituciones por frecuencia</strong>
        <table><thead><tr><th>Institución</th><th>Total</th></tr></thead><tbody>
        @forelse($resultado['compradores']['instituciones_por_frecuencia'] as $org => $total)
        <tr><td>{{ \Illuminate\Support\Str::limit($org,40) }}</td><td class="n">{{ $total }}</td></tr>
        @empty
        <tr><td colspan="2">Sin datos</td></tr>
        @endforelse
        </tbody></table>
    </div>
    <div class="col-half">
        <strong>Instituciones por monto</strong>
        <table><thead><tr><th>Institución</th><th>Monto</th></tr></thead><tbody>
        @forelse($resultado['compradores']['instituciones_por_monto'] as $org => $monto)
        <tr><td>{{ \Illuminate\Support\Str::limit($org,40) }}</td><td class="n">${{ number_format($monto,0,',','.') }}</td></tr>
        @empty
        <tr><td colspan="2">Sin datos</td></tr>
        @endforelse
        </tbody></table>
    </div>
</div>
<strong>Por tipo de institución</strong>
<table><thead><tr><th>Tipo</th><th>Total</th></tr></thead><tbody>
@forelse($resultado['compradores']['por_tipo'] as $tipo => $total)
<tr><td>{{ $tipo }}</td><td class="n">{{ $total }}</td></tr>
@empty
<tr><td colspan="2">Sin datos</td></tr>
@endforelse
</tbody></table>

<h2>Competitivas</h2>
<div class="row-half">
    <div class="col-half">
        <strong>Proveedores por adjudicaciones</strong>
        <table><thead><tr><th>Proveedor</th><th>Total</th></tr></thead><tbody>
        @forelse($resultado['competitivas']['proveedores_por_adjudicaciones'] as $prov => $total)
        <tr><td>{{ \Illuminate\Support\Str::limit($prov,38) }}</td><td class="n">{{ $total }}</td></tr>
        @empty
        <tr><td colspan="2">Sin datos</td></tr>
        @endforelse
        </tbody></table>
    </div>
    <div class="col-half">
        <strong>Proveedores por monto adjudicado</strong>
        <table><thead><tr><th>Proveedor</th><th>Monto</th></tr></thead><tbody>
        @forelse($resultado['competitivas']['proveedores_por_monto'] as $prov => $monto)
        <tr><td>{{ \Illuminate\Support\Str::limit($prov,38) }}</td><td class="n">${{ number_format($monto,0,',','.') }}</td></tr>
        @empty
        <tr><td colspan="2">Sin datos</td></tr>
        @endforelse
        </tbody></table>
    </div>
</div>

@if($resultado['competitivas']['proveedores_dominantes']->isNotEmpty())
<strong>Proveedores dominantes (20%+ del monto total)</strong>
<table><thead><tr><th>Proveedor</th><th>Monto</th></tr></thead><tbody>
@foreach($resultado['competitivas']['proveedores_dominantes'] as $prov => $monto)
<tr><td>{{ $prov }}</td><td class="n">${{ number_format($monto,0,',','.') }}</td></tr>
@endforeach
</tbody></table>
@endif

<div class="footer">Fuente: Dirección ChileCompra (Mercado Público) · Generado por {{ config('empresa.nombre') }} el {{ now(config('mercado_publico.zona_horaria'))->format('d/m/Y H:i') }}</div>
</body>
</html>
