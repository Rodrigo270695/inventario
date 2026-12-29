<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\AssetSubcategory;
use App\Models\PurchaseItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ReclassifyHuellerosToCategoriaBCommand extends Command
{
    protected $signature = 'assets:reclassify-huelleros-categoria-b
                            {file : Ruta al Excel exportado (columna Código)}
                            {--apply : Guardar cambios. Sin esta opción solo simula}
                            {--keep-codes : Conservar el código actual CAT-DI-xxxxx}';

    protected $description = 'Pasa los huelleros del Excel de CATEGORÍA A - EQUIPOS DIVERSOS a CATEGORÍA B - COMPLEMENTOS DEL ACTIVO DE EQUIPOS DIVERSOS';

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        if (! is_readable($path)) {
            $this->error("No se puede leer el archivo: {$path}");

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $keepCodes = (bool) $this->option('keep-codes');

        try {
            $excelRows = $this->readExcelRows($path);
        } catch (\Throwable $e) {
            $this->error('No se pudo leer el Excel: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($excelRows === []) {
            $this->error('El Excel no tiene códigos para procesar.');

            return self::FAILURE;
        }

        $source = $this->resolveSourceCategory();
        $target = $this->resolveTargetCategory();

        if (! $source || ! $target) {
            $this->error('No se encontraron las categorías de origen o destino.');
            $this->line('Origen esperado: CATEGORÍA A - EQUIPOS DIVERSOS (CAT-DI, activo fijo)');
            $this->line('Destino esperado: CATEGORÍA B - COMPLEMENTOS DEL ACTIVO DE EQUIPOS DIVERSOS (CAT-MDI, activo menor)');
            $this->newLine();
            $this->line('Categorías actuales:');
            foreach (AssetCategory::query()->orderBy('name')->get(['name', 'code', 'type']) as $category) {
                $this->line("  - {$category->name} [{$category->code} / {$category->type}]");
            }

            return self::FAILURE;
        }

        $this->info(($apply ? 'APLICAR' : 'SIMULACIÓN').' | '.$source->name.' ['.$source->code.'] → '.$target->name.' ['.$target->code.']');
        $this->line('Registros en Excel: '.count($excelRows));
        $this->line('Recodificar: '.($keepCodes ? 'no' : 'sí (CAT-DI → '.$target->code.')'));
        $this->newLine();

        $plans = [];
        $errors = [];
        $alreadyDone = 0;
        $reservedCodes = [];

        foreach ($excelRows as $excelRow) {
            $oldCode = $excelRow['code'];
            $asset = Asset::withTrashed()
                ->with(['category', 'model.subcategory', 'brand', 'purchaseItem'])
                ->where('code', $oldCode)
                ->first();

            if (! $asset) {
                $errors[] = "{$oldCode}: no existe en assets.";

                continue;
            }

            if ($asset->trashed()) {
                $errors[] = "{$oldCode}: está eliminado (soft delete).";

                continue;
            }

            $excelSerial = $excelRow['serial'];
            $dbSerial = trim((string) ($asset->serial_number ?? ''));
            if ($excelSerial !== '' && $dbSerial !== '' && strcasecmp($excelSerial, $dbSerial) !== 0) {
                $errors[] = "{$oldCode}: la serie del Excel ({$excelSerial}) no coincide con la BD ({$dbSerial}).";

                continue;
            }

            $currentCategoryId = (string) $asset->category_id;
            $alreadyTarget = $currentCategoryId === (string) $target->id;
            $isSource = $currentCategoryId === (string) $source->id;

            if (! $alreadyTarget && ! $isSource) {
                $errors[] = "{$oldCode}: categoría actual «".($asset->category?->name ?? 'sin categoría').'», se esperaba origen o destino.';

                continue;
            }

            $newCode = $keepCodes
                ? $oldCode
                : $this->nextTargetCode($target->code, $oldCode, $reservedCodes, $asset->id);

            $reservedCodes[$newCode] = $asset->id;

            $needsChange = ! $alreadyTarget
                || $asset->code !== $newCode
                || (string) ($asset->model?->subcategory?->asset_category_id ?? '') !== (string) $target->id;

            if (! $needsChange) {
                $alreadyDone++;
                $this->line("  Ya reclasificado: {$oldCode}");

                continue;
            }

            $plans[] = [
                'asset' => $asset,
                'old_code' => $oldCode,
                'new_code' => $newCode,
                'serial' => $dbSerial !== '' ? $dbSerial : $excelSerial,
                'model_name' => $asset->model?->name,
                'brand_id' => $asset->brand_id ?: $asset->model?->brand_id,
                'purchase_item_id' => $asset->purchase_item_id,
            ];

            $this->line("  {$oldCode} → {$newCode} | serie {$dbSerial} | ".($asset->model?->name ?? 'sin modelo'));
        }

        $this->newLine();
        $this->info('Listos para cambiar: '.count($plans));
        $this->line("Ya estaban en destino: {$alreadyDone}");
        $this->line('Errores: '.count($errors));

        if ($errors !== []) {
            $this->newLine();
            $this->warn('Errores:');
            foreach ($errors as $error) {
                $this->line("  - {$error}");
            }
        }

        if ($plans === []) {
            return $errors === [] ? self::SUCCESS : self::FAILURE;
        }

        if (! $apply) {
            $this->newLine();
            $this->comment('Simulación terminada. No se guardó nada. Para aplicar, vuelve a ejecutar con --apply');

            return $errors === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($errors !== []) {
            $this->error('Hay errores. No se aplicó ningún cambio.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($plans, $target): void {
            $subcategory = $this->resolveOrCreateTargetSubcategory($target);
            $modelMap = [];

            foreach ($plans as $plan) {
                /** @var Asset $asset */
                $asset = $plan['asset'];
                $modelId = $asset->model_id;

                if ($asset->model && $plan['brand_id'] && $plan['model_name']) {
                    $mapKey = $plan['brand_id'].'|'.mb_strtolower((string) $plan['model_name']);
                    if (! isset($modelMap[$mapKey])) {
                        $modelMap[$mapKey] = $this->resolveOrCreateTargetModel(
                            (string) $plan['brand_id'],
                            $subcategory->id,
                            (string) $plan['model_name']
                        );
                    }
                    $modelId = $modelMap[$mapKey];
                }

                $notes = trim((string) ($asset->notes ?? ''));
                $stamp = 'Reclasificado de '.$plan['old_code'].' / Categoría A a '.$plan['new_code'].' / Categoría B el '.now()->format('Y-m-d H:i');
                if ($notes === '') {
                    $notes = $stamp;
                } elseif (! str_contains($notes, 'Reclasificado de '.$plan['old_code'])) {
                    $notes .= "\n".$stamp;
                }

                $asset->update([
                    'code' => $plan['new_code'],
                    'category_id' => $target->id,
                    'model_id' => $modelId,
                    'depreciation_rate' => 0,
                    'notes' => $notes,
                ]);
            }

            $this->reclassifyExclusivePurchaseItems($plans, $target, $subcategory);
        });

        $this->newLine();
        $this->info('Cambios aplicados: '.count($plans).' activos.');
        $this->comment('Reimprime las etiquetas: el código de barras cambió.');

        return self::SUCCESS;
    }

    /**
     * @return list<array{code: string, serial: string}>
     */
    private function readExcelRows(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $highestColumn = $sheet->getHighestDataColumn();
        $highestRow = $sheet->getHighestDataRow();

        $headers = [];
        for ($col = 1; $col <= \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn); $col++) {
            $val = $sheet->getCell([$col, 1])->getValue();
            if ($val !== null && trim((string) $val) !== '') {
                $headers[$col] = $this->normalizeHeader((string) $val);
            }
        }

        $codeCol = array_search('codigo', $headers, true);
        $serialCol = array_search('serie', $headers, true);

        if ($codeCol === false) {
            throw new \RuntimeException('No se encontró la columna Código.');
        }

        $rows = [];
        $seen = [];

        for ($row = 2; $row <= $highestRow; $row++) {
            $code = trim((string) $sheet->getCell([(int) $codeCol, $row])->getValue());
            if ($code === '') {
                continue;
            }

            if (isset($seen[$code])) {
                throw new \RuntimeException("Código duplicado en el Excel: {$code}");
            }
            $seen[$code] = true;

            $serial = '';
            if ($serialCol !== false) {
                $serial = trim((string) $sheet->getCell([(int) $serialCol, $row])->getValue());
            }

            $rows[] = [
                'code' => $code,
                'serial' => $serial,
            ];
        }

        return $rows;
    }

    private function normalizeHeader(string $header): string
    {
        $h = mb_strtolower(trim($header));
        $h = str_replace(['ó', 'í', 'é', 'á', 'ú', 'ñ'], ['o', 'i', 'e', 'a', 'u', 'n'], $h);
        $h = preg_replace('/\s+/', '_', $h) ?? $h;
        $h = str_replace(['(*)', '*', '.', '°'], ['', '', '_', ''], $h);
        $h = trim($h, '_');

        return match ($h) {
            'n_serie', 'n_de_serie', 'no_de_serie', 'numero_de_serie' => 'serie',
            'codigo_de_activo' => 'codigo',
            default => $h,
        };
    }

    private function resolveSourceCategory(): ?AssetCategory
    {
        $categories = AssetCategory::query()->where('is_active', true)->get();

        $exact = $categories->first(function (AssetCategory $category): bool {
            $name = $this->normalizeText($category->name);

            return $category->type === 'fixed_asset'
                && str_contains($name, 'EQUIPOS DIVERSOS')
                && ! str_contains($name, 'COMPLEMENTO')
                && ! str_contains($name, 'MANT');
        });

        if ($exact) {
            return $exact;
        }

        return $categories->first(function (AssetCategory $category): bool {
            return strtoupper((string) $category->code) === 'CAT-DI'
                && $category->type === 'fixed_asset';
        });
    }

    private function resolveTargetCategory(): ?AssetCategory
    {
        $categories = AssetCategory::query()->where('is_active', true)->get();

        $exact = $categories->first(function (AssetCategory $category): bool {
            $name = $this->normalizeText($category->name);

            return str_contains($name, 'COMPLEMENTO')
                && str_contains($name, 'DIVERSOS')
                && ($category->type === 'minor_asset' || str_starts_with($name, 'CATEGORIA B'));
        });

        if ($exact) {
            return $exact;
        }

        return $categories->first(function (AssetCategory $category): bool {
            return strtoupper((string) $category->code) === 'CAT-MDI'
                && $category->type === 'minor_asset';
        });
    }

    /**
     * @param  array<string, string>  $reservedCodes
     */
    private function nextTargetCode(string $targetCategoryCode, string $oldCode, array $reservedCodes, string $assetId): string
    {
        $suffix = '00001';
        if (preg_match('/(\d+)$/', $oldCode, $matches) === 1) {
            $suffix = str_pad($matches[1], 5, '0', STR_PAD_LEFT);
        }

        $candidate = $targetCategoryCode.'-'.$suffix;
        if ($this->codeIsAvailable($candidate, $assetId, $reservedCodes)) {
            return $candidate;
        }

        $next = 1;
        $lastCode = Asset::withTrashed()
            ->where('code', 'like', $targetCategoryCode.'-%')
            ->orderByDesc('code')
            ->value('code');

        if (is_string($lastCode) && preg_match('/(\d+)$/', $lastCode, $matches) === 1) {
            $next = ((int) $matches[1]) + 1;
        }

        while (true) {
            $candidate = $targetCategoryCode.'-'.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
            if ($this->codeIsAvailable($candidate, $assetId, $reservedCodes)) {
                return $candidate;
            }
            $next++;
        }
    }

    /**
     * @param  array<string, string>  $reservedCodes
     */
    private function codeIsAvailable(string $code, string $assetId, array $reservedCodes): bool
    {
        if (isset($reservedCodes[$code]) && $reservedCodes[$code] !== $assetId) {
            return false;
        }

        return ! Asset::withTrashed()
            ->where('code', $code)
            ->where('id', '!=', $assetId)
            ->exists();
    }

    private function resolveOrCreateTargetSubcategory(AssetCategory $target): AssetSubcategory
    {
        $existing = AssetSubcategory::query()
            ->where('asset_category_id', $target->id)
            ->where(function ($query): void {
                $query->whereRaw('UPPER(name) = ?', ['HUELLERO'])
                    ->orWhereRaw('UPPER(name) = ?', ['HUELLEROS']);
            })
            ->first();

        if ($existing) {
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return $existing;
        }

        return AssetSubcategory::query()->create([
            'asset_category_id' => $target->id,
            'name' => 'HUELLERO',
            'code' => 'HUELLERO',
            'is_active' => true,
        ]);
    }

    private function resolveOrCreateTargetModel(string $brandId, string $subcategoryId, string $modelName): string
    {
        $existing = AssetModel::withTrashed()
            ->where('brand_id', $brandId)
            ->where('subcategory_id', $subcategoryId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($modelName)])
            ->first();

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return $existing->id;
        }

        return AssetModel::query()->create([
            'brand_id' => $brandId,
            'subcategory_id' => $subcategoryId,
            'name' => $modelName,
            'is_active' => true,
        ])->id;
    }

    /**
     * @param  list<array<string, mixed>>  $plans
     */
    private function reclassifyExclusivePurchaseItems(array $plans, AssetCategory $target, AssetSubcategory $subcategory): void
    {
        $purchaseItemIds = collect($plans)
            ->pluck('purchase_item_id')
            ->filter()
            ->unique()
            ->values();

        $batchAssetIds = collect($plans)->map(fn (array $plan) => $plan['asset']->id)->all();

        foreach ($purchaseItemIds as $purchaseItemId) {
            $foreignAssets = Asset::withTrashed()
                ->where('purchase_item_id', $purchaseItemId)
                ->whereNotIn('id', $batchAssetIds)
                ->exists();

            if ($foreignAssets) {
                $this->warn("Ítem de compra {$purchaseItemId}: también lo usan otros activos; no se cambió su categoría.");

                continue;
            }

            PurchaseItem::query()->whereKey($purchaseItemId)->update([
                'asset_category_id' => $target->id,
                'asset_subcategory_id' => $subcategory->id,
            ]);
        }
    }

    private function normalizeText(string $value): string
    {
        return Str::upper(Str::ascii(trim($value)));
    }
}
