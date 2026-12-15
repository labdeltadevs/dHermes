<?php

namespace App\Queries;

use App\Models\DeliveryNoteInvoice;
use App\Models\ErpDeliveryNote;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

final class DeliveryNoteCatalogQuery
{
    public const DEFAULT_LIMIT = 8;

    /**
     * Busca notas de remisión del catálogo ERP para una factura concreta.
     *
     * @return Collection<int, ErpDeliveryNote>
     */
    public function searchForInvoice(string $tenantId, string $term, ?Invoice $invoice, int $limit = self::DEFAULT_LIMIT): Collection
    {
        $customerIds = $invoice !== null ? [(string) $invoice->customer_id] : [];

        return $this->search($tenantId, $term, $invoice?->id, $customerIds, $limit);
    }

    /**
     * Busca notas de remisión del catálogo ERP para un conjunto de clientes
     * (cobro flash). Sin clientes indicados busca en toda la empresa.
     *
     * @param  list<string>  $customerIds
     * @return Collection<int, ErpDeliveryNote>
     */
    public function searchForCustomers(string $tenantId, string $term, array $customerIds, int $limit = self::DEFAULT_LIMIT): Collection
    {
        $customerIds = array_values(array_filter($customerIds, fn (string $id): bool => $id !== ''));

        return $this->search($tenantId, $term, null, $customerIds, $limit);
    }

    /**
     * Busca notas activas del catálogo cuyo número contiene los dígitos
     * escritos (insensible a ceros a la izquierda en la coincidencia exacta).
     * Excluye las canceladas y las ya asignadas a otra factura en
     * `invoice_delivery_notes`; las vinculadas a la factura indicada se
     * ordenan primero.
     *
     * @param  list<string>  $customerIds
     * @return Collection<int, ErpDeliveryNote>
     */
    public function search(string $tenantId, string $term, ?string $invoiceId = null, array $customerIds = [], int $limit = self::DEFAULT_LIMIT): Collection
    {
        $digits = preg_replace('/\D+/', '', trim($term)) ?? '';
        $digits = mb_substr($digits, 0, 32);

        if ($digits === '' || $tenantId === '') {
            return collect();
        }

        $customerIds = array_values(array_filter($customerIds, fn (string $id): bool => $id !== ''));

        $query = ErpDeliveryNote::query()
            ->withoutGlobalScope('tenant')
            ->where('delivery_notes.tenant_id', $tenantId)
            ->where('delivery_notes.cancelled', false)
            ->where('delivery_notes.number', 'like', '%'.$digits.'%')
            ->with(['customer' => function (BelongsTo $query): void {
                $query->withoutGlobalScope('tenant');
            }])
            ->when($customerIds !== [], fn (Builder $builder): Builder => $builder->whereIn('delivery_notes.customer_id', $customerIds))
            ->whereNotExists(function ($exists) use ($tenantId, $invoiceId): void {
                $exists->from('invoice_delivery_notes')
                    ->whereColumn('invoice_delivery_notes.tenant_id', 'delivery_notes.tenant_id')
                    ->whereColumn('invoice_delivery_notes.number', 'delivery_notes.number')
                    ->where('invoice_delivery_notes.tenant_id', $tenantId);

                if ($invoiceId !== null && $invoiceId !== '') {
                    $exists->where('invoice_delivery_notes.invoice_id', '!=', $invoiceId);
                }
            })
            ->orderByDesc('delivery_notes.doc_date')
            ->orderBy('delivery_notes.number')
            ->limit(50)
            ->get(['id', 'tenant_id', 'docentry', 'number', 'customer_id', 'doc_date', 'cancelled', 'synced_at']);

        $linkedIds = $invoiceId !== null && $invoiceId !== ''
            ? DeliveryNoteInvoice::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('invoice_id', $invoiceId)
                ->pluck('delivery_note_id')
                ->all()
            : [];

        $trimmedTerm = ltrim($digits, '0');

        return $query
            ->sort(function (ErpDeliveryNote $left, ErpDeliveryNote $right) use ($linkedIds, $trimmedTerm): int {
                $leftLinked = in_array($left->id, $linkedIds, true) ? 0 : 1;
                $rightLinked = in_array($right->id, $linkedIds, true) ? 0 : 1;

                if ($leftLinked !== $rightLinked) {
                    return $leftLinked <=> $rightLinked;
                }

                $leftExact = ltrim($left->number, '0') === $trimmedTerm ? 0 : 1;
                $rightExact = ltrim($right->number, '0') === $trimmedTerm ? 0 : 1;

                if ($leftExact !== $rightExact) {
                    return $leftExact <=> $rightExact;
                }

                $leftPrefix = str_starts_with(ltrim($left->number, '0'), $trimmedTerm) ? 0 : 1;
                $rightPrefix = str_starts_with(ltrim($right->number, '0'), $trimmedTerm) ? 0 : 1;

                if ($leftPrefix !== $rightPrefix) {
                    return $leftPrefix <=> $rightPrefix;
                }

                $leftDate = $left->doc_date instanceof \DateTimeInterface ? $left->doc_date->timestamp : 0;
                $rightDate = $right->doc_date instanceof \DateTimeInterface ? $right->doc_date->timestamp : 0;

                if ($leftDate !== $rightDate) {
                    return $rightDate <=> $leftDate;
                }

                return strcmp($left->number, $right->number);
            })
            ->take(max(1, $limit))
            ->values();
    }

    /**
     * Indica si el número existe en el catálogo ERP (coincidencia exacta
     * insensible a ceros a la izquierda), sin excluir notas ya asignadas.
     *
     * @param  list<string>  $customerIds
     */
    public function findExact(string $tenantId, string $number, array $customerIds = []): ?ErpDeliveryNote
    {
        $digits = preg_replace('/\D+/', '', trim($number)) ?? '';

        if ($digits === '') {
            return null;
        }

        $customerIds = array_values(array_filter($customerIds, fn (string $id): bool => $id !== ''));

        $candidates = ErpDeliveryNote::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('cancelled', false)
            ->when($customerIds !== [], fn (Builder $builder): Builder => $builder->whereIn('customer_id', $customerIds))
            ->where('number', 'like', '%'.$digits.'%')
            ->orderByDesc('doc_date')
            ->limit(50)
            ->get();

        $trimmed = ltrim($digits, '0');

        return $candidates->first(fn (ErpDeliveryNote $note): bool => ltrim($note->number, '0') === $trimmed);
    }

    /**
     * @return array<int, string>
     */
    public function linkedDeliveryNoteIds(string $tenantId, string $invoiceId): array
    {
        if ($invoiceId === '') {
            return [];
        }

        return DeliveryNoteInvoice::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('invoice_id', $invoiceId)
            ->pluck('delivery_note_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
    }
}
