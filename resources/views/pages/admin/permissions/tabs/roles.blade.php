<div class="space-y-4">
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <div>
            <label for="permissions-group-filter" class="label">Módulo</label>
            <select id="permissions-group-filter" wire:model.live="groupFilter" class="select">
                <option value="">Todos los módulos</option>
                @foreach ($groups as $group)
                    <option value="{{ $group->value }}">{{ $group->label() }}</option>
                @endforeach
            </select>
        </div>
    </div>

    @foreach ($groups as $group)
        @php
            $groupPermissions = collect($roleMatrix[$roles[0]->value])
                ->where('group', $group->value)
                ->values();
        @endphp

        @if (($groupFilter === '' || $groupFilter === $group->value) && $groupPermissions->isNotEmpty())
            <section class="card">
                <header class="border-b border-line bg-canvas px-4 py-3">
                    <h3 class="font-semibold text-ink">{{ $group->label() }}</h3>
                </header>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-line">
                        <thead class="bg-canvas">
                            <tr>
                                <th class="table-head sticky left-0 z-10 w-48">Permiso</th>
                                <th class="table-head w-20 text-center">Riesgo</th>
                                @foreach ($roles as $role)
                                    <th class="table-head w-32 text-center">{{ $role->label() }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($groupPermissions as $perm)
                                @php
                                    $permissionEnum = \App\Enums\Permission::tryFrom($perm['permission']);
                                    $riskEnum = \App\Enums\PermissionRisk::tryFrom($perm['risk']);
                                @endphp
                                <tr wire:key="perm-{{ $perm['permission'] }}">
                                    <td class="sticky left-0 z-10 bg-surface px-4 py-3">
                                        <div>
                                            <p class="text-sm font-medium text-ink">{{ $perm['label'] }}</p>
                                            <p class="mt-0.5 max-w-md text-xs text-muted">
                                                {{ $permissionEnum?->description() }}
                                            </p>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap bg-surface px-4 py-3 text-center">
                                        <span class="badge bg-{{ $riskEnum?->color() }}-100 text-{{ $riskEnum?->color() }}-700">
                                            {{ $riskEnum?->label() }}
                                        </span>
                                    </td>
                                    @foreach ($roles as $role)
                                        @php
                                            $rolePerm = collect($roleMatrix[$role->value])
                                                ->firstWhere('permission', $perm['permission']);
                                            $has = (bool) ($rolePerm['has'] ?? false);
                                            $mandatory = (bool) ($rolePerm['mandatory'] ?? false);
                                        @endphp
                                        <td class="whitespace-nowrap px-4 py-3 text-center">
                                            @if ($mandatory)
                                                <span class="badge bg-brand-100 text-xs text-brand-700" title="Obligatorio para este rol">Requerido</span>
                                            @else
                                                <label class="switch switch-sm" wire:key="role-perm-{{ $role->value }}-{{ $perm['permission'] }}">
                                                    <input type="checkbox"
                                                        wire:click="toggleRolePermission('{{ $role->value }}', '{{ $perm['permission'] }}', '{{ $has ? 'false' : 'true' }}')"
                                                        wire:loading.attr="disabled"
                                                        {{ $has ? 'checked' : '' }}
                                                        role="switch"
                                                        aria-checked="{{ $has ? 'true' : 'false' }}"
                                                        aria-label="{{ $perm['label'] }} para {{ $role->label() }}">
                                                    <span class="switch-slider"></span>
                                                </label>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <footer class="flex justify-end border-t border-line bg-canvas px-4 py-3">
                    @foreach ($roles as $role)
                        @php
                            $hasNonMandatory = collect($roleMatrix[$role->value])
                                ->where('group', $group->value)
                                ->where('mandatory', false)
                                ->isNotEmpty();
                        @endphp
                        @if ($hasNonMandatory)
                            <button type="button"
                                wire:click="resetRole('{{ $role->value }}')"
                                wire:loading.attr="disabled"
                                class="btn btn-ghost btn-sm mr-2"
                                onclick="return confirm('¿Restablecer el rol {{ $role->label() }} a sus permisos por defecto? Se perderán los cambios manuales.')">
                                Restablecer {{ $role->label() }}
                            </button>
                        @endif
                    @endforeach
                </footer>
            </section>
        @endif
    @endforeach
</div>
