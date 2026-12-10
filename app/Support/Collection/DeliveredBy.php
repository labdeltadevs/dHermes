<?php

namespace App\Support\Collection;

use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Reglas del "Entregado por": un par activo de la misma empresa y la misma
 * ciudad de quien registra el cobro. Nunca el propio usuario.
 */
final class DeliveredBy
{
    /**
     * Membresías elegibles para mostrar en el combobox, ordenadas por nombre.
     *
     * @return Collection<int, TenantUser>
     */
    public static function candidatesFor(User $actor): Collection
    {
        $tenantId = $actor->currentTenantId();
        $city = $tenantId !== null ? $actor->membershipFor($tenantId)?->city : null;

        if ($tenantId === null || $city === null || $city === '') {
            return collect();
        }

        return TenantUser::query()
            ->with('user:id,name,active')
            ->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->where('tenant_users.tenant_id', $tenantId)
            ->where('tenant_users.active', true)
            ->where('tenant_users.city', $city)
            ->where('tenant_users.user_id', '!=', $actor->id)
            ->where('users.active', true)
            ->orderByRaw('lower(users.name)')
            ->select('tenant_users.*')
            ->get();
    }

    /**
     * Devuelve el mensaje de error si el entregador indicado no es válido.
     */
    public static function errorFor(User $actor, string $tenantId, ?string $deliveredByUserId): ?string
    {
        if ($deliveredByUserId === null || $deliveredByUserId === '') {
            return null;
        }

        if ($deliveredByUserId === $actor->id) {
            return 'No puedes asignarte a ti mismo como entregador.';
        }

        $actorCity = $actor->membershipFor($tenantId)?->city;

        if ($actorCity === null || $actorCity === '') {
            return 'No tienes una ciudad asignada para elegir al entregador.';
        }

        $membership = TenantUser::query()
            ->with('user:id,name,active')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $deliveredByUserId)
            ->first();

        if ($membership === null || ! $membership->active) {
            return 'El entregador seleccionado no pertenece a tu empresa o está inactivo.';
        }

        if ($membership->user?->active !== true) {
            return 'El entregador seleccionado está inactivo.';
        }

        if ($membership->city !== $actorCity) {
            return 'El entregador debe ser de tu misma ciudad.';
        }

        return null;
    }
}
