<div class="space-y-4">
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

    @if ($members->isEmpty())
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
                            <th class="table-head">Permisos del rol</th>
                            @foreach ($userAssignablePermissions as $perm)
                                <th class="table-head text-center">
                                    <span class="text-xs font-medium uppercase tracking-wide text-muted">
                                        {{ $perm->label() }}
                                    </span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($members as $member)
                            @php
                                $show = true;
                                if ($search !== '') {
                                    $show = stripos($member['user']->name, $search) !== false
                                        || stripos($member['user']->email, $search) !== false;
                                }
                                if ($roleFilter !== '' && $member['membership']->role->value !== $roleFilter) {
                                    $show = false;
                                }
                            @endphp
                            @if ($show)
                                <tr wire:key="member-{{ $member['membership']->id }}">
                                    <td class="whitespace-nowrap px-4 py-4">
                                        <p class="text-sm font-medium text-ink">{{ $member['user']->name }}</p>
                                        <p class="text-xs text-muted">{{ $member['user']->email }}</p>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-4 text-sm text-ink-soft">{{ $member['membership']->role->label() }}</td>
                                    <td class="whitespace-nowrap px-4 py-4">
                                        @if ($member['membership']->active && $member['user']->active)
                                            <span class="badge bg-emerald-100 text-emerald-700">Activo</span>
                                        @else
                                            <span class="badge bg-black/[0.04] text-muted">Inactivo</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-4 text-sm text-ink-soft max-w-xs truncate">
                                        <span class="text-xs font-medium uppercase tracking-wide text-muted">
                                            {{ implode(', ', array_map(fn (string $p): string => \App\Enums\Permission::tryFrom($p)?->label() ?? $p, $member['role_permissions'])) }}
                                        </span>
                                    </td>
                                    @foreach ($userAssignablePermissions as $perm)
                                        @php
                                            $hasUserPerm = in_array($perm->value, $member['user_permissions'], true);
                                            $hasRolePerm = in_array($perm->value, $member['role_permissions'], true);
                                            $assignable = in_array($member['membership']->role, $perm->assignableRoles(), true);
                                        @endphp
                                        <td class="whitespace-nowrap px-4 py-4 text-center">
                                            @if ($hasRolePerm)
                                                <span class="badge bg-brand-100 text-brand-700 text-xs" title="Heredado del rol">Por rol</span>
                                            @elseif ($assignable)
                                                <label class="switch switch-sm" wire:key="user-perm-{{ $member['membership']->id }}-{{ $perm->value }}">
                                                    <input type="checkbox"
                                                        wire:click="toggleUserPermission('{{ $member['user']->id }}', '{{ $perm->value }}', '{{ $hasUserPerm ? 'false' : 'true' }}')"
                                                        wire:loading.attr="disabled"
                                                        {{ $hasUserPerm ? 'checked' : '' }}
                                                        role="switch"
                                                        aria-checked="{{ $hasUserPerm ? 'true' : 'false' }}"
                                                        aria-label="{{ $perm->label() }} para {{ $member['user']->name }}">
                                                    <span class="switch-slider"></span>
                                                </label>
                                            @else
                                                <span class="text-xs text-muted">—</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>

            <section class="space-y-3 md:hidden" aria-label="Listado de usuarios">
                @foreach ($members as $member)
                    @php
                        $show = true;
                        if ($search !== '') {
                            $show = stripos($member['user']->name, $search) !== false
                                || stripos($member['user']->email, $search) !== false;
                        }
                        if ($roleFilter !== '' && $member['membership']->role->value !== $roleFilter) {
                            $show = false;
                        }
                    @endphp
                    @if ($show)
                        <article wire:key="member-card-{{ $member['membership']->id }}" class="card p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-ink">{{ $member['user']->name }}</p>
                                    <p class="mt-0.5 truncate text-xs text-muted">{{ $member['user']->email }}</p>
                                </div>

                                @if ($member['membership']->active && $member['user']->active)
                                    <span class="shrink-0 badge bg-emerald-100 text-emerald-700">Activo</span>
                                @else
                                    <span class="shrink-0 badge bg-black/[0.04] text-muted">Inactivo</span>
                                @endif
                            </div>

                            <dl class="mt-3 grid grid-cols-2 gap-2 rounded-xl bg-canvas p-3 text-xs">
                                <div class="col-span-2">
                                    <dt class="font-medium text-muted">Rol</dt>
                                    <dd class="mt-0.5 font-semibold text-ink">{{ $member['membership']->role->label() }}</dd>
                                </div>
                                <div class="col-span-2">
                                    <dt class="font-medium text-muted">Permisos del rol</dt>
                                    <dd class="mt-0.5 text-sm text-ink-soft">
                                        {{ implode(', ', array_map(fn (string $p): string => \App\Enums\Permission::tryFrom($p)?->label() ?? $p, $member['role_permissions'])) }}
                                    </dd>
                                </div>
                            </dl>

                            <div class="mt-3 space-y-3">
                                @foreach ($userAssignablePermissions as $perm)
                                    @php
                                        $hasUserPerm = in_array($perm->value, $member['user_permissions'], true);
                                        $hasRolePerm = in_array($perm->value, $member['role_permissions'], true);
                                        $assignable = in_array($member['membership']->role, $perm->assignableRoles(), true);
                                    @endphp
                                    <div class="flex items-center justify-between">
                                        <div>
                                            <p class="text-sm font-medium text-ink">{{ $perm->label() }}</p>
                                            @if ($hasRolePerm)
                                                <p class="text-xs text-brand-600">Heredado del rol</p>
                                            @endif
                                        </div>
                                        @if ($assignable && ! $hasRolePerm)
                                            <label class="switch switch-sm" wire:key="user-perm-mobile-{{ $member['membership']->id }}-{{ $perm->value }}">
                                                <input type="checkbox"
                                                    wire:click="toggleUserPermission('{{ $member['user']->id }}', '{{ $perm->value }}', '{{ $hasUserPerm ? 'false' : 'true' }}')"
                                                    wire:loading.attr="disabled"
                                                    {{ $hasUserPerm ? 'checked' : '' }}
                                                    role="switch"
                                                    aria-checked="{{ $hasUserPerm ? 'true' : 'false' }}"
                                                    aria-label="{{ $perm->label() }}">
                                                <span class="switch-slider"></span>
                                            </label>
                                        @elseif (! $assignable)
                                            <span class="badge bg-black/[0.04] text-muted text-xs">No aplica</span>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </article>
                    @endif
                @endforeach
            </section>
        </section>

        @if ($members instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator && $members->hasPages())
            <section class="card p-3">
                {{ $members->links('components.pagination') }}
            </section>
        @endif
    @endif
</div>