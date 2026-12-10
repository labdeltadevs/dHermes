<?php

namespace App\Console\Commands;

use App\Actions\Export\RequeueExport;
use App\Enums\ExportStatus;
use App\Models\Export;
use App\Models\User;
use App\Notifications\ExportFailed;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('exports:recover {--dry-run : Solo muestra lo que haría, sin escribir}')]
#[Description('Recupera exportaciones abandonadas en cola y marca las interrumpidas como fallidas')]
class RecoverExports extends Command
{
    private const string INTERRUPTED_REASON = 'La generación se interrumpió. Vuelve a intentarlo.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $graceMinutes = max(1, (int) config('exports.recover_grace_minutes', 3));
        $staleMinutes = max(1, (int) config('exports.stale_processing_minutes', 15));
        $now = now();

        $requeued = 0;
        $interrupted = 0;

        // En cola pero sin job: el worker murió o el job se perdió. Sin
        // recuperación ocuparía uno de los cupos pendientes para siempre.
        Export::query()
            ->withoutGlobalScope('tenant')
            ->where('status', ExportStatus::Queued->value)
            ->where('created_at', '<', $now->copy()->subMinutes($graceMinutes))
            ->chunkById(100, function (iterable $exports) use (&$requeued, $dryRun): void {
                foreach ($exports as $export) {
                    if ($export->hasPendingJob()) {
                        continue;
                    }

                    $requeued++;

                    if (! $dryRun) {
                        app(RequeueExport::class)->handle($export, null, 'recovered');
                    }
                }
            });

        // Generando pero sin movimiento: el proceso murió a mitad de camino.
        Export::query()
            ->withoutGlobalScope('tenant')
            ->where('status', ExportStatus::Processing->value)
            ->where('updated_at', '<', $now->copy()->subMinutes($staleMinutes))
            ->chunkById(100, function (iterable $exports) use (&$interrupted, $dryRun): void {
                foreach ($exports as $export) {
                    $interrupted++;

                    if (! $dryRun) {
                        $this->markInterrupted($export);
                    }
                }
            });

        $this->info('Exportaciones re-encoladas: '.$requeued.'. Interrumpidas marcadas: '.$interrupted.($dryRun ? ' (simulación)' : '.'));

        return self::SUCCESS;
    }

    private function markInterrupted(Export $export): void
    {
        $previousTenantId = app(CurrentTenant::class)->id();
        app(CurrentTenant::class)->set($export->tenant_id);

        try {
            $export->update([
                'status' => ExportStatus::Failed->value,
                'error' => self::INTERRUPTED_REASON,
                'finished_at' => now(),
            ]);

            $actor = User::query()->find($export->user_id);

            app(AuditLogger::class)->record(
                $export->tenant_id,
                'export.interrupted',
                Export::class,
                $export->id,
                ['type' => $export->type->value, 'reason' => self::INTERRUPTED_REASON],
                $actor,
            );

            $actor?->notify(new ExportFailed($export->refresh(), $export->tenant?->name));
        } finally {
            app(CurrentTenant::class)->set($previousTenantId);
        }
    }
}
