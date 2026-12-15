<?php

namespace App\Support\Permissions;

use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

final class TenantPermissionManager
{
    public function __construct(
        private readonly PermissionRegistrar $registrar,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Obtiene la matriz completa de permisos por rol para la empresa actual.
     *
     * @return array<string, array<int, array{permission: string, label: string, group: string, risk: string, has: bool, mandatory: bool, assignable: bool}>>
     */
    public function getRoleMatrix(): array
    {
        $tenantId = app(CurrentTenant::class)->requireId();
        $roles = TenantRole::cases();
        $permissions = Permission::cases();

        $result = [];

        foreach ($roles as $role) {
            $rolePerms = $this->getRolePermissions($tenantId, $role);
            $roleData = [];

            foreach ($permissions as $permission) {
                $has = in_array($permission->value, $rolePerms, true);
                $mandatory = in_array($role, $permission->mandatoryFor(), true);
                $assignable = $permission->userAssignable() && in_array($role, $permission->assignableRoles(), true);

                $roleData[] = [
                    'permission' => $permission->value,
                    'label' => $permission->label(),
                    'group' => $permission->group()->value,
                    'risk' => $permission->risk()->value,
                    'has' => $has,
                    'mandatory' => $mandatory,
                    'assignable' => $assignable,
                ];
            }

            $result[$role->value] = $roleData;
        }

        return $result;
    }

    /**
     * Obtiene los permisos efectivos de un rol en la empresa (desde role_has_permissions).
     *
     * @return array<int, string>
     */
    public function getRolePermissions(string $tenantId, TenantRole $role): array
    {
        return $this->withTeam($tenantId, function () use ($role, $tenantId): array {
            $spatieRole = SpatieRole::query()
                ->where('name', $role->value)
                ->where('guard_name', 'web')
                ->where('tenant_id', $tenantId)
                ->with('permissions')
                ->firstOrFail();

            return $spatieRole->permissions->pluck('name')->all();
        });
    }

    /**
     * Otorga o revoca un permiso a un rol (matriz de roles).
     */
    public function toggleRolePermission(string $tenantId, TenantRole $role, Permission $permission, bool $grant): void
    {
        Gate::authorize(Permission::PermissionsManage->value);

        $this->validateRolePermissionChange($tenantId, $role, $permission, $grant);

        DB::transaction(function () use ($tenantId, $role, $permission, $grant): void {
            $this->withTeam($tenantId, function () use ($role, $permission, $grant, $tenantId): void {
                $spatieRole = SpatieRole::query()
                    ->where('name', $role->value)
                    ->where('guard_name', 'web')
                    ->where('tenant_id', $tenantId)
                    ->firstOrFail();

                $before = $spatieRole->hasPermissionTo($permission->value);

                if ($grant && ! $before) {
                    $spatieRole->givePermissionTo($permission->value);
                } elseif (! $grant && $before) {
                    $spatieRole->revokePermissionTo($permission->value);
                }

                $after = $spatieRole->hasPermissionTo($permission->value);

                if ($before !== $after) {
                    $this->auditLogger->record(
                        $tenantId,
                        $grant ? 'role.permission_granted' : 'role.permission_revoked',
                        'role',
                        (string) $spatieRole->id,
                        [
                            'role' => $role->value,
                            'permission' => $permission->value,
                            'permission_label' => $permission->label(),
                            'before' => $before,
                            'after' => $after,
                        ],
                        auth()->user(),
                    );
                }
            });

            $this->registrar->forgetCachedPermissions();
        });
    }

    /**
     * Restablece un rol a sus permisos por defecto.
     */
    public function resetRoleToDefaults(string $tenantId, TenantRole $role): void
    {
        Gate::authorize(Permission::PermissionsManage->value);

        $this->withTeam($tenantId, function () use ($tenantId, $role): void {
            $spatieRole = SpatieRole::query()
                ->where('name', $role->value)
                ->where('guard_name', 'web')
                ->where('tenant_id', $tenantId)
                ->with('permissions')
                ->firstOrFail();

            $before = $spatieRole->permissions->pluck('name')->all();
            $defaultPermissions = array_map(fn (Permission $p): string => $p->value, $role->defaultPermissions());

            $spatieRole->syncPermissions($defaultPermissions);

            $after = $spatieRole->fresh()->permissions->pluck('name')->all();

            if ($before !== $after) {
                $this->auditLogger->record(
                    $tenantId,
                    'role.permissions_reset',
                    'role',
                    (string) $spatieRole->id,
                    [
                        'role' => $role->value,
                        'before' => $before,
                        'after' => $after,
                        'added' => array_diff($after, $before),
                        'removed' => array_diff($before, $after),
                    ],
                    auth()->user(),
                );
            }
        });

        $this->registrar->forgetCachedPermissions();
    }

    /**
     * Lista miembros activos con sus permisos adicionales para la vista de Usuarios.
     *
     * @return \Illuminate\Support\Collection<int, array{user: User, membership: TenantUser, role_permissions: array<int, string>, user_permissions: array<int, string>, additional_permissions: array<int, Permission>}>
     */
    public function getMembersWithPermissions(): \Illuminate\Support\Collection
    {
        $tenantId = app(CurrentTenant::class)->requireId();

        $memberships = TenantUser::query()
            ->with(['user', 'salesRep'])
            ->where('tenant_id', $tenantId)
            ->where('active', true)
            ->where('user_id', '!=', auth()->id())
            ->get();

        $result = collect();

        foreach ($memberships as $membership) {
            $rolePermissions = $this->getRolePermissions($tenantId, $membership->role);

            $userPermissions = $this->withTeam($tenantId, function () use ($membership): array {
                return $membership->user->getDirectPermissions()->pluck('name')->all();
            });

            $additionalPermissions = array_filter(
                Permission::userAssignablePermissions(),
                fn (Permission $p): bool => in_array($membership->role, $p->assignableRoles(), true)
            );

            $result->push([
                'user' => $membership->user,
                'membership' => $membership,
                'role_permissions' => $rolePermissions,
                'user_permissions' => $userPermissions,
                'additional_permissions' => array_values($additionalPermissions),
            ]);
        }

        return $result;
    }

    /**
     * Otorga o revoca un permiso adicional a un usuario.
     */
    public function toggleUserPermission(string $tenantId, string $userId, Permission $permission, bool $grant): void
    {
        Gate::authorize(Permission::PermissionsManage->value);

        $membership = TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('active', true)
            ->firstOrFail();

        $this->validateUserPermissionChange($membership, $permission);

        $user = User::query()->findOrFail($userId);

        DB::transaction(function () use ($tenantId, $user, $permission, $grant, $membership): void {
            $this->withTeam($tenantId, function () use ($user, $permission, $grant, $tenantId, $membership): void {
                $before = $user->hasPermissionTo($permission->value);

                if ($grant && ! $before) {
                    $user->givePermissionTo($permission->value);
                } elseif (! $grant && $before) {
                    $user->revokePermissionTo($permission->value);
                }

                $after = $user->hasPermissionTo($permission->value);

                if ($before !== $after) {
                    $this->auditLogger->record(
                        $tenantId,
                        $grant ? 'user.permission_granted' : 'user.permission_revoked',
                        'user',
                        (string) $user->id,
                        [
                            'permission' => $permission->value,
                            'permission_label' => $permission->label(),
                            'role' => $membership->role->value,
                            'before' => $before,
                            'after' => $after,
                        ],
                        auth()->user(),
                    );
                }
            });

            $this->registrar->forgetCachedPermissions();
        });
    }

    /**
     * Obtiene la auditoría reciente de permisos.
     *
     * @return Collection<int, AuditEvent>
     */
    public function getPermissionAudit(int $limit = 50): Collection
    {
        $tenantId = app(CurrentTenant::class)->requireId();

        return AuditEvent::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('action', [
                'role.permission_granted',
                'role.permission_revoked',
                'role.permissions_reset',
                'user.permission_granted',
                'user.permission_revoked',
            ])
            ->latest()
            ->limit($limit)
            ->get();
    }

    /**
     * Valida que un cambio de permiso de rol sea seguro.
     */
    private function validateRolePermissionChange(string $tenantId, TenantRole $role, Permission $permission, bool $grant): void
    {
        if ($permission->mandatoryFor() !== [] && in_array($role, $permission->mandatoryFor(), true)) {
            if (! $grant) {
                throw new \DomainException("El permiso {$permission->label()} es obligatorio para el rol {$role->label()} y no puede revocarse.");
            }

            return;
        }

        if ($permission === Permission::PermissionsManage && $role === TenantRole::Admin && ! $grant) {
            $this->ensureAdminWithPermission($tenantId, Permission::PermissionsManage);
        }
    }

    /**
     * Valida que un cambio de permiso de usuario sea seguro.
     */
    private function validateUserPermissionChange(TenantUser $membership, Permission $permission): void
    {
        if (! $permission->userAssignable()) {
            throw new \DomainException("El permiso {$permission->label()} no puede otorgarse directamente a usuarios.");
        }

        if (! in_array($membership->role, $permission->assignableRoles(), true)) {
            throw new \DomainException("El permiso {$permission->label()} no es asignable al rol {$membership->role->label()}.");
        }

        $rolePermissions = $this->getRolePermissions($membership->tenant_id, $membership->role);

        if (in_array($permission->value, $rolePermissions, true)) {
            throw new \DomainException("El usuario ya tiene el permiso {$permission->label()} a través de su rol.");
        }
    }

    /**
     * Asegura que quede al menos un admin activo con el permiso efectivo.
     */
    private function ensureAdminWithPermission(string $tenantId, Permission $permission): void
    {
        $this->withTeam($tenantId, function () use ($tenantId, $permission): void {
            $adminsWithPerm = SpatieRole::query()
                ->where('name', TenantRole::Admin->value)
                ->where('guard_name', 'web')
                ->where('tenant_id', $tenantId)
                ->whereHas('permissions', fn ($q) => $q->where('name', $permission->value))
                ->first();

            if ($adminsWithPerm === null) {
                throw new \DomainException("No se puede revocar {$permission->label()}: quedaría sin administradores con ese permiso.");
            }

            $activeAdmins = TenantUser::query()
                ->where('tenant_id', $tenantId)
                ->where('role', TenantRole::Admin->value)
                ->where('active', true)
                ->whereHas('user', fn ($q) => $q->where('active', true))
                ->count();

            if ($activeAdmins <= 1) {
                throw new \DomainException('No se puede revocar el permiso: la empresa debe tener al menos un administrador activo.');
            }
        });
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withTeam(string $tenantId, Closure $callback): mixed
    {
        $previous = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId($tenantId);

        try {
            return $callback();
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
        }
    }
}
