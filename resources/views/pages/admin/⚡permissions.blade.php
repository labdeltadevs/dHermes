<?php

use App\Enums\Permission;
use App\Enums\PermissionGroup;
use App\Enums\PermissionRisk;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Permissions\TenantPermissionManager;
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

    public string $activeTab = 'roles';

    public string $search = '';

    public string $roleFilter = '';

    public string $groupFilter = '';

    public function mount(): void
    {
        Gate::authorize(Permission::PermissionsManage->value);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'roleFilter', 'groupFilter'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'roleFilter', 'groupFilter']);
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->resetPage();
        $this->reset(['search', 'roleFilter', 'groupFilter']);
    }

    public function toggleRolePermission(string $role, string $permission, string $grant): void
    {
        Gate::authorize(Permission::PermissionsManage->value);

        $tenantId = app(CurrentTenant::class)->requireId();
        $permissionEnum = Permission::tryFrom($permission);
        $roleEnum = TenantRole::tryFrom($role);
        $grantBool = filter_var($grant, FILTER_VALIDATE_BOOLEAN);

        abort_if($permissionEnum === null || $roleEnum === null, 400);

        try {
            app(TenantPermissionManager::class)->toggleRolePermission($tenantId, $roleEnum, $permissionEnum, $grantBool);
            $this->dispatch('notify', $grantBool ? 'Permiso otorgado al rol.' : 'Permiso revocado del rol.');
        } catch (\DomainException $e) {
            $this->addError('rolePermission', $e->getMessage());
        }
    }

    public function resetRole(TenantRole $role): void
    {
        Gate::authorize(Permission::PermissionsManage->value);

        $tenantId = app(CurrentTenant::class)->requireId();

        app(TenantPermissionManager::class)->resetRoleToDefaults($tenantId, $role);

        $this->dispatch('notify', "Rol {$role->label()} restablecido a valores por defecto.");
    }

    public function toggleUserPermission(string $userId, string $permission, string $grant): void
    {
        Gate::authorize(Permission::PermissionsManage->value);

        $tenantId = app(CurrentTenant::class)->requireId();
        $permissionEnum = Permission::tryFrom($permission);
        $grantBool = filter_var($grant, FILTER_VALIDATE_BOOLEAN);

        abort_if($permissionEnum === null, 400);

        try {
            app(TenantPermissionManager::class)->toggleUserPermission($tenantId, $userId, $permissionEnum, $grantBool);
            $this->dispatch('notify', $grantBool ? 'Permiso otorgado al usuario.' : 'Permiso revocado al usuario.');
        } catch (\DomainException $e) {
            $this->addError('userPermission', $e->getMessage());
        }
    }

    public function render()
    {
        $tenantId = app(CurrentTenant::class)->requireId();
        $permissionManager = app(TenantPermissionManager::class);

        $roleMatrix = $permissionManager->getRoleMatrix();
        $members = $permissionManager->getMembersWithPermissions();
        $audit = $permissionManager->getPermissionAudit();

        $roles = TenantRole::cases();
        $groups = PermissionGroup::ordered();
        $userAssignablePermissions = Permission::userAssignablePermissions();

        return $this->view()->with([
            'roleMatrix' => $roleMatrix,
            'members' => $members,
            'audit' => $audit,
            'roles' => $roles,
            'groups' => $groups,
            'userAssignablePermissions' => $userAssignablePermissions,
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
                Gestiona la matriz de permisos por rol y permisos adicionales por usuario.
                Los cambios se auditan automáticamente.
            </p>
        </div>
    </section>

    {{-- Panel de Filtros (aplica a pestañas Roles y Usuarios) --}}
    @php
        $hasFilters = $search !== '' || $roleFilter !== '' || $groupFilter !== '';
    @endphp

    <x-filter-panel id="permissions-filters"
        heading="Filtros"
        :active-count="$hasFilters ? 1 : 0"
        :summary="$hasFilters ? 'Filtros activos' : ''"
        clear-action="clearFilters"
        wire-targets="search,roleFilter,groupFilter">
        {{-- Buscar --}}
        <x-filter-field id="permissions-search" label="Buscar"
            wire-model="search" type="search" placeholder="Nombre o correo"
            wire-loading-target="search" search-icon />

        {{-- Rol --}}
        <x-filter-field id="permissions-role-filter" label="Rol"
            wire-model="roleFilter" type="select"
            :options="collect($roles)->map(fn($r) => ['value' => $r->value, 'label' => $r->label()])->values()->all()" />

        {{-- Módulo --}}
        <x-filter-field id="permissions-group-filter" label="Módulo"
            wire-model="groupFilter" type="select"
            :options="collect($groups)->map(fn($g) => ['value' => $g->value, 'label' => $g->label()])->values()->all()" />
    </x-filter-panel>

    <section class="card p-4 sm:p-5">
        <div class="border-b border-line mb-4">
            <nav class="flex gap-1" aria-label="Pestañas de permisos">
                @foreach (['roles' => 'Roles', 'users' => 'Usuarios', 'audit' => 'Actividad'] as $tab => $label)
                    <button type="button"
                        wire:click="setTab('{{ $tab }}')"
                        class="tab-btn px-4 py-2 text-sm font-medium rounded-t-xl transition
                            {{ $activeTab === $tab
                                ? 'bg-brand-50 text-brand-800 border-b-2 border-brand-600'
                                : 'text-ink-soft hover:bg-black/5' }}"
                        role="tab"
                        aria-selected="{{ $activeTab === $tab ? 'true' : 'false' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </nav>
        </div>

        @if ($activeTab === 'roles')
            @include('pages.admin.permissions.tabs.roles', ['roleMatrix' => $roleMatrix, 'roles' => $roles, 'groups' => $groups, 'groupFilter' => $groupFilter])
        @elseif ($activeTab === 'users')
            @include('pages.admin.permissions.tabs.users', ['members' => $members, 'userAssignablePermissions' => $userAssignablePermissions, 'search' => $search, 'roleFilter' => $roleFilter])
        @elseif ($activeTab === 'audit')
            @include('pages.admin.permissions.tabs.audit', ['audit' => $audit])
        @endif
    </section>
</div>

@push('scripts')
<script>
    document.addEventListener('livewire:load', () => {
        Livewire.on('notify', (message) => {
            if (window.showToast) {
                window.showToast(message, 'success');
            }
        });
    });
</script>
@endpush