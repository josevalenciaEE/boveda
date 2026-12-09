{{-- Tabla de ranking: $titulo, $filas (clave => valor), $dinero (bool), $sufijo (opcional) --}}
<section class="card">
    <h3>{{ $titulo }}</h3>
    <table class="mp-rank">
        <tbody>
        @forelse ($filas as $clave => $valor)
            <tr>
                <td>{{ \Illuminate\Support\Str::limit($clave, 60) }}</td>
                <td class="num">{{ ($dinero ?? false) ? '$'.number_format($valor, 0, ',', '.') : $valor.($sufijo ?? '') }}</td>
            </tr>
        @empty
            <tr><td class="muted">Sin datos</td></tr>
        @endforelse
        </tbody>
    </table>
</section>
