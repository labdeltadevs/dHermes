@if ($audit->isEmpty())
    <div class="empty-state">
        <p class="text-sm font-medium text-ink">No hay actividad de permisos registrada.</p>
    </div>
@else
    <section class="overflow-hidden card">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-line">
                <thead class="bg-canvas">
                    <tr>
                        <th class="table-head">Fecha</th>
                        <th class="table-head">Acción</th>
                        <th class="table-head">Entidad</th>
                        <th class="table-head">Detalles</th>
                        <th class="table-head">Actor</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($audit as $event)
                        <tr wire:key="audit-{{ $event->id }}">
                            <td class="whitespace-nowrap px-4 py-3 text-sm text-ink">
                                {{ $event->created_at->format('d/m/Y H:i:s') }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                @php
                                    $actionLabels = [
                                        'role.permission_granted' => 'Permiso otorgado a rol',
                                        'role.permission_revoked' => 'Permiso revocado a rol',
                                        'role.permissions_reset' => 'Rol restablecido a defaults',
                                        'user.permission_granted' => 'Permiso otorgado a usuario',
                                        'user.permission_revoked' => 'Permiso revocado a usuario',
                                    ];
                                @endphp
                                <span class="badge
                                    {{ in_array($event->action, ['role.permission_granted', 'user.permission_granted']) ? 'bg-emerald-100 text-emerald-700' : '' }}
                                    {{ in_array($event->action, ['role.permission_revoked', 'user.permission_revoked']) ? 'bg-rose-100 text-rose-700' : '' }}
                                    {{ $event->action === 'role.permissions_reset' ? 'bg-amber-100 text-amber-700' : '' }}">
                                    {{ $actionLabels[$event->action] ?? $event->action }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-sm text-ink-soft">
                                {{ $event->entity }}
                                @if ($event->entity_id)
                                    <span class="text-xs text-muted">#{{ Str::substr($event->entity_id, 0, 8) }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-sm text-ink-soft max-w-md">
                                @if ($event->details)
                                    @php
                                        $details = $event->details;
                                    @endphp
                                    <dl class="grid grid-cols-2 gap-1 text-xs">
                                        @if (isset($details['permission']))
                                            <dt class="text-muted">Permiso</dt>
                                            <dd class="font-medium">{{ $details['permission_label'] ?? $details['permission'] }}</dd>
                                        @endif
                                        @if (isset($details['role']))
                                            <dt class="text-muted">Rol</dt>
                                            <dd class="font-medium">{{ $details['role'] }}</dd>
                                        @endif
                                        @if (isset($details['before']) && isset($details['after']))
                                            <dt class="text-muted">Antes</dt>
                                            <dd class="font-medium">{{ $details['before'] ? 'Sí' : 'No' }}</dd>
                                            <dt class="text-muted">Después</dt>
                                            <dd class="font-medium">{{ $details['after'] ? 'Sí' : 'No' }}</dd>
                                        @endif
                                        @if (isset($details['added']) && is_array($details['added']))
                                            <dt class="text-muted">Agregados</dt>
                                            <dd class="font-medium">{{ implode(', ', array_map(fn (string $p): string => \App\Enums\Permission::tryFrom($p)?->label() ?? $p, $details['added'])) }}</dd>
                                        @endif
                                        @if (isset($details['removed']) && is_array($details['removed']))
                                            <dt class="text-muted">Quitados</dt>
                                            <dd class="font-medium">{{ implode(', ', array_map(fn (string $p): string => \App\Enums\Permission::tryFrom($p)?->label() ?? $p, $details['removed'])) }}</dd>
                                        @endif
                                    </dl>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-sm text-ink-soft">
                                @if ($event->causer)
                                    {{ $event->causer->name }}
                                    <br>
                                    <span class="text-xs text-muted">{{ $event->causer->email }}</span>
                                @else
                                    <span class="text-muted">Sistema</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif