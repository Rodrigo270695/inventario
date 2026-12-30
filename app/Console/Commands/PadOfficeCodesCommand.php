<?php

namespace App\Console\Commands;

use App\Models\Office;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PadOfficeCodesCommand extends Command
{
    protected $signature = 'offices:pad-codes
                            {--apply : Guardar cambios. Sin esta opción solo simula}';

    protected $description = 'Completa a 4 dígitos los códigos numéricos de oficina. Conserva TEX y códigos ya padded.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $offices = Office::withTrashed()->orderBy('name')->get(['id', 'name', 'code', 'zonal_id', 'deleted_at']);

        $plans = [];
        $skipped = [];

        foreach ($offices as $office) {
            $current = strtoupper(trim((string) $office->code));

            if ($current === '') {
                $skipped[] = "{$office->name}: sin código";

                continue;
            }

            if ($current === 'TEX' || ! ctype_digit($current)) {
                $skipped[] = "{$office->name}: se conserva {$current}";

                continue;
            }

            $padded = str_pad($current, 4, '0', STR_PAD_LEFT);

            if ($padded === $current) {
                $skipped[] = "{$office->name}: ya está {$current}";

                continue;
            }

            $plans[] = [
                'office' => $office,
                'from' => $current,
                'to' => $padded,
            ];

            $this->line("  {$office->name}: {$current} → {$padded}");
        }

        $this->newLine();
        $this->info(($apply ? 'APLICAR' : 'SIMULACIÓN').' | oficinas a actualizar: '.count($plans));
        $this->line('Sin cambio: '.count($skipped));

        foreach ($skipped as $line) {
            $this->line("  - {$line}");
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
}
