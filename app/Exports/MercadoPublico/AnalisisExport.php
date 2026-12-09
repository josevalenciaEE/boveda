<?php

namespace App\Exports\MercadoPublico;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Búsqueda avanzada: Resumen, Licitaciones, Territorial, Compradores y Competitivas. */
class AnalisisExport implements Export, WithMultipleSheets
{
    public function __construct(protected array $resultado, protected array $filtros) {}

    public function sheets(): array
    {
        $b = $this->resultado['basicas'];
        $resumenFilas = [
            ['Total de procesos', $b['total_procesos']],
            ['Abiertos', $b['abiertos']],
            ['Cerrados', $b['cerrados']],
            ['Adjudicados', $b['adjudicados']],
            ['Monto total asociado', $b['monto_total']],
            ['Precio mínimo', $b['precio_min']],
            ['Precio máximo', $b['precio_max']],
            ['Precio promedio', $b['precio_promedio']],
            ['Mediana del precio', $b['precio_mediana']],
        ];

        $f = fn ($l, $c) => $l->{$c} ? $l->fechaLocal($c) : null;
        $licitacionesFilas = $this->resultado['licitaciones']->map(fn ($l) => [
            $l->codigo_externo,
            $l->nombre,
            $l->organismo_nombre,
            $l->tipo_comprador,
            $l->region,
            $l->comuna,
            $l->estado,
            $f($l, 'fecha_publicacion'),
            $f($l, 'fecha_cierre'),
            $f($l, 'fecha_adjudicacion'),
        ])->toArray();

        $territorialFilas = array_merge(
            [['-- Por cantidad de procesos --', '']],
            $this->aFilas($this->resultado['territoriales']['regiones_por_conteo']),
            [['-- Por monto adjudicado --', '']],
            $this->aFilas($this->resultado['territoriales']['regiones_por_monto']),
            [['-- Comunas por cantidad --', '']],
            $this->aFilas($this->resultado['territoriales']['comunas_por_conteo']),
            [['-- Recurrencia (meses distintos con compras) --', '']],
            $this->aFilas($this->resultado['territoriales']['regiones_recurrencia'])
        );

        $compradoresFilas = array_merge(
            [['-- Por frecuencia --', '']],
            $this->aFilas($this->resultado['compradores']['instituciones_por_frecuencia']),
            [['-- Por monto --', '']],
            $this->aFilas($this->resultado['compradores']['instituciones_por_monto']),
            [['-- Por tipo de institución --', '']],
            $this->aFilas($this->resultado['compradores']['por_tipo'])
        );

        $competitivasFilas = array_merge(
            [['-- Por adjudicaciones --', '']],
            $this->aFilas($this->resultado['competitivas']['proveedores_por_adjudicaciones']),
            [['-- Por monto adjudicado --', '']],
            $this->aFilas($this->resultado['competitivas']['proveedores_por_monto']),
            [['-- Proveedores dominantes (20%+ del monto) --', '']],
            $this->aFilas($this->resultado['competitivas']['proveedores_dominantes'])
        );

        return [
            'Resumen' => new HojaExport('Resumen', ['Indicador', 'Valor'], $resumenFilas),
            'Licitaciones' => new HojaExport('Licitaciones', ['Código', 'Nombre', 'Organismo', 'Tipo Comprador', 'Región', 'Comuna', 'Estado', 'Fecha Publicación', 'Fecha Cierre', 'Fecha Adjudicación'], $licitacionesFilas),
            'Territorial' => new HojaExport('Territorial', ['Región / Comuna', 'Valor'], $territorialFilas),
            'Compradores' => new HojaExport('Compradores', ['Institución / Tipo', 'Valor'], $compradoresFilas),
            'Competitivas' => new HojaExport('Competitivas', ['Proveedor', 'Valor'], $competitivasFilas),
        ];
    }

    private function aFilas($coleccion): array
    {
        return collect($coleccion)->map(fn ($valor, $clave) => [$clave, $valor])->values()->toArray();
    }
}
