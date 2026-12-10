<?php

namespace App\Queries;

use App\Enums\CollectionStatus;
use App\Models\CollectionEvent;
use App\Models\CollectionEventInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

final class PendingCollectionQuery
{
    /**
     * Importes de cobros aún no conciliados por factura: pendientes o aceptados
     * automáticamente sin DocNum. Usa las líneas del bloque y, para registros
     * anteriores a ellas, la factura principal del evento.
     *
     * @param  list<string>  $invoiceIds
     * @return array<string, float>
     */
    public function amountsByInvoice(array $invoiceIds, string $tenantId): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $amounts = array_fill_keys($invoiceIds, 0.0);

        $condition = $this->unreconciledCondition($tenantId);

        $lineRows = CollectionEventInvoice::query()
            ->withoutGlobalScope('tenant')
            ->where('collection_event_invoices.tenant_id', $tenantId)
            ->whereIn('collection_event_invoices.invoice_id', $invoiceIds)
            ->whereHas('collectionEvent', $condition)
            ->selectRaw('collection_event_invoices.invoice_id AS invoice_id, SUM(collection_event_invoices.amount) AS total')
            ->groupBy('collection_event_invoices.invoice_id')
            ->get();

        foreach ($lineRows as $row) {
            $attributes = $row->getAttributes();
            $invoiceId = $attributes['invoice_id'] ?? null;

            if (is_string($invoiceId) && $invoiceId !== '') {
                $amounts[$invoiceId] = (float) ($attributes['total'] ?? 0);
            }
        }

        $fallbackRows = CollectionEvent::query()
            ->withoutGlobalScope('tenant')
            ->where('collection_events.tenant_id', $tenantId)
            ->whereIn('collection_events.invoice_id', $invoiceIds)
            ->whereDoesntHave('invoiceLines')
            ->where($condition)
            ->selectRaw('collection_events.invoice_id AS invoice_id, SUM(collection_events.amount) AS total')
            ->groupBy('collection_events.invoice_id')
            ->get();

        foreach ($fallbackRows as $row) {
            $attributes = $row->getAttributes();
            $invoiceId = $attributes['invoice_id'] ?? null;

            if (is_string($invoiceId) && $invoiceId !== '') {
                $amounts[$invoiceId] = ($amounts[$invoiceId] ?? 0.0) + (float) ($attributes['total'] ?? 0);
            }
        }

        return $amounts;
    }

    /**
     * Cobros aún no conciliados que tocan alguna de las facturas indicadas,
     * con las líneas limitadas a esas facturas. Ordenados de más reciente a
     * más antiguo.
     *
     * @param  list<string>  $invoiceIds
     * @return Collection<int, CollectionEvent>
     */
    public function eventsForInvoices(array $invoiceIds, string $tenantId): Collection
    {
        if ($invoiceIds === []) {
            return collect();
        }

        $condition = $this->unreconciledCondition($tenantId);

        $constrainLineRelation = function (HasMany $query) use ($invoiceIds, $tenantId): void {
            $query->withoutGlobalScope('tenant')
                ->where('collection_event_invoices.tenant_id', $tenantId)
                ->whereIn('collection_event_invoices.invoice_id', $invoiceIds);
        };

        $constrainLineBuilder = function (Builder $query) use ($invoiceIds, $tenantId): void {
            $query->withoutGlobalScope('tenant')
                ->where('collection_event_invoices.tenant_id', $tenantId)
                ->whereIn('collection_event_invoices.invoice_id', $invoiceIds);
        };

        $viaLines = CollectionEvent::query()
            ->withoutGlobalScope('tenant')
            ->where($condition)
            ->whereHas('invoiceLines', $constrainLineBuilder)
            ->with(['invoiceLines' => $constrainLineRelation])
            ->orderByDesc('collection_events.collected_on')
            ->orderByDesc('collection_events.created_at')
            ->orderByDesc('collection_events.id')
            ->get();

        $fallback = CollectionEvent::query()
            ->withoutGlobalScope('tenant')
            ->where($condition)
            ->whereIn('collection_events.invoice_id', $invoiceIds)
            ->whereDoesntHave('invoiceLines')
            ->orderByDesc('collection_events.collected_on')
            ->orderByDesc('collection_events.created_at')
            ->orderByDesc('collection_events.id')
            ->get();

        $fallback->each(fn (CollectionEvent $event): CollectionEvent => $event->setRelation('invoiceLines', collect()));

        return $viaLines
            ->concat($fallback)
            ->sort(function (CollectionEvent $left, CollectionEvent $right): int {
                $leftDate = $left->collected_on->timestamp;
                $rightDate = $right->collected_on->timestamp;

                if ($leftDate !== $rightDate) {
                    return $rightDate <=> $leftDate;
                }

                $leftCreated = $left->created_at->timestamp;
                $rightCreated = $right->created_at->timestamp;

                if ($leftCreated !== $rightCreated) {
                    return $rightCreated <=> $leftCreated;
                }

                return strcmp($right->id, $left->id);
            })
            ->values();
    }

    /**
     * @return \Closure(Builder<CollectionEvent>): void
     */
    private function unreconciledCondition(string $tenantId): \Closure
    {
        return function (Builder $query) use ($tenantId): void {
            $query->where('collection_events.tenant_id', $tenantId)
                ->where(function (Builder $query): void {
                    $query->where('collection_events.status', CollectionStatus::Pending->value)
                        ->orWhere(function (Builder $query): void {
                            $query->where('collection_events.status', CollectionStatus::Accepted->value)
                                ->whereNull('collection_events.erp_docnum');
                        });
                });
        };
    }
}
