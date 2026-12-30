<?php

namespace App\Exports;

use App\Services\Reports\SunatFixedAssetBookReport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SunatFixedAssetBookExport implements FromCollection, WithColumnWidths, WithEvents, WithHeadings, WithMapping, WithStyles, WithTitle
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $filters
     */
    public function __construct(
        private readonly array $rows,
        private readonly array $filters,
    ) {}

    public function collection(): Collection
    {
        return collect($this->rows);
    }

    public function headings(): array
    {
        return array_values(SunatFixedAssetBookReport::FIELD_LABELS);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function map($row): array
    {
        $values = [];
        foreach (array_keys(SunatFixedAssetBookReport::FIELD_LABELS) as $field) {
            $values[] = $row[$field] ?? '';
        }

        return $values;
    }

    public function title(): string
    {
        return 'PLE 7.1';
    }

    public function columnWidths(): array
    {
        return [
            'A' => 14,
            'B' => 22,
            'C' => 16,
            'J' => 28,
            'K' => 16,
            'L' => 16,
            'M' => 18,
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
                $lastColumn = 'AJ';
                $sheet->insertNewRowBefore(1, 3);
                $sheet->setCellValue('A1', 'Registro de Activos Fijos - PLE 7.1');
                $sheet->setCellValue('A2', 'Periodo '.$this->filters['period'].' · Detalle de activos fijos revaluados y no revaluados');
                $sheet->setCellValue('A3', 'La depreciación sale de los movimientos aprobados. El TXT usa esta misma estructura, separado por palotes.');
                $sheet->mergeCells('A1:'.$lastColumn.'1');
                $sheet->mergeCells('A2:'.$lastColumn.'2');
                $sheet->mergeCells('A3:'.$lastColumn.'3');
                $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
                $sheet->getStyle('A2')->getFont()->setBold(true);
                $sheet->getStyle('A4:'.$lastColumn.'4')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '8B1E3F'],
                    ],
                    'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getRowDimension(4)->setRowHeight(36);
                $sheet->freezePane('A5');
            },
        ];
    }
}
