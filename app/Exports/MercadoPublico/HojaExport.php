<?php

namespace App\Exports\MercadoPublico;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Hoja genérica (título, encabezados y filas) para el análisis de varias hojas. */
class HojaExport implements Export, FromArray, WithHeadings, WithTitle
{
    public function __construct(
        protected string $titulo,
        protected array $encabezados,
        protected array $filas
    ) {}

    public function array(): array
    {
        return $this->filas;
    }

    public function headings(): array
    {
        return $this->encabezados;
    }

    public function title(): string
    {
        return $this->titulo;
    }
}
