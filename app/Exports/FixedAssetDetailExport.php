<?php

namespace App\Exports;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class FixedAssetDetailExport implements FromCollection, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $filters
     */
    public function __construct(
        private Collection $rows,
        private array $filters,
    ) {}

    public function title(): string
    {
        return 'Activos fijos detallado';
    }

    public function collection(): Collection
    {
        return $this->rows->map(fn (array $row) => [
            $row['punto_venta'],
            $row['cod_inventario'],
            $row['ruc_proveedor'],
            $row['razon_social'],
            $row['factura'],
            $row['fecha_adquisicion'],
            $row['tipo_bien'],
            $row['descripcion'],
            $row['modelo_marca_serie'],
            $row['estado_bien'],
            $row['condicion_bien'],
            $row['almacen_bien'],
            $this->money($row['activo_adquisicion']),
            $this->money($row['activo_neto']),
            $this->money($row['depreciacion_inicio_mes']),
            $this->money($row['depreciacion_mes']),
            $this->money($row['depreciacion_acumulada']),
        ]);
    }

    public function headings(): array
    {
        $startLabel = Carbon::parse((string) $this->filters['period_start_date'])->format('d.m.Y');
        $endLabel = Carbon::parse((string) $this->filters['period_end_date'])->format('d.m.Y');
        $periodDepLabel = ! empty($this->filters['is_range'])
            ? '(D) Depreciacion del Periodo'
            : '(D) Depreciacion del Mes';

        return [
            'Punto de Venta',
            'Cod Inventario',
            'Ruc Proveedor',
            'Razon Social',
            'Factura',
            'Fecha Adquisicion',
            'Tipo Bien',
            'Descripcion del Producto',
            'Modelo - Marca - Serie',
            'Estado Bien',
            'Condicion Bien',
            'Almacen Bien',
            '(A) Activo Adquisicion',
            '(B) Activo Neto',
            "C=A-B Depreciacion al {$startLabel}",
            $periodDepLabel,
            "E=C+D Depreciacion Acumulado {$endLabel}",
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 22,
            'B' => 20,
            'C' => 16,
            'D' => 28,
            'E' => 18,
            'F' => 16,
            'G' => 28,
            'H' => 32,
            'I' => 36,
            'J' => 16,
            'K' => 16,
            'L' => 22,
            'M' => 18,
            'N' => 16,
            'O' => 22,
            'P' => 18,
            'Q' => 24,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->insertNewRowBefore(1, 3);
                $startLabel = Carbon::parse((string) $this->filters['period_start_date'])->format('d.m.Y');
                $endLabel = Carbon::parse((string) $this->filters['period_end_date'])->format('d.m.Y');
                $sheet->setCellValue('A1', 'Reporte Detallado por Unidad de los Activos Fijos');
                $sheet->setCellValue('A2', 'Periodo del '.$startLabel.' al '.$endLabel);
                $sheet->setCellValue('A3', 'C, D y E se obtienen de los movimientos de depreciacion aprobados.');
                $sheet->mergeCells('A1:Q1');
                $sheet->mergeCells('A2:Q2');
                $sheet->mergeCells('A3:Q3');
                $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
                $sheet->getStyle('A2')->getFont()->setBold(true);
                $sheet->getStyle('A4:Q4')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '447794'],
                    ],
                    'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getRowDimension(4)->setRowHeight(32);
                $sheet->freezePane('A5');
            },
        ];
    }

    private function money(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return number_format((float) $value, 2, '.', '');
    }
}
