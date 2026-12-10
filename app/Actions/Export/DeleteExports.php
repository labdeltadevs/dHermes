<?php

namespace App\Actions\Export;

use App\Enums\ExportStatus;
use App\Models\Export;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Borra las exportaciones terminadas o fallidas del usuario en la empresa
 * activa. Las que siguen en cola o generándose quedan intactas para no
 * dejar archivos huérfanos ni romper el worker que las está procesando.
 */
final class DeleteExports
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{deleted: int, files: int}
     */
    public function handle(User $actor): array
    {
        Gate::forUser($actor)->authorize('deleteAny', Export::class);

        $tenantId = app(CurrentTenant::class)->requireId();

        $deleted = 0;
        $files = 0;

        Export::query()
            ->where('user_id', $actor->id)
            ->whereIn('status', [ExportStatus::Done->value, ExportStatus::Failed->value])
            ->chunkById(100, function (iterable $exports) use ($tenantId, $actor, &$deleted, &$files): void {
                foreach ($exports as $export) {
                    if ($export->disk !== null && $export->path !== null && Storage::disk($export->disk)->exists($export->path)) {
                        Storage::disk((string) $export->disk)->delete((string) $export->path);
                        $files++;
                    }

                    $this->audit->record(
                        $tenantId,
                        'export.deleted',
                        Export::class,
                        $export->id,
                        ['type' => $export->type->value, 'file_name' => $export->file_name],
                        $actor,
                    );

                    $export->delete();
                    $deleted++;
                }
            });

        return ['deleted' => $deleted, 'files' => $files];
    }
}
