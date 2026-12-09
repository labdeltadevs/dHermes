<?php

namespace App\Console\Commands;

use App\Models\Export;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

#[Signature('exports:prune {--days= : Días de retención del archivo}')]
#[Description('Elimina los archivos de exportación vencidos y sus registros')]
class PruneExports extends Command
{
    public function handle(): int
    {
        $raw = $this->option('days');
        $days = max(1, (int) (is_string($raw) && $raw !== '' ? $raw : config('exports.retention_days')));
        $cutoff = now()->subDays($days);

        $files = 0;
        $rows = 0;

        Export::query()
            ->withoutGlobalScope('tenant')
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where('expires_at', '<', $cutoff)
                    ->orWhere(function (Builder $stale): void {
                        $stale->whereNull('expires_at')->where('created_at', '<', now()->subDay());
                    });
            })
            ->chunkById(100, function (iterable $exports) use (&$files, &$rows): void {
                foreach ($exports as $export) {
                    if ($export->disk !== null && $export->path !== null && Storage::disk($export->disk)->exists($export->path)) {
                        Storage::disk((string) $export->disk)->delete((string) $export->path);
                        $files++;
                    }

                    $export->delete();
                    $rows++;
                }
            });

        $this->info('Exportaciones purgadas: '.$rows.' registros, '.$files.' archivos (corte '.$cutoff->format('d/m/Y H:i').').');

        return self::SUCCESS;
    }
}
