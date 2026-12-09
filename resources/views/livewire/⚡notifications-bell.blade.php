<?php

use App\Models\Export;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    #[Computed]
    public function unreadCount(): int
    {
        $user = auth()->user();

        return $user instanceof User ? $user->unreadNotifications()->count() : 0;
    }

    /**
     * @return list<Export>
     */
    #[Computed]
    public function activeExports(): array
    {
        $user = auth()->user();

        if (!$user instanceof User) {
            return [];
        }

        return Export::query()->withoutGlobalScope('tenant')->where('user_id', $user->id)->active()->latest()->limit(5)->get()->all();
    }

    /**
     * @return list<DatabaseNotification>
     */
    #[Computed]
    public function notifications(): array
    {
        $user = auth()->user();

        if (!$user instanceof User) {
            return [];
        }

        return $user->notifications()->orderByRaw('read_at is null desc')->latest()->limit(8)->get()->all();
    }

    public function markAllRead(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $user->unreadNotifications()->update(['read_at' => now()]);
    }

    public function markRead(string $notificationId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $user->unreadNotifications()->whereKey($notificationId)->get()->each(fn(DatabaseNotification $notification): bool => $notification->markAsRead());
    }

    public function render()
    {
        return $this->view()->with([
            'unread' => $this->unreadCount(),
        ]);
    }
};
?>

<div class="relative" wire:poll.30s x-data="{ bellOpen: false }" x-on:click.outside="bellOpen = false"
    x-on:keydown.escape.window="bellOpen = false">
    <button type="button" x-on:click="bellOpen = !bellOpen" :aria-expanded="bellOpen" aria-haspopup="dialog"
        aria-label="{{ $unread > 0 ? 'Notificaciones, ' . $unread . ' sin leer' : 'Notificaciones' }}"
        class="relative flex size-11 items-center justify-center rounded-xl border border-line bg-surface text-ink-soft shadow-sm transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
        :class="bellOpen && 'border-brand-200 bg-brand-50 text-brand-800'">
        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75"
            aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round"
                d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
        </svg>

        @if ($unread > 0)
            <span
                class="absolute -right-1 -top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-brand-600 px-1 text-[10px] font-bold leading-none text-white ring-2 ring-surface">
                {{ $unread > 99 ? '99+' : $unread }}
            </span>
        @endif
    </button>

    <div x-show="bellOpen" x-cloak x-transition:enter="transition ease-out duration-150"
        x-transition:enter-start="opacity-0 translate-y-1 scale-[0.98]"
        x-transition:enter-end="opacity-100 translate-y-0 scale-100"
        x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0" role="dialog" aria-label="Panel de notificaciones"
        class="fixed inset-x-3 top-[4.25rem] z-40 overflow-hidden rounded-2xl border border-line bg-surface shadow-pop sm:absolute sm:inset-x-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-[24rem]">
        <div class="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
            <div class="min-w-0">
                <p class="text-sm font-semibold text-ink">Notificaciones</p>
                <p class="mt-0.5 text-xs text-muted">
                    {{ $unread > 0 ? $unread . ' sin leer' : 'Todo al día' }}
                </p>
            </div>

            @if ($unread > 0)
                <button type="button" wire:click="markAllRead"
                    class="shrink-0 rounded-lg px-2 py-1 text-xs font-semibold text-brand-700 transition hover:bg-brand-50 hover:text-brand-800">
                    Marcar leídas
                </button>
            @endif
        </div>

        @if ($this->activeExports !== [])
            <div class="border-b border-line bg-canvas/70 px-4 py-3">
                <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-muted">Tareas en curso</p>
                <ul class="mt-2 space-y-2">
                    @foreach ($this->activeExports as $export)
                        <li wire:key="active-export-{{ $export->id }}"
                            class="flex items-start gap-2.5 rounded-xl border border-line bg-surface px-3 py-2.5">
                            <span class="mt-1.5 size-2 shrink-0 animate-pulse rounded-full bg-brand-500"></span>
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-ink">{{ $export->type->label() }}</p>
                                <p class="truncate text-xs text-muted">
                                    {{ $export->status->label() }}
                                    @if ($export->tenant?->name)
                                        · {{ $export->tenant->name }}
                                    @endif
                                </p>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="max-h-[min(28rem,calc(100dvh-9rem))] overflow-y-auto overscroll-contain p-2">
            @if ($this->notifications === [])
                <div class="px-4 py-10 text-center">
                    <span
                        class="mx-auto flex size-10 items-center justify-center rounded-full bg-black/[0.04] text-muted">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                        </svg>
                    </span>
                    <p class="mt-3 text-sm font-medium text-ink">Todavía no tienes avisos</p>
                    <p class="mt-1 text-xs text-muted">Cuando haya actividad, aparecerá aquí.</p>
                </div>
            @else
                <ul class="space-y-1">
                    @foreach ($this->notifications as $notification)
                        @php
                            $data = is_array($notification->data) ? $notification->data : [];
                            $kind = $data['kind'] ?? '';
                            $unreadItem = $notification->read_at === null;
                        @endphp
                        <li wire:key="notification-{{ $notification->id }}">
                            <a href="{{ route('notifications.open', $notification->id) }}"
                                class="flex items-start gap-3 rounded-xl px-3 py-2.5 transition hover:bg-brand-50 {{ $unreadItem ? 'bg-brand-50/50' : '' }}">
                                <span @class([
                                    'mt-1.5 size-2 shrink-0 rounded-full',
                                    'bg-emerald-500' => $kind === 'success',
                                    'bg-rose-500' => $kind === 'danger',
                                    'bg-amber-500' => $kind === 'warning',
                                    'bg-black/20' => !in_array($kind, ['success', 'danger', 'warning'], true),
                                ])></span>

                                <span class="min-w-0 flex-1">
                                    <span class="flex items-start justify-between gap-3">
                                        <span
                                            class="line-clamp-2 text-sm {{ $unreadItem ? 'font-semibold text-ink' : 'font-medium text-ink-soft' }}">
                                            {{ $data['title'] ?? 'Aviso' }}
                                        </span>
                                        <span class="shrink-0 pt-0.5 text-[11px] text-muted">
                                            {{ $notification->created_at?->diffForHumans(short: true) }}
                                        </span>
                                    </span>

                                    @if (!empty($data['message']))
                                        <span class="mt-0.5 line-clamp-2 block text-xs leading-5 text-muted">
                                            {{ $data['message'] }}
                                        </span>
                                    @endif

                                    @if (!empty($data['tenant_name']))
                                        <span
                                            class="mt-1.5 inline-flex max-w-full truncate rounded-md bg-brand-50 px-1.5 py-0.5 text-[11px] font-medium text-brand-700">
                                            {{ $data['tenant_name'] }}
                                        </span>
                                    @endif
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div class="border-t border-line bg-canvas/40 px-4 py-2.5">
            <a href="{{ route('notifications.index') }}" wire:navigate
                class="flex items-center justify-between text-xs font-semibold text-ink-soft transition hover:text-brand-800">
                Ver todas las notificaciones
                <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd"
                        d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z"
                        clip-rule="evenodd" />
                </svg>
            </a>
        </div>
    </div>
</div>
