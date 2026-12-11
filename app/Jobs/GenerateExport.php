<?php

namespace App\Jobs;

use App\Enums\ExportStatus;
use App\Models\Export;
use App\Models\User;
use App\Notifications\ExportFailed;
use App\Notifications\ExportReady;
use App\Support\Audit\AuditLogger;
use App\Support\Collection\CollectionReportFilters;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Genera el archivo de una exportación en un worker. Restaura la empresa del
 * pedido porque el job corre sin sesión HTTP y vuelve a autorizar al usuario:
 * si perdió acceso, el archivo no se produce.
 */
final class GenerateExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $exportId)
    {
        $this->onQueue('exports');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('export:'.$this->exportId))->expireAfter($this->timeout + 60)];
    }

    public function handle(): void
    {
        $export = Export::query()
            ->withoutGlobalScope('tenant')
            ->find($this->exportId);

        if (! $export instanceof Export || $export->status !== ExportStatus::Queued) {
            return;
        }

        $previousTenantId = app(CurrentTenant::class)->id();
        app(CurrentTenant::class)->set($export->tenant_id);

        try {
            $actor = User::query()->find($export->user_id);

            if (! $this->stillAllowed($actor, $export)) {
                $this->markFailed($export, 'Ya no tienes acceso a esta empresa para generar la exportación.');

                return;
            }

            $export->update(['status' => ExportStatus::Processing->value]);

            $filters = $this->filters($export);
            $exporter = app($export->type->exporter());
            $contents = $exporter->generate($actor, $filters);
            $disk = (string) config('exports.disk');
            $path = 'exports/'.$export->tenant_id.'/'.$export->id.'.'.$export->type->extension();

            Storage::disk($disk)->put($path, $contents);

            $export->update([
                'status' => ExportStatus::Done->value,
                'disk' => $disk,
                'path' => $path,
                'file_name' => $exporter->fileName($filters, $contents),
                'checksum' => hash('sha256', $contents),
                'size_bytes' => strlen($contents),
                'error' => null,
                'finished_at' => now(),
                'expires_at' => now()->addDays(max(1, (int) config('exports.retention_days'))),
            ]);

            app(AuditLogger::class)->record(
                $export->tenant_id,
                'export.generated',
                Export::class,
                $export->id,
                [
                    'type' => $export->type->value,
                    'file_name' => $export->file_name,
                    'checksum' => $export->checksum,
                    'size_bytes' => $export->size_bytes,
                ],
                $actor,
            );

            $actor->notify(new ExportReady($export->refresh(), $export->tenant?->name));
        } finally {
            app(CurrentTenant::class)->set($previousTenantId);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $export = Export::query()
            ->withoutGlobalScope('tenant')
            ->find($this->exportId);

        if (! $export instanceof Export || $export->status === ExportStatus::Done) {
            return;
        }

        $previousTenantId = app(CurrentTenant::class)->id();
        app(CurrentTenant::class)->set($export->tenant_id);

        try {
            $message = trim($exception->getMessage());

            $this->markFailed(
                $export,
                $message !== '' ? $message : 'No fue posible generar el archivo.',
            );
        } finally {
            app(CurrentTenant::class)->set($previousTenantId);
        }
    }

    private function stillAllowed(?User $actor, Export $export): bool
    {
        if (! $actor instanceof User || ! $actor->active) {
            return false;
        }

        $membership = $actor->membershipFor($export->tenant_id);

        if ($membership === null || ! $membership->active) {
            return false;
        }

        return Gate::forUser($actor)->allows('download', $export);
    }

    /**
     * @return array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}
     */
    private function filters(Export $export): array
    {
        $stored = $export->filters;

        // Se renormaliza igual que una petición web para ignorar valores inválidos.
        return CollectionReportFilters::fromRequest(
            Request::create('/cobranzas/reportes', 'GET', $stored),
        );
    }

    private function markFailed(Export $export, string $reason): void
    {
        $export->update([
            'status' => ExportStatus::Failed->value,
            'error' => mb_substr($reason, 0, 500),
            'finished_at' => now(),
        ]);

        $actor = User::query()->find($export->user_id);

        app(AuditLogger::class)->record(
            $export->tenant_id,
            'export.failed',
            Export::class,
            $export->id,
            ['type' => $export->type->value, 'reason' => $reason],
            $actor,
        );

        $actor?->notify(new ExportFailed($export->refresh(), $export->tenant?->name));
    }
}
