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
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly RequeueExport $requeue,
    ) {}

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
            $this->recoverAbandoned($repeated, $actor);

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

    /**
     * Una exportación repetida que lleva tiempo en cola y ya no tiene job no
     * la va a recoger ningún worker: se reencola una sola vez en lugar de
     * devolverla tal cual y bloquear al usuario hasta agotar sus cupos.
     */
    private function recoverAbandoned(Export $export, User $actor): void
    {
        if ($export->status !== ExportStatus::Queued) {
            return;
        }

        $createdAt = $export->created_at;

        if ($createdAt === null) {
            return;
        }

        $graceMinutes = max(1, (int) config('exports.recover_grace_minutes', 3));

        if (! $createdAt->lt(now()->subMinutes($graceMinutes))) {
            return;
        }

        if ($export->hasPendingJob()) {
            return;
        }

        $this->requeue->handle($export, $actor, 'requested_again');
    }
}
