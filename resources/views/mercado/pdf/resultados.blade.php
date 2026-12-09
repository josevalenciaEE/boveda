<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
@include('mercado.pdf._estilos', ['tamano' => 11])
</head>
<body>
<h1>{{ config('empresa.nombre') }} — Mercado Público</h1>
<div class="subtitle">Búsqueda: «{{ $q }}»{{ $region ? ' — '.$region : '' }} · Licitaciones abiertas · Generado el {{ now(config('mercado_publico.zona_horaria'))->format('d/m/Y H:i') }}</div>

@if ($estadisticas['count'] > 0)
<div class="stats">
    <div class="stat-box"><div class="stat-num">{{ $estadisticas['count'] }}</div>Compras registradas</div>
    <div class="stat-box"><div class="stat-num">${{ number_format($estadisticas['min'], 0, ',', '.') }}</div>Precio mínimo</div>
    <div class="stat-box"><div class="stat-num">${{ number_format($estadisticas['max'], 0, ',', '.') }}</div>Precio máximo</div>
    <div class="stat-box"><div class="stat-num">${{ number_format($estadisticas['promedio'], 0, ',', '.') }}</div>Precio promedio</div>
</div>
@endif

<table>
<thead><tr><th>Licitación</th><th>Organismo</th><th>Región</th><th>Estado</th><th>Cierre</th></tr></thead>
<tbody>
@forelse ($resultados as $lic)
<tr>
    <td>{{ $lic->nombre }}<br><small>{{ $lic->codigo_externo }}</small></td>
    <td>{{ $lic->organismo_nombre }}</td>
    <td>{{ $lic->region }}</td>
    <td>{{ $lic->estado }}</td>
    <td>{{ $lic->fechaLocal('fecha_cierre') }}</td>
</tr>
@empty
<tr><td colspan="5">Sin resultados</td></tr>
@endforelse
</tbody>
</table>

<div class="footer">Fuente: Dirección ChileCompra (Mercado Público) · Generado por {{ config('empresa.nombre') }}</div>
</body>
</html>
