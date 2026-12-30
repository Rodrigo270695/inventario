<?php

namespace App\Services\Reports;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\DepreciationEntry;
use App\Models\Office;
use App\Models\Zonal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class InvoiceSummaryReport
{
    public const MONTHS = ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12'];

    public const MONTH_LABELS = [
        '01' => 'ENE',
        '02' => 'FEB',
        '03' => 'MAR',
        '04' => 'ABR',
        '05' => 'MAY',
        '06' => 'JUN',
        '07' => 'JUL',
        '08' => 'AGO',
        '09' => 'SEP',
        '10' => 'OCT',
        '11' => 'NOV',
        '12' => 'DIC',
    ];

    /**
     * @return array<string, mixed>
     */
    public function filtersFromRequest(Request $request): array
    {
        $year = (int) $this->clean($request->input('year', now()->year));
        if ($year < 2010 || $year > ((int) now()->year + 1)) {
            $year = (int) now()->year;
        }

        $perPage = (int) $request->input('per_page', 50);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }

        return [
            'year' => $year,
            'previous_year' => $year - 1,
            'q' => $this->clean($request->input('q')),
            'zonal_id' => $this->clean($request->input('zonal_id')),
            'office_id' => $this->clean($request->input('office_id')),
            'category_id' => $this->clean($request->input('category_id')),
            'include_minor' => $request->boolean('include_minor'),
            'per_page' => $perPage,
            'page' => max((int) $request->input('page', 1), 1),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, pagination: array<string, mixed>}
     */
    public function paginate(array $filters, ?Request $request = null): array
    {
        $rows = $this->groupedRows($filters);
        $total = count($rows);
        $perPage = (int) $filters['per_page'];
        $lastPage = max((int) ceil($total / $perPage), 1);
        $page = min((int) $filters['page'], $lastPage);
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($rows, $offset, $perPage);

        return [
            'rows' => $slice,
            'totals' => $this->totals($rows),
            'pagination' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $total === 0 ? null : $offset + 1,
                'to' => $total === 0 ? null : $offset + count($slice),
                'links' => $this->paginationLinks($page, $lastPage, $request),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function groupedRows(array $filters): array
    {
        $groups = [];

        foreach ($this->assetRows($filters) as $row) {
            $key = $row['group_key'];
            if (! isset($groups[$key])) {
                $groups[$key] = $row;
                $groups[$key]['asset_count'] = 1;
                $groups[$key]['descriptions'] = [$row['description']];
                $groups[$key]['conditions'] = [$row['condition']];
                $groups[$key]['rates'] = [$row['depreciation_rate']];
                $groups[$key]['accounts'] = [$row['gl_account']];
                $groups[$key]['dates'] = [$row['acquisition_date']];
                $groups[$key]['offices'] = [$row['office']];
                unset($groups[$key]['group_key']);

                continue;
            }

            $groups[$key]['asset_count']++;
            $groups[$key]['acquisition_amount'] = round($groups[$key]['acquisition_amount'] + $row['acquisition_amount'], 2);
            $groups[$key]['accumulated_previous'] = round($groups[$key]['accumulated_previous'] + $row['accumulated_previous'], 2);
            $groups[$key]['year_depreciation'] = round($groups[$key]['year_depreciation'] + $row['year_depreciation'], 2);
            $groups[$key]['accumulated_total'] = round($groups[$key]['accumulated_total'] + $row['accumulated_total'], 2);
            $groups[$key]['net_book_value'] = round($groups[$key]['net_book_value'] + $row['net_book_value'], 2);

            foreach (self::MONTHS as $month) {
                $groups[$key]['months'][$month] = round($groups[$key]['months'][$month] + $row['months'][$month], 2);
            }

            $groups[$key]['descriptions'][] = $row['description'];
            $groups[$key]['conditions'][] = $row['condition'];
            $groups[$key]['rates'][] = $row['depreciation_rate'];
            $groups[$key]['accounts'][] = $row['gl_account'];
            $groups[$key]['dates'][] = $row['acquisition_date'];
            $groups[$key]['offices'][] = $row['office'];
        }

        $rows = [];
        foreach ($groups as $group) {
            $group['description'] = $this->joinUnique($group['descriptions']);
            $group['condition'] = $this->singleOrMixed($group['conditions']);
            $group['depreciation_rate'] = $this->singleOrMixed($group['rates']);
            $group['gl_account'] = $this->singleOrMixed($group['accounts']);
            $group['acquisition_date'] = $this->singleOrMixed($group['dates']);
            $group['office'] = $this->singleOrMixed($group['offices']);
            unset($group['descriptions'], $group['conditions'], $group['rates'], $group['accounts'], $group['dates'], $group['offices']);
            $rows[] = $group;
        }

        usort($rows, function (array $left, array $right): int {
            return [$left['acquisition_date'], $left['invoice_number'], $left['supplier_name']]
                <=> [$right['acquisition_date'], $right['invoice_number'], $right['supplier_name']];
        });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function catalogs(array $filters): array
    {
        $includeMinor = (bool) ($filters['include_minor'] ?? false);
        $types = $includeMinor ? ['fixed_asset', 'minor_asset'] : ['fixed_asset'];
        $currentYear = (int) now()->year;

        return [
            'zonalsForFilter' => Zonal::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'officesForFilter' => Office::query()->where('is_active', true)->orderBy('name')->get(['id', 'zonal_id', 'name', 'code']),
            'categoriesForFilter' => AssetCategory::query()
                ->where('is_active', true)
                ->whereIn('type', $types)
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'type']),
            'yearsForFilter' => range(2010, $currentYear),
            'monthsForFilter' => self::MONTH_LABELS,
            'depreciationSummary' => $this->depreciationSummary($filters),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{approved_in_year: int, approved_amount_in_year: float, draft_in_year: int}
     */
    public function depreciationSummary(array $filters): array
    {
        $year = (string) $filters['year'];
        $from = $year.'-01';
        $to = $year.'-12';
        $assetIds = $this->assetQuery($filters)->pluck('id');

        $approved = DepreciationEntry::query()
            ->where('status', 'approved')
            ->whereBetween('period', [$from, $to])
            ->whereIn('asset_id', $assetIds);

        return [
            'approved_in_year' => (clone $approved)->count(),
            'approved_amount_in_year' => round((float) (clone $approved)->sum('amount'), 2),
            'draft_in_year' => DepreciationEntry::query()
                ->where('status', 'draft')
                ->whereBetween('period', [$from, $to])
                ->whereIn('asset_id', $assetIds)
                ->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function assetQuery(array $filters): Builder
    {
        $yearEnd = sprintf('%04d-12-31', $filters['year']);

        $query = Asset::query()
            ->with([
                'category:id,name,code,type,gl_account_id',
                'category.glAccount:id,code,name',
                'model:id,name,subcategory_id,brand_id',
                'warehouse:id,name,code,office_id',
                'warehouse.office:id,name,code,zonal_id',
                'purchaseItem:id,purchase_order_id,description',
                'purchaseItem.purchaseOrder:id,supplier_id,code',
                'purchaseItem.purchaseOrder.supplier:id,name,ruc',
                'purchaseItem.purchaseOrder.invoices:id,purchase_order_id,invoice_number,invoice_date',
                'stockEntryItem.stockEntry.invoice:id,purchase_order_id,invoice_number,invoice_date',
                'stockEntryItem.stockEntry.invoice.purchaseOrder.supplier:id,name,ruc',
                'depreciationEntries' => fn ($q) => $q->where('status', 'approved')->orderBy('period'),
            ])
            ->where(function (Builder $q) use ($yearEnd): void {
                $q->whereNull('acquisition_date')
                    ->orWhereDate('acquisition_date', '<=', $yearEnd);
            })
            ->whereHas('category', function (Builder $q) use ($filters): void {
                if (($filters['category_id'] ?? '') !== '') {
                    $q->whereKey($filters['category_id']);

                    return;
                }

                $types = ['fixed_asset'];
                if (! empty($filters['include_minor'])) {
                    $types[] = 'minor_asset';
                }
                $q->whereIn('type', $types);
            });

        if (($filters['q'] ?? '') !== '') {
            $term = '%'.mb_strtolower((string) $filters['q']).'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->whereRaw('LOWER(code) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(serial_number, \'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(notes, \'\')) LIKE ?', [$term])
                    ->orWhereHas('model', fn (Builder $mq) => $mq->whereRaw('LOWER(name) LIKE ?', [$term]))
                    ->orWhereHas('purchaseItem', fn (Builder $pq) => $pq->whereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$term]))
                    ->orWhereHas('purchaseItem.purchaseOrder.invoices', fn (Builder $iq) => $iq->whereRaw('LOWER(COALESCE(invoice_number, \'\')) LIKE ?', [$term]))
                    ->orWhereHas('purchaseItem.purchaseOrder.supplier', function (Builder $sq) use ($term): void {
                        $sq->whereRaw('LOWER(name) LIKE ?', [$term])
                            ->orWhereRaw('LOWER(COALESCE(ruc, \'\')) LIKE ?', [$term]);
                    })
                    ->orWhereHas('stockEntryItem.stockEntry.invoice', fn (Builder $iq) => $iq->whereRaw('LOWER(COALESCE(invoice_number, \'\')) LIKE ?', [$term]))
                    ->orWhereHas('stockEntryItem.stockEntry.invoice.purchaseOrder.supplier', function (Builder $sq) use ($term): void {
                        $sq->whereRaw('LOWER(name) LIKE ?', [$term])
                            ->orWhereRaw('LOWER(COALESCE(ruc, \'\')) LIKE ?', [$term]);
                    });
            });
        }

        if (($filters['zonal_id'] ?? '') !== '') {
            $query->whereHas('warehouse.office', function (Builder $q) use ($filters): void {
                $q->where('zonal_id', $filters['zonal_id']);
                if (($filters['office_id'] ?? '') !== '') {
                    $q->whereKey($filters['office_id']);
                }
            });
        } elseif (($filters['office_id'] ?? '') !== '') {
            $query->whereHas('warehouse', fn (Builder $q) => $q->where('office_id', $filters['office_id']));
        }

        return $query->orderBy('acquisition_date')->orderBy('code');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function assetRows(array $filters): array
    {
        $assets = $this->assetQuery($filters)->get();
        $year = (int) $filters['year'];

        return $assets->map(function (Asset $asset) use ($year): array {
            $invoice = $this->resolveInvoice($asset);
            $amounts = $this->resolveAmounts($asset, $year);
            $invoiceNumber = $invoice['invoice_number'] ?: 'SIN FACTURA';
            $supplierKey = $invoice['supplier_ruc'] ?: ($invoice['supplier_name'] ?: 'SIN PROVEEDOR');
            $description = $asset->purchaseItem?->description ?: ($asset->model?->name ?: ($asset->code ?: '—'));

            return [
                'id' => $invoiceNumber === 'SIN FACTURA' ? 'asset-'.$asset->id : $invoiceNumber.'|'.$supplierKey,
                'group_key' => $invoiceNumber === 'SIN FACTURA' ? 'asset-'.$asset->id : $invoiceNumber.'|'.$supplierKey,
                'gl_account' => $asset->category?->glAccount?->code ?: '—',
                'acquisition_date' => $asset->acquisition_date?->format('d/m/Y') ?? '—',
                'invoice_number' => $invoiceNumber,
                'supplier_ruc' => $invoice['supplier_ruc'] ?: '—',
                'supplier_name' => $invoice['supplier_name'] ?: '—',
                'description' => $description,
                'condition' => $this->conditionLabel($asset->condition),
                'office' => $asset->warehouse?->office?->name ?: '—',
                'acquisition_amount' => $amounts['acquisition'],
                'depreciation_rate' => $asset->depreciation_rate !== null
                    ? rtrim(rtrim(number_format((float) $asset->depreciation_rate, 2, '.', ''), '0'), '.').'%'
                    : '—',
                'accumulated_previous' => $amounts['previous'],
                'months' => $amounts['months'],
                'year_depreciation' => $amounts['year'],
                'accumulated_total' => $amounts['accumulated'],
                'net_book_value' => $amounts['net'],
            ];
        })->all();
    }

    /**
     * @return array{acquisition: float, previous: float, year: float, accumulated: float, net: float, months: array<string, float>}
     */
    private function resolveAmounts(Asset $asset, int $year): array
    {
        $acquisition = round((float) ($asset->acquisition_value ?? 0), 2);
        $months = array_fill_keys(self::MONTHS, 0.0);
        $previous = 0.0;
        $yearAmount = 0.0;
        $yearStart = sprintf('%04d-01', $year);
        $yearEnd = sprintf('%04d-12', $year);

        foreach ($asset->depreciationEntries ?? [] as $entry) {
            if (! $entry instanceof DepreciationEntry) {
                continue;
            }

            $period = (string) $entry->period;
            $amount = (float) $entry->amount;

            if ($period < $yearStart) {
                $previous += $amount;

                continue;
            }

            if ($period > $yearEnd) {
                continue;
            }

            $month = substr($period, 5, 2);
            if (isset($months[$month])) {
                $months[$month] += $amount;
                $yearAmount += $amount;
            }
        }

        foreach (self::MONTHS as $month) {
            $months[$month] = round($months[$month], 2);
        }

        $previous = round($previous, 2);
        $yearAmount = round($yearAmount, 2);
        $accumulated = round($previous + $yearAmount, 2);

        return [
            'acquisition' => $acquisition,
            'previous' => $previous,
            'year' => $yearAmount,
            'accumulated' => $accumulated,
            'net' => round($acquisition - $accumulated, 2),
            'months' => $months,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function totals(array $rows): array
    {
        $totals = [
            'acquisition_amount' => 0.0,
            'accumulated_previous' => 0.0,
            'year_depreciation' => 0.0,
            'accumulated_total' => 0.0,
            'net_book_value' => 0.0,
            'months' => array_fill_keys(self::MONTHS, 0.0),
            'invoices' => count($rows),
            'assets' => 0,
        ];

        foreach ($rows as $row) {
            $totals['acquisition_amount'] += (float) $row['acquisition_amount'];
            $totals['accumulated_previous'] += (float) $row['accumulated_previous'];
            $totals['year_depreciation'] += (float) $row['year_depreciation'];
            $totals['accumulated_total'] += (float) $row['accumulated_total'];
            $totals['net_book_value'] += (float) $row['net_book_value'];
            $totals['assets'] += (int) $row['asset_count'];
            foreach (self::MONTHS as $month) {
                $totals['months'][$month] += (float) $row['months'][$month];
            }
        }

        foreach (['acquisition_amount', 'accumulated_previous', 'year_depreciation', 'accumulated_total', 'net_book_value'] as $key) {
            $totals[$key] = round($totals[$key], 2);
        }
        foreach (self::MONTHS as $month) {
            $totals['months'][$month] = round($totals['months'][$month], 2);
        }

        return $totals;
    }

    /**
     * @return array{invoice_number: ?string, supplier_name: ?string, supplier_ruc: ?string}
     */
    private function resolveInvoice(Asset $asset): array
    {
        $stockInvoice = $asset->stockEntryItem?->stockEntry?->invoice;
        if ($stockInvoice) {
            $supplier = $stockInvoice->purchaseOrder?->supplier ?? $asset->purchaseItem?->purchaseOrder?->supplier;

            return [
                'invoice_number' => $stockInvoice->invoice_number,
                'supplier_name' => $supplier?->name,
                'supplier_ruc' => $supplier?->ruc,
            ];
        }

        $po = $asset->purchaseItem?->purchaseOrder;
        $invoice = $po?->invoices?->sortByDesc('invoice_date')->first();
        if ($invoice || $po?->supplier) {
            return [
                'invoice_number' => $invoice?->invoice_number,
                'supplier_name' => $po?->supplier?->name,
                'supplier_ruc' => $po?->supplier?->ruc,
            ];
        }

        $notes = (string) ($asset->notes ?? '');

        return [
            'invoice_number' => $this->invoiceFromNotes($notes),
            'supplier_name' => $this->noteValue($notes, 'Proveedor'),
            'supplier_ruc' => null,
        ];
    }

    private function conditionLabel(?string $condition): string
    {
        return match ($condition) {
            'new', 'good' => 'BIEN',
            'regular' => 'REGULAR',
            'damaged' => 'DAÑADO',
            'obsolete' => 'OBSOLETO',
            'broken' => 'MALOGRADO',
            'in_repair' => 'EN REPARACION',
            'pending_disposal' => 'BAJA PENDIENTE',
            default => $condition ? strtoupper($condition) : '—',
        };
    }

    /**
     * @param  list<string>  $values
     */
    private function joinUnique(array $values): string
    {
        $unique = array_values(array_unique(array_filter($values, fn (string $value) => $value !== '' && $value !== '—')));

        if ($unique === []) {
            return '—';
        }

        if (count($unique) === 1) {
            return $unique[0];
        }

        return $unique[0].' (+'.(count($unique) - 1).')';
    }

    /**
     * @param  list<string>  $values
     */
    private function singleOrMixed(array $values): string
    {
        $unique = array_values(array_unique($values));

        return count($unique) === 1 ? $unique[0] : 'VARIOS';
    }

    /**
     * @return list<array{url: ?string, label: string, active: bool}>
     */
    private function paginationLinks(int $page, int $lastPage, ?Request $request = null): array
    {
        $links = [
            ['url' => $page > 1 ? $this->pageUrl($request, $page - 1) : null, 'label' => 'Anterior', 'active' => false],
        ];

        foreach ($this->pageWindow($page, $lastPage, $request) as $item) {
            $links[] = $item;
        }

        $links[] = ['url' => $page < $lastPage ? $this->pageUrl($request, $page + 1) : null, 'label' => 'Siguiente', 'active' => false];

        return $links;
    }

    /**
     * @return list<array{url: ?string, label: string, active: bool}>
     */
    private function pageWindow(int $page, int $lastPage, ?Request $request = null): array
    {
        if ($lastPage <= 7) {
            $pages = [];
            for ($i = 1; $i <= $lastPage; $i++) {
                $pages[] = ['url' => $this->pageUrl($request, $i), 'label' => (string) $i, 'active' => $i === $page];
            }

            return $pages;
        }

        $windowStart = max(2, $page - 2);
        $windowEnd = min($lastPage - 1, $page + 2);
        $pages = [
            ['url' => $this->pageUrl($request, 1), 'label' => '1', 'active' => $page === 1],
        ];

        if ($windowStart > 2) {
            $pages[] = ['url' => null, 'label' => '...', 'active' => false];
        }

        for ($i = $windowStart; $i <= $windowEnd; $i++) {
            $pages[] = ['url' => $this->pageUrl($request, $i), 'label' => (string) $i, 'active' => $i === $page];
        }

        if ($windowEnd < $lastPage - 1) {
            $pages[] = ['url' => null, 'label' => '...', 'active' => false];
        }

        $pages[] = ['url' => $this->pageUrl($request, $lastPage), 'label' => (string) $lastPage, 'active' => $page === $lastPage];

        return $pages;
    }

    private function pageUrl(?Request $request, int $page): string
    {
        if ($request === null) {
            return (string) $page;
        }

        return $request->fullUrlWithQuery(['page' => $page]);
    }

    private function invoiceFromNotes(string $notes): ?string
    {
        return $this->noteValue($notes, 'Factura');
    }

    private function noteValue(string $notes, string $label): ?string
    {
        if (preg_match('/'.preg_quote($label, '/').'\s*:\s*(.+)/iu', $notes, $matches) === 1) {
            $value = trim($matches[1]);

            return $value !== '' ? $value : null;
        }

        return null;
    }

    private function clean(mixed $value): string
    {
        $value = ($value === null || $value === 'null') ? '' : trim((string) $value);

        return $value;
    }
}
