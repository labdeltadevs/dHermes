<?php

namespace App\Queries;

use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

final class CollectionQuery
{
    /**
     * @return Builder<CollectionEvent>
     */
    public function for(User $user): Builder
    {
        $membership = $user->currentMembership();

        abort_if($membership === null, 403);

        $query = CollectionEvent::query()->with([
            'invoice.customer',
            'invoice.salesRep',
            'invoiceLines.invoice',
            'seller',
            'deliveredBy:id,name',
            'reviewedBy:id,name',
        ]);

        $tenantId = $membership->tenant_id;
        $canApprove = $user->hasPermissionInTenant($tenantId, Permission::CollectionsApprove);
        $isSeller = in_array($membership->role, [TenantRole::Seller, TenantRole::Collector], true);

        if ($isSeller && ! $canApprove) {
            $query->where('seller_user_id', $user->id);
        } elseif (! $canApprove) {
            abort(403);
        }

        Gate::forUser($user)->authorize('viewAny', CollectionEvent::class);

        return $query;
    }

    /**
     * @param  array{search?: string, status?: string|list<string>, seller_user_id?: string|list<string>, city?: string|list<string>, currency?: string|list<string>, from?: string, to?: string, payment_method?: string|list<string>}  $filters
     * @return Builder<CollectionEvent>
     */
    public function filtered(User $user, array $filters = []): Builder
    {
        $query = $this->for($user)->reorder();
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->whereLike('erp_docnum', '%'.$search.'%')
                    ->orWhereLike('number_code', '%'.$search.'%')
                    ->orWhereLike('voucher_code', '%'.$search.'%')
                    ->orWhereLike('flash_invoice_number', '%'.$search.'%')
                    ->orWhereLike('flash_cardcode', '%'.$search.'%')
                    ->orWhereLike('flash_customer_name', '%'.$search.'%')
                    ->orWhereHas('invoice', function (Builder $invoice) use ($search): void {
                        $invoice->where(function (Builder $invoice) use ($search): void {
                            $invoice->whereLike('number', '%'.$search.'%')
                                ->orWhereLike('num_at_card', '%'.$search.'%')
                                ->orWhereLike('docentry', '%'.$search.'%')
                                ->orWhereHas('customer', fn (Builder $customer): Builder => $customer
                                    ->whereLike('name', '%'.$search.'%')
                                    ->orWhereLike('cardcode', '%'.$search.'%'));
                        });
                    })
                    ->orWhereHas('invoiceLines.invoice', function (Builder $invoice) use ($search): void {
                        $invoice->where(function (Builder $invoice) use ($search): void {
                            $invoice->whereLike('number', '%'.$search.'%')
                                ->orWhereLike('num_at_card', '%'.$search.'%')
                                ->orWhereLike('docentry', '%'.$search.'%')
                                ->orWhereHas('customer', fn (Builder $customer): Builder => $customer
                                    ->whereLike('name', '%'.$search.'%')
                                    ->orWhereLike('cardcode', '%'.$search.'%'));
                        });
                    });
            });
        }

        $statuses = array_values(array_intersect(
            $this->values($filters['status'] ?? ''),
            CollectionStatus::values(),
        ));

        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }

        $tenantId = $user->currentMembership()?->tenant_id;
        $canApprove = $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::CollectionsApprove);

        $sellers = $this->values($filters['seller_user_id'] ?? '');

        if ($canApprove && $sellers !== []) {
            $query->whereIn('seller_user_id', $sellers);
        }

        $cities = $this->values($filters['city'] ?? '');

        if ($canApprove && $cities !== []) {
            $usersInCities = TenantUser::query()
                ->whereIn('city', $cities)
                ->pluck('user_id')
                ->all();

            $query->whereIn('seller_user_id', $usersInCities);
        }

        $currencies = $this->values($filters['currency'] ?? '');

        if ($currencies !== []) {
            $query->whereIn('currency', $currencies);
        }

        $paymentMethods = array_values(array_intersect(
            $this->values($filters['payment_method'] ?? ''),
            PaymentMethod::values(),
        ));

        if ($paymentMethods !== []) {
            $query->whereIn('payment_method', $paymentMethods);
        }

        if (($filters['from'] ?? '') !== '') {
            $query->whereDate('collected_on', '>=', $filters['from']);
        }

        if (($filters['to'] ?? '') !== '') {
            $query->whereDate('collected_on', '<=', $filters['to']);
        }

        return $query->orderByDesc('collected_on')->orderBy('id');
    }

    /**
     * @param  array{search?: string, status?: string|list<string>, seller_user_id?: string|list<string>, city?: string|list<string>, currency?: string|list<string>, from?: string, to?: string, payment_method?: string|list<string>}  $filters
     * @return Collection<int, \stdClass>
     */
    public function summaryByCurrency(User $user, array $filters = []): Collection
    {
        return $this->filtered($user, $filters)
            ->reorder()
            ->toBase()
            ->select('currency')
            ->selectRaw('count(*) as collections_count')
            ->selectRaw('sum(amount) as total')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as pending_count', [CollectionStatus::Pending->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as accepted_count', [CollectionStatus::Accepted->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as rejected_count', [CollectionStatus::Rejected->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as cancelled_count', [CollectionStatus::Cancelled->value])
            ->selectRaw('sum(case when status = ? then amount else 0 end) as accepted_total', [CollectionStatus::Accepted->value])
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();
    }

    /**
     * Normaliza un filtro escalar o de selección múltiple a una lista de
     * valores no vacíos y sin duplicados.
     *
     * @return list<string>
     */
    private function values(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $normalized = [];

        foreach ($values as $item) {
            if (! is_string($item)) {
                continue;
            }

            $item = trim($item);

            if ($item === '' || in_array($item, $normalized, true)) {
                continue;
            }

            $normalized[] = $item;
        }

        return $normalized;
    }
}
