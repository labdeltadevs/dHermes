<?php

namespace App\Actions\Export;

use App\Enums\ExportStatus;
use App\Jobs\GenerateExport;
use App\Models\Export;
use App\Models\User;
use App\Support\Audit\AuditLogger;

/**
 * Vuelve a encolar una exportación existente. Único punto de reintento para
 * la recuperación automática, la solicitud repetida y el botón manual: todo
 * re-encolado deja auditoría.
 */
final class RequeueExport
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Export $export, ?User $actor = null, string $reason = 'manual'): Export
    {
        $export->update([
            'status' => ExportStatus::Queued->value,
            'error' => null,
            'finished_at' => null,
        ]);

        $this->audit->record(
            $export->tenant_id,
            'export.requeued',
            Export::class,
            $export->id,
            ['type' => $export->type->value, 'reason' => $reason],
            $actor,
        );

        GenerateExport::dispatch($export->id);

        return $export;
    }
}
