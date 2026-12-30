<?php

namespace App\Exports;

use App\Services\Reports\InvoiceSummaryReport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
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

class InvoiceSummaryExport implements FromCollection, ShouldAutoSize, WithColumnWidths, WithEvents, WithHeadings, WithMapping, WithStyles, WithTitle
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $totals
     */
    public function __construct(
        private readonly array $rows,
        private readonly array $filters,
        private readonly array $totals,
    ) {}

    public function collection(): Collection
    {
        $rows = collect($this->rows);
        $rows->push([
            'gl_account' => '',
            'acquisition_date' => '',
            'invoice_number' => 'TOTAL',
            'supplier_ruc' => '',
            'supplier_name' => '',
            'description' => $this->totals['invoices'].' facturas / '.$this->totals['assets'].' activos',
            'condition' => '',
            'office' => '',
            'acquisition_amount' => $this->totals['acquisition_amount'],
            'depreciation_rate' => '',
            'accumulated_previous' => $this->totals['accumulated_previous'],
            'months' => $this->totals['months'],
            'year_depreciation' => $this->totals['year_depreciation'],
            'accumulated_total' => $this->totals['accumulated_total'],
            'net_book_value' => $this->totals['net_book_value'],
        ]);

        return $rows;
    }

    public function headings(): array
    {
        $year = (int) $this->filters['year'];
        $previous = (int) $this->filters['previous_year'];

        return [
            'Cuenta contable ACTIVO',
            'Fecha de Adq.',
            'Factura #',
            'RUC',
            'Proveedor',
            'Descripción',
            'ESTADO',
            'EN CA',
            '(A) Activo-Valor Histórico Valor Soles',
            'TASA',
            'DEPRECIACION ACUMULADO 31.12.'.$previous,
            'ENE',
            'FEB',
            'MAR',
            'ABR',
            'MAY',
            'JUN',
            'JUL',
            'AGO',
            'SEP',
            'OCT',
            'NOV',
            'DIC',
            '(B) Total Depreciación '.$year,
            'Total Acumulado Depreciación + Total del Año',
            '(A-B) Activo Neto al 31.12.'.$year,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function map($row): array
    {
        $months = [];
        foreach (InvoiceSummaryReport::MONTHS as $month) {
            $months[] = $this->money($row['months'][$month] ?? 0);
        }

        return [
            $row['gl_account'],
            $row['acquisition_date'],
            $row['invoice_number'],
            $row['supplier_ruc'],
            $row['supplier_name'],
            $row['description'],
            $row['condition'],
            $row['office'],
            $this->money($row['acquisition_amount']),
            $row['depreciation_rate'],
            $this->money($row['accumulated_previous']),
            ...$months,
            $this->money($row['year_depreciation']),
            $this->money($row['accumulated_total']),
            $this->money($row['net_book_value']),
        ];
    }

    public function title(): string
    {
        return 'Resumen por factura';
    }

    public function columnWidths(): array
    {
        return [
            'A' => 22,
            'C' => 18,
            'E' => 28,
            'F' => 36,
            'I' => 18,
            'K' => 18,
            'X' => 18,
            'Y' => 20,
            'Z' => 18,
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
                $year = (int) $this->filters['year'];
                $sheet->insertNewRowBefore(1, 3);
                $sheet->setCellValue('A1', 'Reporte Resumen a Nivel de Factura para cruzar los saldos con el sistema contable');
                $sheet->setCellValue('A2', 'Año '.$year.' · Suma por factura');
                $sheet->setCellValue('A3', 'La depreciación sale de los movimientos aprobados. (B) es la suma de ENE a DIC.');
                $sheet->mergeCells('A1:Z1');
                $sheet->mergeCells('A2:Z2');
                $sheet->mergeCells('A3:Z3');
                $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
                $sheet->getStyle('A2')->getFont()->setBold(true);
                $sheet->getStyle('A4:Z4')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '2F6B3A'],
                    ],
                    'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getStyle('C4')->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'C9A227']],
                    'font' => ['bold' => true, 'color' => ['rgb' => '1F2937']],
                ]);
                $sheet->getStyle('L4:W4')->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '3B6FA0']],
                ]);
                $sheet->getStyle('Z4')->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'C46B2C']],
                ]);
                $lastRow = $sheet->getHighestRow();
                $sheet->getStyle('A'.$lastRow.':Z'.$lastRow)->getFont()->setBold(true);
                $sheet->getRowDimension(4)->setRowHeight(36);
                $sheet->freezePane('A5');
            },
        ];
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
