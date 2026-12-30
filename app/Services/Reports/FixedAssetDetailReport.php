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
     *     cutoff_date: string,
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
        $cutoff = trim((string) $request->input('cutoff_date', ''));
        if ($cutoff === '' || $cutoff === 'null') {
            $cutoff = now()->toDateString();
        }

        try {
            $cutoff = Carbon::parse($cutoff)->toDateString();
        } catch (\Throwable) {
            $cutoff = now()->toDateString();
        }

        $perPage = (int) $request->input('per_page', 50);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }

        $includeMinor = $request->boolean('include_minor');

        return [
            'cutoff_date' => $cutoff,
            'q' => $this->clean($request->input('q')),
            'zonal_id' => $this->clean($request->input('zonal_id')),
            'office_id' => $this->clean($request->input('office_id')),
            'category_id' => $this->clean($request->input('category_id')),
            'include_minor' => $includeMinor,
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
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(Collection $assets, string $cutoffDate): Collection
    {
        $cutoff = Carbon::parse($cutoffDate)->endOfDay();

        return $assets->map(fn (Asset $asset) => $this->mapRow($asset, $cutoff))->values();
    }

    /**
     * @return array<string, mixed>
     */
    public function catalogs(bool $includeMinor): array
    {
        $types = $includeMinor ? ['fixed_asset', 'minor_asset'] : ['fixed_asset'];

        return [
            'zonalsForFilter' => Zonal::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'officesForFilter' => Office::query()->where('is_active', true)->orderBy('name')->get(['id', 'zonal_id', 'name', 'code']),
            'categoriesForFilter' => AssetCategory::query()
                ->where('is_active', true)
                ->whereIn('type', $types)
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'type']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(Asset $asset, Carbon $cutoff): array
    {
        $invoice = $this->resolveInvoice($asset);
        $supplier = $invoice['supplier_name'];
        $ruc = $invoice['supplier_ruc'];
        $amounts = $this->resolveAmounts($asset, $cutoff);

        $brand = $asset->model?->brand?->name ?? $asset->brand?->name;
        $model = $asset->model?->name;
        $serial = $asset->serial_number;
        $modelBrandSerial = collect([$model, $brand, $serial])->filter(fn ($v) => filled($v))->implode(' - ');

        return [
            'id' => $asset->id,
            'punto_venta' => $asset->warehouse?->office?->name ?? '—',
            'cod_inventario' => $asset->code ?? '—',
            'ruc_proveedor' => $ruc ?: '—',
            'razon_social' => $supplier ?: '—',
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
     * @return array{acquisition: ?float, net: ?float, accumulated_before: ?float, month: ?float, accumulated_cutoff: ?float}
     */
    private function resolveAmounts(Asset $asset, Carbon $cutoff): array
    {
        $acquisition = $asset->acquisition_value !== null ? round((float) $asset->acquisition_value, 2) : null;
        $period = $cutoff->format('Y-m');

        /** @var Collection<int, DepreciationEntry> $entries */
        $entries = $asset->depreciationEntries ?? collect();

        if ($entries->isNotEmpty() && $acquisition !== null) {
            $before = round((float) $entries->where('period', '<', $period)->sum('amount'), 2);
            $month = round((float) $entries->where('period', $period)->sum('amount'), 2);
            $accumulated = round($before + $month, 2);

            return [
                'acquisition' => $acquisition,
                'net' => round(max(0, $acquisition - $accumulated), 2),
                'accumulated_before' => $before,
                'month' => $month,
                'accumulated_cutoff' => $accumulated,
            ];
        }

        if ($acquisition !== null && $asset->acquisition_date && (float) ($asset->depreciation_rate ?? 0) > 0) {
            return $this->theoreticalAmounts($asset, $cutoff, $acquisition);
        }

        $net = $asset->current_value !== null ? round((float) $asset->current_value, 2) : $acquisition;
        $accumulated = ($acquisition !== null && $net !== null) ? round(max(0, $acquisition - $net), 2) : null;

        return [
            'acquisition' => $acquisition,
            'net' => $net,
            'accumulated_before' => $accumulated,
            'month' => $accumulated !== null ? 0.0 : null,
            'accumulated_cutoff' => $accumulated,
        ];
    }

    /**
     * @return array{acquisition: float, net: float, accumulated_before: float, month: float, accumulated_cutoff: float}
     */
    private function theoreticalAmounts(Asset $asset, Carbon $cutoff, float $acquisition): array
    {
        $rate = (float) $asset->depreciation_rate;
        $residualPct = (float) ($asset->category?->default_residual_value_pct ?? 0);
        $residual = round($acquisition * ($residualPct / 100), 2);
        $monthly = round(($acquisition * ($rate / 100)) / 12, 2);
        $maxDepreciable = max(0, $acquisition - $residual);

        $start = $asset->acquisition_date->copy()->startOfMonth();
        $cutoffMonth = $cutoff->copy()->startOfMonth();
        $monthsUntilPrev = $start->greaterThan($cutoffMonth)
            ? 0
            : $start->diffInMonths($cutoffMonth);

        $accumulatedBefore = round(min($maxDepreciable, $monthly * $monthsUntilPrev), 2);
        $remaining = max(0, $maxDepreciable - $accumulatedBefore);
        $month = $start->greaterThan($cutoffMonth) ? 0.0 : round(min($monthly, $remaining), 2);
        $accumulated = round($accumulatedBefore + $month, 2);

        return [
            'acquisition' => $acquisition,
            'net' => round(max($residual, $acquisition - $accumulated), 2),
            'accumulated_before' => $accumulatedBefore,
            'month' => $month,
            'accumulated_cutoff' => $accumulated,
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

    private function clean(mixed $value): string
    {
        $value = ($value === null || $value === 'null') ? '' : trim((string) $value);

        return $value;
    }
}
