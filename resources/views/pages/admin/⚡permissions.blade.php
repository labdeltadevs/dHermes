<?php

use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Permissions\TenantRoleSyncer;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Permisos')] class extends Component
{
    use WithPagination;

    public string $search = '';

    public string $roleFilter = '';

    public function mount(): void
    {
        Gate::authorize(Permission::UsersManage->value);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'roleFilter'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'roleFilter']);
        $this->resetPage();
    }

    public function togglePermission(string $userId, string $permissionValue): void
    {
        Gate::authorize(Permission::UsersManage->value);

        $tenantId = app(CurrentTenant::class)->requireId();
        $membership = TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('active', true)
            ->firstOrFail();

        $permission = Permission::tryFrom($permissionValue);

        abort_if($permission === null, 400);

        $additionalPermissions = $membership->role->additionalPermissions();

        abort_unless(in_array($permission, $additionalPermissions, true), 403);

        $user = User::query()->findOrFail($userId);

        $hasPermission = app(TenantRoleSyncer::class)->withTeam(
            $tenantId,
            fn (): bool => $user->hasPermissionTo($permission->value),
        );

        app(TenantRoleSyncer::class)->withTeam(
            $tenantId,
            function () use ($user, $permission, $hasPermission): void {
                if ($hasPermission) {
                    $user->revokePermissionTo($permission->value);
                } else {
                    $user->givePermissionTo($permission->value);
                }
            },
        );

        $action = $hasPermission ? 'user.permission_revoked' : 'user.permission_granted';

        app(AuditLogger::class)->record(
            $tenantId,
            $action,
            'user',
            $userId,
            [
                'permission' => $permission->value,
                'permission_label' => $permission->label(),
                'role' => $membership->role->value,
            ],
            auth()->user(),
        );

        $this->resetPage();
        session()->flash('status', $hasPermission
            ? 'Permiso revocado.'
            : 'Permiso otorgado.');
    }

    public function render()
    {
        $tenantId = app(CurrentTenant::class)->requireId();

        $query = TenantUser::query()
            ->with(['user', 'salesRep'])
            ->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->where('tenant_users.tenant_id', $tenantId)
            ->where('tenant_users.active', true)
            ->whereIn('tenant_users.role', array_map(fn (TenantRole $role): string => $role->value, TenantRole::cases()))
            ->where(function (Builder $q): void {
                foreach (TenantRole::cases() as $role) {
                    if ($role->additionalPermissions() !== []) {
                        $q->orWhere('tenant_users.role', $role->value);
                    }
                }
            })
            ->when($this->search !== '', function (Builder $query): void {
                $search = '%' . $this->search . '%';
                $query->where(function (Builder $q) use ($search): void {
                    $q->where('users.name', 'like', $search)
                        ->orWhere('users.email', 'like', $search);
                });
            })
            ->when($this->roleFilter !== '', function (Builder $query): void {
                $query->where('tenant_users.role', $this->roleFilter);
            })
            ->orderByRaw('lower(users.name)')
            ->select('tenant_users.*');

        $memberships = $query->paginate(25)->onEachSide(1)->withQueryString();

        $rolesWithAdditional = collect(TenantRole::cases())
            ->filter(fn (TenantRole $role): bool => $role->additionalPermissions() !== [])
            ->values();

        return $this->view()->with([
            'memberships' => $memberships,
            'roles' => $rolesWithAdditional,
            'additionalPermissions' => TenantRole::additionalPermissionCatalog(),
        ]);
    }
};
?>

<div class="space-y-5 sm:space-y-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <x-breadcrumb :items="[
                ['label' => 'Inicio', 'url' => route('dashboard')],
                ['label' => 'Administración'],
                ['label' => 'Permisos'],
            ]" />
            <h1 class="page-title">Permisos</h1>
            <p class="mt-1.5 text-sm text-muted">
                Gestiona permisos adicionales para usuarios con roles que los admiten.
                Los permisos base del rol no se modifican aquí.
            </p>
        </div>

        <div class="flex flex-col gap-2 sm:flex-row">
            @if ($search !== '' || $roleFilter !== '')
                <button type="button" wire:click="clearFilters" class="btn btn-ghost">
                    Limpiar filtros
                </button>
            @endif
        </div>
    </section>

    <section class="card p-4 sm:p-5">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <div>
                <label for="permissions-search" class="label">Buscar</label>
                <input id="permissions-search" type="search" wire:model.live.debounce.300ms="search"
                    placeholder="Nombre o correo" class="input">
            </div>

            <div>
                <label for="permissions-role-filter" class="label">Rol</label>
                <select id="permissions-role-filter" wire:model.live="roleFilter" class="select">
                    <option value="">Todos los roles</option>
                    @foreach ($roles as $role)
                        <option value="{{ $role->value }}">{{ $role->label() }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </section>

    @if ($memberships->isEmpty())
        <div class="empty-state">
            <p class="text-sm font-medium text-ink">No hay usuarios con roles que admitan permisos adicionales.</p>
        </div>
    @else
        <section class="overflow-hidden card">
            <div class="hidden overflow-x-auto md:block">
                <table class="min-w-full divide-y divide-line">
                    <thead class="bg-canvas">
                        <tr>
                            <th class="table-head">Usuario</th>
                            <th class="table-head">Rol</th>
                            <th class="table-head">Estado</th>
                            <th class="table-head">Permisos base</th>
                            @foreach ($additionalPermissions as $perm)
                                <th class="table-head text-center">
                                    <span class="text-xs font-medium uppercase tracking-wide text-muted">
                                        {{ $perm->label() }}
                                    </span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($memberships as $membership)
                            <tr wire:key="membership-{{ $membership->id }}">
                                <td class="whitespace-nowrap px-4 py-4">
                                    <p class="text-sm font-medium text-ink">{{ $membership->user->name }}</p>
                                    <p class="text-xs text-muted">{{ $membership->user->email }}</p>
                                </td>
                                <td class="whitespace-nowrap px-4 py-4 text-sm text-ink-soft">{{ $membership->role->label() }}</td>
                                <td class="whitespace-nowrap px-4 py-4">
                                    @if ($membership->active && $membership->user->active)
                                        <span class="badge bg-emerald-100 text-emerald-700">Activo</span>
                                    @else
                                        <span class="badge bg-black/[0.04] text-muted">Inactivo</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-4 py-4 text-sm text-ink-soft">
                                    <span class="text-xs font-medium uppercase tracking-wide text-muted">
                                        {{ implode(', ', array_map(fn (Permission $p): string => $p->label(), $membership->role->permissions())) }}
                                    </span>
                                </td>
                                @foreach ($additionalPermissions as $perm)
                                    <td class="whitespace-nowrap px-4 py-4 text-center">
                                        @php
                                            $hasPermission = app(\App\Support\Permissions\TenantRoleSyncer::class)->withTeam(
                                                app(\App\Support\Tenancy\CurrentTenant::class)->requireId(),
                                                fn (): bool => $membership->user->hasPermissionTo($perm->value),
                                            );
                                        @endphp
                                        <label class="switch switch-sm" wire:key="perm-{{ $membership->id }}-{{ $perm->value }}">
                                            <input type="checkbox"
                                                wire:click="togglePermission('{{ $membership->user_id }}', '{{ $perm->value }}')"
                                                wire:loading.attr="disabled"
                                                {{ $hasPermission ? 'checked' : '' }}
                                                role="switch"
                                                aria-checked="{{ $hasPermission ? 'true' : 'false' }}"
                                                aria-label="{{ $perm->label() }}">
                                            <span class="switch-slider"></span>
                                        </label>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <section class="space-y-3 md:hidden" aria-label="Listado de usuarios">
                @foreach ($memberships as $membership)
                    <article wire:key="membership-card-{{ $membership->id }}" class="card p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold text-ink">{{ $membership->user->name }}</p>
                                <p class="mt-0.5 truncate text-xs text-muted">{{ $membership->user->email }}</p>
                            </div>

                            @if ($membership->active && $membership->user->active)
                                <span class="shrink-0 badge bg-emerald-100 text-emerald-700">Activo</span>
                            @else
                                <span class="shrink-0 badge bg-black/[0.04] text-muted">Inactivo</span>
                            @endif
                        </div>

                        <dl class="mt-3 grid grid-cols-2 gap-2 rounded-xl bg-canvas p-3 text-xs">
                            <div class="col-span-2">
                                <dt class="font-medium text-muted">Rol</dt>
                                <dd class="mt-0.5 font-semibold text-ink">{{ $membership->role->label() }}</dd>
                            </div>
                            <div class="col-span-2">
                                <dt class="font-medium text-muted">Permisos base</dt>
                                <dd class="mt-0.5 text-sm text-ink-soft">
                                    {{ implode(', ', array_map(fn (Permission $p): string => $p->label(), $membership->role->permissions())) }}
                                </dd>
                            </div>
                        </dl>

                        <div class="mt-3 space-y-3">
                            @foreach ($additionalPermissions as $perm)
                                @php
                                    $hasPermission = app(\App\Support\Permissions\TenantRoleSyncer::class)->withTeam(
                                        app(\App\Support\Tenancy\CurrentTenant::class)->requireId(),
                                        fn (): bool => $membership->user->hasPermissionTo($perm->value),
                                    );
                                @endphp
                                <div class="flex items-center justify-between">
                                    <div>
                                        <p class="text-sm font-medium text-ink">{{ $perm->label() }}</p>
                                    </div>
                                    <label class="switch switch-sm" wire:key="perm-mobile-{{ $membership->id }}-{{ $perm->value }}">
                                        <input type="checkbox"
                                            wire:click="togglePermission('{{ $membership->user_id }}', '{{ $perm->value }}')"
                                            wire:loading.attr="disabled"
                                            {{ $hasPermission ? 'checked' : '' }}
                                            role="switch"
                                            aria-checked="{{ $hasPermission ? 'true' : 'false' }}"
                                            aria-label="{{ $perm->label() }}">
                                        <span class="switch-slider"></span>
                                    </label>
                                </div>
                            @endforeach
                        </div>
                    </article>
                @endforeach
            </section>
        </section>

        @if ($memberships->hasPages())
            <section class="card p-3">
                {{ $memberships->links('components.pagination') }}
            </section>
        @endif
    @endif
</div>