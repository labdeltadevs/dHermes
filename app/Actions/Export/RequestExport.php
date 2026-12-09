<?php

namespace App\Actions\Export;

use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Jobs\GenerateExport;
use App\Models\Export;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Registra el pedido de un archivo y lo manda a la cola. Nunca genera nada en
 * la petición HTTP: la pantalla responde y el worker hace el trabajo pesado.
 */
final class RequestExport
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function handle(User $actor, ExportType $type, array $filters): Export
    {
        Gate::forUser($actor)->authorize('create', Export::class);

        $tenantId = app(CurrentTenant::class)->requireId();

        $pending = Export::query()
            ->where('user_id', $actor->id)
            ->where('type', $type->value)
            ->active()
            ->orderByDesc('created_at')
            ->get();

        $repeated = $pending->first(fn (Export $export): bool => $export->matchesFilters($filters));

        if ($repeated instanceof Export) {
            return $repeated;
        }

        $limit = max(1, (int) config('exports.max_pending_per_user'));

        if ($pending->count() >= $limit) {
            throw ValidationException::withMessages([
                'export' => 'Tienes '.$pending->count().' exportaciones pendientes. Espera a que terminen antes de pedir otra.',
            ]);
        }

        $export = DB::transaction(function () use ($actor, $tenantId, $type, $filters): Export {
            $export = Export::create([
                'tenant_id' => $tenantId,
                'user_id' => $actor->id,
                'type' => $type->value,
                'status' => ExportStatus::Queued->value,
                'filters' => $filters,
            ]);

            $this->audit->record(
                $tenantId,
                'export.requested',
                Export::class,
                $export->id,
                ['type' => $type->value, 'filters' => $filters],
                $actor,
            );

            return $export;
        });

        GenerateExport::dispatch($export->id);

        return $export;
    }
}
