<?php

namespace App\Exports\MercadoPublico;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/** Búsqueda simple: una fila por ítem (o por licitación si no tiene ítems). */
class ResultadosExport implements Export, FromCollection, WithHeadings, WithMapping
{
    public function __construct(protected $licitaciones) {}

    public function collection(): Collection
    {
        $filas = collect();
        foreach ($this->licitaciones as $lic) {
            if ($lic->items->isEmpty()) {
                $filas->push((object) ['licitacion' => $lic, 'item' => null]);
            } else {
                foreach ($lic->items as $item) {
                    $filas->push((object) ['licitacion' => $lic, 'item' => $item]);
                }
            }
        }

        return $filas;
    }

    public function headings(): array
    {
        return [
            'Licitación', 'Código Externo', 'Organismo', 'Región', 'Comuna', 'Estado',
            'Fecha Publicación', 'Fecha Cierre', 'Producto', 'Categoría', 'Cantidad',
            'Precio Unitario', 'Proveedor Adjudicado',
        ];
    }

    public function map($fila): array
    {
        $lic = $fila->licitacion;
        $item = $fila->item;

        return [
            $lic->nombre,
            $lic->codigo_externo,
            $lic->organismo_nombre,
            $lic->region,
            $lic->comuna,
            $lic->estado,
            $lic->fecha_publicacion ? $lic->fechaLocal('fecha_publicacion') : null,
            $lic->fecha_cierre ? $lic->fechaLocal('fecha_cierre') : null,
            $item->nombre_producto ?? '',
            $item->categoria ?? '',
            $item->cantidad ?? '',
            $item->monto_unitario ?? '',
            $item->proveedor_nombre ?? '',
        ];
    }
}
