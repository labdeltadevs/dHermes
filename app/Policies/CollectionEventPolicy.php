<?php

namespace App\Policies;

use App\Enums\CollectionStatus;
use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\Invoice;
use App\Models\User;
use App\Policies\Concerns\AuthorizesTenant;

class CollectionEventPolicy
{
    use AuthorizesTenant;

    public function viewAny(User $user): bool
    {
        return $this->hasCurrentPermission($user, Permission::CollectionsView);
    }

    public function view(User $user, CollectionEvent $collectionEvent): bool
    {
        if (! $this->isMember($user, $collectionEvent)) {
            return false;
        }

        if ($this->hasPermission($user, $collectionEvent, Permission::CollectionsApprove)) {
            return true;
        }

        if ($collectionEvent->seller_user_id === $user->id) {
            return true;
        }

        $membership = $user->currentMembership();

        if ($membership !== null && $membership->role === TenantRole::Collector) {
            return false;
        }

        return $collectionEvent->invoice !== null && $user->canAccessInvoice($collectionEvent->invoice);
    }

    public function create(User $user, Invoice $invoice): bool
    {
        if (! $invoice->isOpen()) {
            return false;
        }

        return $this->hasPermission($user, $invoice, Permission::CollectionsCreate)
            && $user->canAccessInvoice($invoice);
    }

    public function createFlash(User $user): bool
    {
        return $this->hasCurrentPermission($user, Permission::CollectionsCreateFlash);
    }

    public function update(User $user, CollectionEvent $collectionEvent): bool
    {
        return $collectionEvent->status === CollectionStatus::Pending
            && $collectionEvent->seller_user_id === $user->id
            && $this->hasPermission($user, $collectionEvent, Permission::CollectionsCreate);
    }

    public function delete(User $user, CollectionEvent $collectionEvent): bool
    {
        return false;
    }

    public function accept(User $user, CollectionEvent $collectionEvent): bool
    {
        return $this->hasPermission($user, $collectionEvent, Permission::CollectionsApprove);
    }

    public function reject(User $user, CollectionEvent $collectionEvent): bool
    {
        return $this->hasPermission($user, $collectionEvent, Permission::CollectionsApprove);
    }

    public function cancel(User $user, CollectionEvent $collectionEvent): bool
    {
        $isPending = $collectionEvent->status === CollectionStatus::Pending;
        $isUnreconciledAccepted = $collectionEvent->status === CollectionStatus::Accepted
            && $collectionEvent->erp_docnum === null;

        if (! $isPending && ! $isUnreconciledAccepted) {
            return false;
        }

        if ($this->hasPermission($user, $collectionEvent, Permission::CollectionsCancelAny)) {
            return true;
        }

        return $collectionEvent->collected_on->isToday()
            && $this->hasPermission($user, $collectionEvent, Permission::CollectionsCreate);
    }

    public function void(User $user, CollectionEvent $collectionEvent): bool
    {
        return $this->hasPermission($user, $collectionEvent, Permission::CollectionsVoid);
    }

    /**
     * Solo cuentas por encima del vendedor/cobrador (administrador/supervisor)
     * pueden ratificar el método de pago. El monto nunca se toca aquí.
     */
    public function correctPaymentMethod(User $user, CollectionEvent $collectionEvent): bool
    {
        if ($collectionEvent->status === CollectionStatus::Rejected
            || $collectionEvent->status === CollectionStatus::Cancelled) {
            return false;
        }

        return $this->hasPermission($user, $collectionEvent, Permission::CollectionsApprove);
    }
}
