<?php

namespace App\Support\Permissions;

use App\Enums\Permission as PermissionEnum;
use App\Enums\TenantRole;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Closure;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class TenantRoleSyncer
{
    private const GUARD = 'web';

    private bool $catalogReady = false;

    /**
     * @var array<string, bool>
     */
    private array $preparedTenants = [];

    public function __construct(private readonly PermissionRegistrar $registrar) {}

    /**
     * Sincroniza catálogo global, roles por empresa y asignaciones de usuarios.
     * No sobrescribe permisos de roles existentes (no destructivo).
     */
    public function syncAll(): void
    {
        $this->ensureCatalog();

        foreach (Tenant::query()->get() as $tenant) {
            $this->provisionTenant($tenant->id);
        }

        $memberships = TenantUser::query()
            ->withoutGlobalScope('tenant')
            ->get();

        foreach ($memberships as $membership) {
            $this->syncMembership($membership);
        }

        $this->registrar->forgetCachedPermissions();
    }

    /**
     * Sincroniza la membresía de un usuario con su rol Spatie y permisos adicionales.
     * No revoca permisos adicionales válidos si el rol no cambió.
     */
    public function syncMembership(TenantUser $membership): void
    {
        $user = User::query()->find($membership->user_id);

        if ($user === null) {
            return;
        }

        $this->provisionTenant($membership->tenant_id);

        try {
            $this->withTeam($membership->tenant_id, function () use ($user, $membership): void {
                $this->forgetRelations($user);

                if (! $membership->active) {
                    $user->syncRoles([]);
                    $this->revokeAllUserPermissions($user);

                    return;
                }

                $user->syncRoles([$membership->role->value]);
                $this->syncAdditionalPermissions($user, $membership);
            });
        } finally {
            $this->forgetRelations($user);
        }
    }

    /**
     * Elimina la membresía: quita rol Spatie y todos los permisos directos del usuario en esa empresa.
     */
    public function removeMembership(TenantUser $membership): void
    {
        $user = User::query()->find($membership->user_id);

        if ($user === null) {
            return;
        }

        try {
            $this->withTeam($membership->tenant_id, function () use ($user): void {
                $this->forgetRelations($user);
                $user->syncRoles([]);
                $this->revokeAllUserPermissions($user);
            });
        } finally {
            $this->forgetRelations($user);
        }
    }

    /**
     * Restablece un rol a sus permisos por defecto (destructivo, uso explícito).
     */
    public function resetRoleToDefaults(string $tenantId, TenantRole $role): void
    {
        $this->withTeam($tenantId, function () use ($role, $tenantId): void {
            $spatieRole = Role::query()->where('name', $role->value)
                ->where('guard_name', self::GUARD)
                ->where('tenant_id', $tenantId)
                ->firstOrFail();

            $spatieRole->syncPermissions($this->permissionNames($role->defaultPermissions()));
        });

        $this->registrar->forgetCachedPermissions();
    }

    /**
     * Provisión de tenant: crea roles faltantes y les asigna permisos por defecto SOLO si son nuevos.
     * No toca roles existentes.
     */
    public function provisionTenant(string $tenantId): void
    {
        if (isset($this->preparedTenants[$tenantId])) {
            return;
        }

        $this->ensureCatalog();

        $this->withTeam($tenantId, function () use ($tenantId): void {
            foreach (TenantRole::cases() as $role) {
                $spatieRole = Role::query()->firstOrCreate([
                    'name' => $role->value,
                    'guard_name' => self::GUARD,
                    'tenant_id' => $tenantId,
                ]);

                if ($spatieRole->wasRecentlyCreated) {
                    $spatieRole->syncPermissions($this->permissionNames($role->defaultPermissions()));
                }
            }
        });

        $this->preparedTenants[$tenantId] = true;
        $this->registrar->forgetCachedPermissions();
    }

    /**
     * Asegura que todos los permisos del catálogo existan globalmente.
     * Para permisos nuevos, los asigna una sola vez a sus roles por defecto en todas las empresas.
     */
    private function ensureCatalog(): void
    {
        if ($this->catalogReady) {
            return;
        }

        $existingPermissions = PermissionModel::query()
            ->where('guard_name', self::GUARD)
            ->pluck('name')
            ->all();

        $newPermissions = [];

        foreach (PermissionEnum::cases() as $permission) {
            if (! in_array($permission->value, $existingPermissions, true)) {
                PermissionModel::create([
                    'name' => $permission->value,
                    'guard_name' => self::GUARD,
                ]);
                $newPermissions[] = $permission;
            }
        }

        if ($newPermissions !== []) {
            foreach (Tenant::query()->get() as $tenant) {
                $tenantId = $tenant->id;
                $this->withTeam($tenantId, function () use ($newPermissions, $tenantId): void {
                    foreach ($newPermissions as $permission) {
                        foreach ($permission->defaultRoles() as $role) {
                            $spatieRole = Role::query()->where('name', $role->value)
                                ->where('guard_name', self::GUARD)
                                ->where('tenant_id', $tenantId)
                                ->first();

                            if ($spatieRole !== null) {
                                $spatieRole->givePermissionTo($permission->value);
                            }
                        }
                    }
                });
            }
        }

        $this->catalogReady = true;
    }

    /**
     * Sincroniza permisos adicionales del usuario según su rol.
     * Solo revoca los que ya no son asignables para ese rol.
     */
    private function syncAdditionalPermissions(User $user, TenantUser $membership): void
    {
        $assignablePermissions = $this->assignablePermissionsForRole($membership->role);
        $assignableValues = array_map(fn (PermissionEnum $p): string => $p->value, $assignablePermissions);

        $currentUserPermissions = $user->getDirectPermissions()->pluck('name')->all();

        foreach ($currentUserPermissions as $permValue) {
            if (! in_array($permValue, $assignableValues, true)) {
                $user->revokePermissionTo($permValue);
            }
        }
    }

    /**
     * Permisos que pueden otorgarse directamente a un usuario con este rol.
     *
     * @return array<int, PermissionEnum>
     */
    private function assignablePermissionsForRole(TenantRole $role): array
    {
        return array_filter(PermissionEnum::cases(), function (PermissionEnum $permission) use ($role): bool {
            return $permission->userAssignable()
                && in_array($role, $permission->assignableRoles(), true);
        });
    }

    /**
     * Revoca todos los permisos directos del usuario en el team actual.
     */
    private function revokeAllUserPermissions(User $user): void
    {
        $permissions = $user->getDirectPermissions()->pluck('name')->all();

        foreach ($permissions as $permValue) {
            $user->revokePermissionTo($permValue);
        }
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function withTeam(string $tenantId, Closure $callback): mixed
    {
        $previous = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId($tenantId);

        try {
            return $callback();
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
        }
    }

    /**
     * @param  array<int, PermissionEnum>  $permissions
     * @return array<int, string>
     */
    private function permissionNames(array $permissions): array
    {
        return array_map(
            fn (PermissionEnum $permission): string => $permission->value,
            $permissions,
        );
    }

    private function forgetRelations(User $user): void
    {
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }
}
