<?php

namespace App\Console\Commands;

use App\Models\Office;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PadOfficeCodesCommand extends Command
{
    protected $signature = 'offices:pad-codes
                            {--apply : Guardar cambios. Sin esta opción solo simula}';

    protected $description = 'Actualiza los códigos de oficina al correlativo oficial de inventario 2026.';

    /**
     * Códigos oficiales por nombre de oficina/PDV.
     *
     * @var array<string, string>
     */
    private const OFFICIAL_CODES = [
        'FQ MALL TRUJILLO' => '0001',
        'FQ CHACHAPOYA' => '0002',
        'FQ CHACHAPOYAS' => '0002',
        'FQ CC QUINDE' => '0003',
        'FQ CC EL QUINDE' => '0003',
        'FQ SAN JOSE' => '0006',
        'FQ SAN JOSE 1' => '0006',
        'AD JAEN' => '0007',
        'AD CHICLAYO' => '0027',
        'AD TARAPOTO' => '0028',
        'AD IQUITOS' => '0029',
        'FQ LARCO' => '0030',
        'FQ CHIMBOTE' => '0031',
        'AD TRUJILLO' => '0034',
        'AD CAJAMARCA' => '0035',
        'AD TUMBES' => '0037',
        'AD PIURA' => '0038',
        'OF PRINCIPAL LIMA' => '0009',
        'AD LIMA NORTE' => '0046',
        'FQ LARCO 2' => 'TEX',
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $offices = Office::query()->orderBy('name')->get(['id', 'name', 'code', 'zonal_id']);

        $plans = [];
        $unchanged = [];
        $unmapped = [];

        foreach ($offices as $office) {
            $current = strtoupper(trim((string) $office->code));
            $target = $this->officialCodeFor((string) $office->name);

            if ($target === null) {
                $unmapped[] = "{$office->name}: {$current} (no está en la tabla oficial)";

                continue;
            }

            if ($current === $target) {
                $unchanged[] = "{$office->name}: ya está {$target}";

                continue;
            }

            $plans[] = [
                'office' => $office,
                'from' => $current !== '' ? $current : 'SIN CODIGO',
                'to' => $target,
            ];

            $this->line("  {$office->name}: ".($current !== '' ? $current : 'SIN CODIGO')." → {$target}");
        }

        $this->newLine();
        $this->info(($apply ? 'APLICAR' : 'SIMULACIÓN').' | oficinas a actualizar: '.count($plans));
        $this->line('Ya correctas: '.count($unchanged));
        $this->line('Fuera de tabla: '.count($unmapped));

        foreach ($unchanged as $line) {
            $this->line("  - {$line}");
        }

        foreach ($unmapped as $line) {
            $this->warn("  - {$line}");
        }

        if ($plans === []) {
            return self::SUCCESS;
        }

        if (! $apply) {
            $this->newLine();
            $this->comment('Simulación terminada. No se guardó nada. Para aplicar, vuelve a ejecutar con --apply');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($plans): void {
            foreach ($plans as $plan) {
                $plan['office']->update(['code' => $plan['to']]);
            }
        });

        $this->newLine();
        $this->info('Códigos de oficina actualizados: '.count($plans));

        return self::SUCCESS;
    }

    private function officialCodeFor(string $officeName): ?string
    {
        $normalized = $this->normalizeName($officeName);

        return self::OFFICIAL_CODES[$normalized] ?? null;
    }

    private function normalizeName(string $name): string
    {
        $normalized = Str::upper(Str::ascii(trim($name)));
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

        return $normalized;
    }
}
