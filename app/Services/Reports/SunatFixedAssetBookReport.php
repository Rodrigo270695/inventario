<?php

namespace App\Services\Reports;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\DepreciationEntry;
use App\Models\DepreciationSchedule;
use App\Models\Office;
use App\Models\Zonal;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class SunatFixedAssetBookReport
{
    public const FIELD_LABELS = [
        'periodo' => 'Periodo',
        'cuo' => 'CUO',
        'correlativo_asiento' => 'Correlativo del asiento',
        'codigo_catalogo' => 'Código del catálogo',
        'codigo_propio' => 'Código propio del activo',
        'codigo_osce' => 'Código OSCE',
        'tipo_activo' => 'Tipo de activo',
        'cuenta_contable' => 'Cuenta contable',
        'estado_activo' => 'Estado del activo',
        'descripcion' => 'Descripción',
        'marca' => 'Marca',
        'modelo' => 'Modelo',
        'serie' => 'Serie y/o placa',
        'saldo_inicial' => 'Saldo inicial',
        'adquisiciones' => 'Adquisiciones o adiciones',
        'mejoras' => 'Mejoras',
        'retiros' => 'Retiros y/o bajas',
        'otros_ajustes' => 'Otros ajustes',
        'revaluacion_voluntaria' => 'Revaluación voluntaria',
        'revaluacion_reorganizacion' => 'Revaluación por reorganización',
        'otras_revaluaciones' => 'Otras revaluaciones',
        'ajuste_inflacion' => 'Ajuste por inflación',
        'fecha_adquisicion' => 'Fecha de adquisición',
        'fecha_inicio_uso' => 'Fecha de inicio de uso',
        'metodo_depreciacion' => 'Método de depreciación',
        'documento_autorizacion' => 'Documento de autorización',
        'porcentaje_depreciacion' => 'Porcentaje de depreciación',
        'depreciacion_acumulada_anterior' => 'Depreciación acumulada al cierre anterior',
        'depreciacion_ejercicio' => 'Depreciación del ejercicio',
        'depreciacion_retiros' => 'Depreciación de retiros y/o bajas',
        'depreciacion_otros_ajustes' => 'Depreciación por otros ajustes',
        'depreciacion_revaluacion_voluntaria' => 'Depreciación de revaluación voluntaria',
        'depreciacion_revaluacion_reorganizacion' => 'Depreciación de revaluación por reorganización',
        'depreciacion_otras_revaluaciones' => 'Depreciación de otras revaluaciones',
        'ajuste_inflacion_depreciacion' => 'Ajuste por inflación de la depreciación',
        'estado_operacion' => 'Estado de la operación',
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

        $ruc = preg_replace('/\D+/', '', $this->clean($request->input('ruc'))) ?? '';

        return [
            'year' => $year,
            'previous_year' => $year - 1,
            'period' => sprintf('%04d0000', $year),
            'ruc' => $ruc,
            'q' => $this->clean($request->input('q')),
            'zonal_id' => $this->clean($request->input('zonal_id')),
            'office_id' => $this->clean($request->input('office_id')),
            'category_id' => $this->clean($request->input('category_id')),
            'per_page' => $perPage,
            'page' => max((int) $request->input('page', 1), 1),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, pagination: array<string, mixed>, warnings: list<string>}
     */
    public function paginate(array $filters, ?Request $request = null): array
    {
        $all = $this->rows($filters);
        $total = count($all);
        $perPage = (int) $filters['per_page'];
        $lastPage = max((int) ceil($total / $perPage), 1);
        $page = min((int) $filters['page'], $lastPage);
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($all, $offset, $perPage);

        return [
            'rows' => $slice,
            'totals' => $this->totals($all),
            'warnings' => $this->warnings($all, $filters),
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
    public function rows(array $filters): array
    {
        $assets = $this->assetQuery($filters)->get();
        $year = (int) $filters['year'];
        $methods = DepreciationSchedule::query()->pluck('method', 'category_id');
        $rows = [];
        $sequence = 1;

        foreach ($assets as $asset) {
            $retirement = $this->retirementDate($asset);
            if ($retirement !== null && $retirement->lt(Carbon::create($year, 1, 1)->startOfDay())) {
                continue;
            }

            $rows[] = $this->mapRow($asset, $filters, $sequence, $methods[$asset->category_id] ?? $asset->category?->default_depreciation_method, $retirement);
            $sequence++;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function txtFilename(array $filters, int $rowCount): string
    {
        $ruc = str_pad(substr((string) $filters['ruc'], 0, 11), 11, '0', STR_PAD_LEFT);
        $content = $rowCount > 0 ? '1' : '0';

        return 'LE'.$ruc.sprintf('%04d', $filters['year']).'0000070100001'.$content.'11.TXT';
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function txtContent(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $values = [];
            foreach (array_keys(self::FIELD_LABELS) as $field) {
                $values[] = (string) ($row[$field] ?? '');
            }
            $lines[] = implode('|', $values).'|';
        }

        $content = implode("\r\n", $lines);
        if ($content !== '') {
            $content .= "\r\n";
        }

        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $content);

        return $converted !== false ? $converted : $content;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function catalogs(array $filters): array
    {
        $currentYear = (int) now()->year;

        return [
            'zonalsForFilter' => Zonal::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'officesForFilter' => Office::query()->where('is_active', true)->orderBy('name')->get(['id', 'zonal_id', 'name', 'code']),
            'categoriesForFilter' => AssetCategory::query()
                ->where('is_active', true)
                ->where('type', 'fixed_asset')
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'type']),
            'yearsForFilter' => range(2010, $currentYear),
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
        $assetIds = $this->assetQuery($filters)->pluck('id');

        $approved = DepreciationEntry::query()
            ->where('status', 'approved')
            ->whereBetween('period', [$year.'-01', $year.'-12'])
            ->whereIn('asset_id', $assetIds);

        return [
            'approved_in_year' => (clone $approved)->count(),
            'approved_amount_in_year' => round((float) (clone $approved)->sum('amount'), 2),
            'draft_in_year' => DepreciationEntry::query()
                ->where('status', 'draft')
                ->whereBetween('period', [$year.'-01', $year.'-12'])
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
                'category:id,name,code,type,gl_account_id,default_depreciation_method',
                'category.glAccount:id,code,name',
                'model:id,name,brand_id',
                'model.brand:id,name',
                'brand:id,name',
                'purchaseItem:id,description',
                'warehouse:id,office_id',
                'warehouse.office:id,zonal_id',
                'depreciationEntries' => fn ($q) => $q->where('status', 'approved')->orderBy('period'),
                'disposals' => fn ($q) => $q->where('status', 'approved')->with('sale:id,asset_disposal_id,sold_at,status'),
            ])
            ->whereHas('category', function (Builder $q) use ($filters): void {
                $q->where('type', 'fixed_asset');
                if (($filters['category_id'] ?? '') !== '') {
                    $q->whereKey($filters['category_id']);
                }
            })
            ->where(function (Builder $q) use ($yearEnd): void {
                $q->whereNull('acquisition_date')
                    ->orWhereDate('acquisition_date', '<=', $yearEnd);
            });

        if (($filters['q'] ?? '') !== '') {
            $term = '%'.mb_strtolower((string) $filters['q']).'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->whereRaw('LOWER(code) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(serial_number, \'\')) LIKE ?', [$term])
                    ->orWhereHas('model', fn (Builder $mq) => $mq->whereRaw('LOWER(name) LIKE ?', [$term]))
                    ->orWhereHas('purchaseItem', fn (Builder $pq) => $pq->whereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$term]));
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
     * @return array<string, mixed>
     */
    private function mapRow(Asset $asset, array $filters, int $sequence, mixed $method, ?Carbon $retirement): array
    {
        $year = (int) $filters['year'];
        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();
        $acquisitionDate = $asset->acquisition_date?->copy();
        $acquiredThisYear = $acquisitionDate !== null && $acquisitionDate->betweenIncluded($yearStart, $yearEnd);
        $retiredThisYear = $retirement !== null && $retirement->betweenIncluded($yearStart, $yearEnd);
        $acquisition = round((float) ($asset->acquisition_value ?? 0), 2);
        $amounts = $this->depreciationAmounts($asset, $year);
        $brand = $asset->model?->brand?->name ?? $asset->brand?->name;
        $model = $asset->model?->name;
        $description = $asset->purchaseItem?->description ?: ($model ?: ($asset->code ?: 'ACTIVO'));
        $account = preg_replace('/\D+/', '', (string) ($asset->category?->glAccount?->code ?? '')) ?: '';
        $warnings = [];

        if ($acquisitionDate === null) {
            $warnings[] = 'sin fecha de adquisición';
            $acquisitionDate = $yearStart->copy();
        }
        if ($account === '') {
            $warnings[] = 'sin cuenta contable';
        }
        if (! filled($asset->serial_number)) {
            $warnings[] = 'sin serie';
        }

        $saldoInicial = $acquiredThisYear ? 0.0 : $acquisition;
        $adquisiciones = $acquiredThisYear ? $acquisition : 0.0;
        $retiros = $retiredThisYear ? $acquisition : 0.0;

        return [
            'id' => $asset->id,
            'code' => $asset->code,
            'warnings' => $warnings,
            'periodo' => (string) $filters['period'],
            'cuo' => $this->text($asset->code ?: $asset->id, 40),
            'correlativo_asiento' => 'M'.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT),
            'codigo_catalogo' => '9',
            'codigo_propio' => $this->text($asset->code ?: $asset->id, 24),
            'codigo_osce' => '0000000000000000',
            'tipo_activo' => '1',
            'cuenta_contable' => $account !== '' ? $account : '0',
            'estado_activo' => $this->assetStatusCode($asset),
            'descripcion' => $this->text($description, 40),
            'marca' => $this->text($brand ?: '-', 20),
            'modelo' => $this->text($model ?: '-', 20),
            'serie' => $this->text($asset->serial_number ?: '-', 30),
            'saldo_inicial' => $this->money($saldoInicial),
            'adquisiciones' => $this->money($adquisiciones),
            'mejoras' => '0.00',
            'retiros' => $this->money($retiros),
            'otros_ajustes' => '0.00',
            'revaluacion_voluntaria' => '0.00',
            'revaluacion_reorganizacion' => '0.00',
            'otras_revaluaciones' => '0.00',
            'ajuste_inflacion' => '0.00',
            'fecha_adquisicion' => $acquisitionDate->format('d/m/Y'),
            'fecha_inicio_uso' => $acquisitionDate->format('d/m/Y'),
            'metodo_depreciacion' => $this->methodCode(is_string($method) ? $method : null),
            'documento_autorizacion' => '-',
            'porcentaje_depreciacion' => number_format((float) ($asset->depreciation_rate ?? 0), 2, '.', ''),
            'depreciacion_acumulada_anterior' => $this->money($amounts['previous']),
            'depreciacion_ejercicio' => $this->money($amounts['year']),
            'depreciacion_retiros' => $this->money($retiredThisYear ? $amounts['accumulated'] : 0),
            'depreciacion_otros_ajustes' => '0.00',
            'depreciacion_revaluacion_voluntaria' => '0.00',
            'depreciacion_revaluacion_reorganizacion' => '0.00',
            'depreciacion_otras_revaluaciones' => '0.00',
            'ajuste_inflacion_depreciacion' => '0.00',
            'estado_operacion' => '1',
        ];
    }

    /**
     * @return array{previous: float, year: float, accumulated: float}
     */
    private function depreciationAmounts(Asset $asset, int $year): array
    {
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
            } elseif ($period <= $yearEnd) {
                $yearAmount += $amount;
            }
        }

        $previous = round($previous, 2);
        $yearAmount = round($yearAmount, 2);

        return [
            'previous' => $previous,
            'year' => $yearAmount,
            'accumulated' => round($previous + $yearAmount, 2),
        ];
    }

    private function retirementDate(Asset $asset): ?Carbon
    {
        $disposal = $asset->disposals?->sortByDesc('approved_at')->first();
        if ($disposal?->sale?->sold_at) {
            return Carbon::parse($disposal->sale->sold_at);
        }
        if ($disposal?->approved_at) {
            return Carbon::parse($disposal->approved_at);
        }
        if (in_array($asset->status, ['disposed', 'sold'], true) && $asset->updated_at) {
            return Carbon::parse($asset->updated_at);
        }

        return null;
    }

    private function assetStatusCode(Asset $asset): string
    {
        if ($asset->condition === 'obsolete') {
            return '2';
        }
        if ($asset->status === 'stored') {
            return '1';
        }

        return '9';
    }

    private function methodCode(?string $method): string
    {
        return match ($method) {
            'straight_line', null, '' => '1',
            default => '9',
        };
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, float|int>
     */
    private function totals(array $rows): array
    {
        $totals = [
            'assets' => count($rows),
            'saldo_inicial' => 0.0,
            'adquisiciones' => 0.0,
            'retiros' => 0.0,
            'depreciacion_acumulada_anterior' => 0.0,
            'depreciacion_ejercicio' => 0.0,
        ];

        foreach ($rows as $row) {
            $totals['saldo_inicial'] += (float) $row['saldo_inicial'];
            $totals['adquisiciones'] += (float) $row['adquisiciones'];
            $totals['retiros'] += (float) $row['retiros'];
            $totals['depreciacion_acumulada_anterior'] += (float) $row['depreciacion_acumulada_anterior'];
            $totals['depreciacion_ejercicio'] += (float) $row['depreciacion_ejercicio'];
        }

        foreach (['saldo_inicial', 'adquisiciones', 'retiros', 'depreciacion_acumulada_anterior', 'depreciacion_ejercicio'] as $key) {
            $totals[$key] = round($totals[$key], 2);
        }

        return $totals;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function warnings(array $rows, array $filters): array
    {
        $warnings = [
            'El CUO usa el código de inventario. En el PLE debe coincidir con el asiento del Libro Diario.',
            'El catálogo se informa como 9 (código propio) porque el sistema no tiene código OSCE. El campo OSCE queda en 16 ceros.',
        ];

        if (strlen((string) $filters['ruc']) !== 11) {
            $warnings[] = 'Ingrese el RUC de 11 dígitos para generar el nombre oficial del TXT.';
        }

        $missingAccount = count(array_filter($rows, fn (array $row) => in_array('sin cuenta contable', $row['warnings'], true)));
        $missingDate = count(array_filter($rows, fn (array $row) => in_array('sin fecha de adquisición', $row['warnings'], true)));
        if ($missingAccount > 0) {
            $warnings[] = $missingAccount.' activo(s) no tienen cuenta contable; el TXT informa 0.';
        }
        if ($missingDate > 0) {
            $warnings[] = $missingDate.' activo(s) no tienen fecha de adquisición; se usa el 01/01 del año.';
        }

        return $warnings;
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

    private function money(float $value): string
    {
        if ($value < 0) {
            return '- '.number_format(abs($value), 2, '.', '');
        }

        return number_format($value, 2, '.', '');
    }

    private function text(?string $value, int $max): string
    {
        $value = trim((string) $value);
        $value = str_replace(['|', '/', '\\'], ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return mb_substr($value !== '' ? $value : '-', 0, $max);
    }

    private function clean(mixed $value): string
    {
        $value = ($value === null || $value === 'null') ? '' : trim((string) $value);

        return $value;
    }
}
