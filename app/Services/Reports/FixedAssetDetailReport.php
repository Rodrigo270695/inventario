<?php

namespace App\Services\Reports;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\DepreciationEntry;
use App\Models\Office;
use App\Models\Zonal;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class FixedAssetDetailReport
{
    /**
     * @return array{
     *     period_from: string,
     *     period_to: string,
     *     year_from: int,
     *     month_from: int,
     *     year_to: int,
     *     month_to: int,
     *     cutoff_date: string,
     *     period_start_date: string,
     *     period_end_date: string,
     *     is_range: bool,
     *     q: string,
     *     zonal_id: string,
     *     office_id: string,
     *     category_id: string,
     *     include_minor: bool,
     *     per_page: int
     * }
     */
    public function filtersFromRequest(Request $request): array
    {
        $now = now();
        $periodFrom = $this->normalizePeriod($request->input('period_from'), $now->format('Y-m'));
        $periodTo = $this->normalizePeriod($request->input('period_to'), $periodFrom);

        if ($periodFrom > $periodTo) {
            [$periodFrom, $periodTo] = [$periodTo, $periodFrom];
        }

        $start = Carbon::createFromFormat('Y-m', $periodFrom)->startOfMonth();
        $end = Carbon::createFromFormat('Y-m', $periodTo)->endOfMonth();

        $perPage = (int) $request->input('per_page', 50);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }

        return [
            'period_from' => $periodFrom,
            'period_to' => $periodTo,
            'year_from' => (int) $start->year,
            'month_from' => (int) $start->month,
            'year_to' => (int) $end->year,
            'month_to' => (int) $end->month,
            'cutoff_date' => $end->toDateString(),
            'period_start_date' => $start->toDateString(),
            'period_end_date' => $end->toDateString(),
            'is_range' => $periodFrom !== $periodTo,
            'q' => $this->clean($request->input('q')),
            'zonal_id' => $this->clean($request->input('zonal_id')),
            'office_id' => $this->clean($request->input('office_id')),
            'category_id' => $this->clean($request->input('category_id')),
            'include_minor' => $request->boolean('include_minor'),
            'per_page' => $perPage,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function query(array $filters): Builder
    {
        $cutoff = Carbon::parse((string) $filters['cutoff_date'])->endOfDay();

        $query = Asset::query()
            ->with([
                'category:id,name,code,type,default_residual_value_pct,default_useful_life_years',
                'model:id,name,subcategory_id,brand_id',
                'model.brand:id,name',
                'model.subcategory:id,name,asset_category_id',
                'brand:id,name',
                'warehouse:id,name,code,office_id',
                'warehouse.office:id,name,code,zonal_id',
                'warehouse.office.zonal:id,name,code',
                'purchaseItem:id,purchase_order_id,description',
                'purchaseItem.purchaseOrder:id,supplier_id,code',
                'purchaseItem.purchaseOrder.supplier:id,name,ruc',
                'purchaseItem.purchaseOrder.invoices:id,purchase_order_id,invoice_number,invoice_date',
                'stockEntryItem.stockEntry.invoice:id,purchase_order_id,invoice_number,invoice_date',
                'stockEntryItem.stockEntry.invoice.purchaseOrder.supplier:id,name,ruc',
                'depreciationEntries' => fn ($q) => $q->where('status', 'approved')->orderBy('period'),
            ])
            ->where(function (Builder $q) use ($cutoff): void {
                $q->whereNull('acquisition_date')
                    ->orWhereDate('acquisition_date', '<=', $cutoff->toDateString());
            })
            ->whereHas('category', function (Builder $q) use ($filters): void {
                if (! empty($filters['category_id'])) {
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
                    ->orWhereHas('model', fn (Builder $mq) => $mq->whereRaw('LOWER(name) LIKE ?', [$term]));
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

        return $query->orderBy('code');
    }

    /**
     * @param  Collection<int, Asset>  $assets
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(Collection $assets, array $filters): Collection
    {
        return $assets->map(fn (Asset $asset) => $this->mapRow($asset, $filters))->values();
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
            'monthsForFilter' => [
                ['value' => 1, 'label' => 'Enero'],
                ['value' => 2, 'label' => 'Febrero'],
                ['value' => 3, 'label' => 'Marzo'],
                ['value' => 4, 'label' => 'Abril'],
                ['value' => 5, 'label' => 'Mayo'],
                ['value' => 6, 'label' => 'Junio'],
                ['value' => 7, 'label' => 'Julio'],
                ['value' => 8, 'label' => 'Agosto'],
                ['value' => 9, 'label' => 'Septiembre'],
                ['value' => 10, 'label' => 'Octubre'],
                ['value' => 11, 'label' => 'Noviembre'],
                ['value' => 12, 'label' => 'Diciembre'],
            ],
            'depreciationSummary' => $this->depreciationSummary($filters),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{approved_in_range: int, draft_in_range: int, approved_amount_in_range: float}
     */
    public function depreciationSummary(array $filters): array
    {
        $from = (string) $filters['period_from'];
        $to = (string) $filters['period_to'];

        $approved = DepreciationEntry::query()
            ->where('status', 'approved')
            ->whereBetween('period', [$from, $to]);

        return [
            'approved_in_range' => (clone $approved)->count(),
            'draft_in_range' => DepreciationEntry::query()
                ->where('status', 'draft')
                ->whereBetween('period', [$from, $to])
                ->count(),
            'approved_amount_in_range' => round((float) (clone $approved)->sum('amount'), 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function mapRow(Asset $asset, array $filters): array
    {
        $invoice = $this->resolveInvoice($asset);
        $amounts = $this->resolveAmounts($asset, (string) $filters['period_from'], (string) $filters['period_to']);

        $brand = $asset->model?->brand?->name ?? $asset->brand?->name;
        $model = $asset->model?->name;
        $serial = $asset->serial_number;
        $modelBrandSerial = collect([$model, $brand, $serial])->filter(fn ($v) => filled($v))->implode(' - ');

        return [
            'id' => $asset->id,
            'punto_venta' => $asset->warehouse?->office?->name ?? '—',
            'cod_inventario' => $asset->code ?? '—',
            'ruc_proveedor' => $invoice['supplier_ruc'] ?: '—',
            'razon_social' => $invoice['supplier_name'] ?: '—',
            'factura' => $invoice['invoice_number'] ?: '—',
            'fecha_adquisicion' => $asset->acquisition_date?->format('d/m/Y') ?? '—',
            'tipo_bien' => $asset->category?->name ?? '—',
            'subcategoria' => $asset->model?->subcategory?->name ?? '—',
            'descripcion' => $asset->purchaseItem?->description ?: ($model ?: '—'),
            'modelo_marca_serie' => $modelBrandSerial !== '' ? $modelBrandSerial : '—',
            'estado_bien' => $this->statusLabel($asset->status),
            'condicion_bien' => $this->conditionLabel($asset->condition),
            'almacen_bien' => $asset->warehouse?->name ?? '—',
            'activo_adquisicion' => $amounts['acquisition'],
            'activo_neto' => $amounts['net'],
            'depreciacion_inicio_mes' => $amounts['accumulated_before'],
            'depreciacion_mes' => $amounts['month'],
            'depreciacion_acumulada' => $amounts['accumulated_cutoff'],
        ];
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

        $notesInvoice = $this->invoiceFromNotes((string) ($asset->notes ?? ''));

        return [
            'invoice_number' => $notesInvoice,
            'supplier_name' => $this->noteValue((string) ($asset->notes ?? ''), 'Proveedor'),
            'supplier_ruc' => null,
        ];
    }

    /**
     * C, D y E salen solo de movimientos aprobados de la vista de depreciación.
     * SUNAT acepta la depreciación contabilizada; un borrador todavía no forma parte del libro.
     *
     * @return array{acquisition: ?float, net: ?float, accumulated_before: ?float, month: ?float, accumulated_cutoff: ?float}
     */
    private function resolveAmounts(Asset $asset, string $periodFrom, string $periodTo): array
    {
        $acquisition = $asset->acquisition_value !== null ? round((float) $asset->acquisition_value, 2) : null;

        /** @var Collection<int, DepreciationEntry> $entries */
        $entries = $asset->depreciationEntries ?? collect();

        $before = round((float) $entries->filter(fn (DepreciationEntry $entry) => $entry->period < $periodFrom)->sum('amount'), 2);
        $inRange = round((float) $entries->filter(
            fn (DepreciationEntry $entry) => $entry->period >= $periodFrom && $entry->period <= $periodTo
        )->sum('amount'), 2);
        $accumulated = round($before + $inRange, 2);

        $net = $acquisition !== null ? round(max(0, $acquisition - $accumulated), 2) : null;

        return [
            'acquisition' => $acquisition,
            'net' => $net,
            'accumulated_before' => $acquisition !== null ? $before : null,
            'month' => $acquisition !== null ? $inRange : null,
            'accumulated_cutoff' => $acquisition !== null ? $accumulated : null,
        ];
    }

    private function statusLabel(?string $status): string
    {
        return match ($status) {
            'stored' => 'Almacenado',
            'active' => 'En uso',
            'in_repair' => 'En reparación',
            'in_transit' => 'En tránsito',
            'disposed' => 'Dado de baja',
            'sold' => 'Vendido',
            default => $status ?: '—',
        };
    }

    private function conditionLabel(?string $condition): string
    {
        return match ($condition) {
            'new' => 'Nuevo',
            'good' => 'Bueno',
            'regular' => 'Regular',
            'damaged' => 'Dañado',
            'obsolete' => 'Obsoleto',
            'broken' => 'Malogrado',
            'in_repair' => 'En reparación',
            'pending_disposal' => 'Con baja pendiente',
            default => $condition ?: '—',
        };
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

    private function normalizePeriod(mixed $value, string $fallback): string
    {
        $value = $this->clean($value);
        if (preg_match('/^\d{4}-\d{2}$/', $value) === 1) {
            try {
                $parsed = Carbon::createFromFormat('Y-m', $value);
                if ($parsed && $parsed->format('Y-m') === $value) {
                    return $value;
                }
            } catch (\Throwable) {
                return $fallback;
            }
        }

        return $fallback;
    }

    private function clean(mixed $value): string
    {
        $value = ($value === null || $value === 'null') ? '' : trim((string) $value);

        return $value;
    }
}
