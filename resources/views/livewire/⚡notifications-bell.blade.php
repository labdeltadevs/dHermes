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

        if (! $user instanceof User) {
            return [];
        }

        return Export::query()
            ->withoutGlobalScope('tenant')
            ->where('user_id', $user->id)
            ->active()
            ->latest()
            ->limit(5)
            ->get()
            ->all();
    }

    /**
     * @return list<DatabaseNotification>
     */
    #[Computed]
    public function notifications(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return $user->notifications()
            ->orderByRaw('read_at is null desc')
            ->latest()
            ->limit(8)
            ->get()
            ->all();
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

        $user->unreadNotifications()
            ->whereKey($notificationId)
            ->get()
            ->each(fn (DatabaseNotification $notification): bool => $notification->markAsRead());
    }

    public function render()
    {
        return $this->view()->with([
            'unread' => $this->unreadCount(),
        ]);
    }
};
?>

<div
    class="relative"
    wire:poll.30s
    x-data="{ bellOpen: false }"
    x-on:click.outside="bellOpen = false"
    x-on:keydown.escape.window="bellOpen = false"
>
    <button type="button" x-on:click="bellOpen = ! bellOpen" :aria-expanded="bellOpen" aria-haspopup="true"
        aria-label="Notificaciones"
        class="relative flex size-11 items-center justify-center rounded-xl border border-line bg-surface text-ink-soft transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-800">
        <svg class="size-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"
            aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round"
                d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c-1.732.64-3.56 1.085-5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a2.985 2.985 0 1 1-5.714 0" />
        </svg>

        @if ($unread > 0)
            <span
                class="absolute -right-1 -top-1 min-w-5 rounded-full bg-brand-600 px-1.5 py-0.5 text-center text-[10px] font-bold leading-none text-white">
                {{ $unread > 99 ? '99+' : $unread }}
            </span>
        @endif
    </button>

    <div x-show="bellOpen" x-cloak x-transition.origin.top.right
        class="absolute right-0 z-40 mt-2 w-[min(92vw,22rem)] origin-top-right rounded-2xl border border-line bg-surface shadow-pop">
        <div class="flex items-center justify-between gap-2 border-b border-line px-4 py-3">
            <p class="text-sm font-semibold text-ink">Notificaciones</p>

            @if ($unread > 0)
                <button type="button" wire:click="markAllRead"
                    class="text-xs font-medium text-brand-700 transition hover:text-brand-800">
                    Marcar todas como leídas
                </button>
            @endif
        </div>

        @if ($this->activeExports !== [])
            <div class="border-b border-line bg-canvas/60 px-4 py-3">
                <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-muted">Tareas en curso</p>
                <ul class="mt-2 space-y-2">
                    @foreach ($this->activeExports as $export)
                        <li wire:key="active-export-{{ $export->id }}" class="flex items-start gap-2.5">
                            <span class="mt-0.5 size-2 shrink-0 animate-pulse rounded-full bg-brand-500"></span>
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-ink">{{ $export->type->label() }}</p>
                                <p class="text-xs text-muted">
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

        <div class="max-h-96 overflow-y-auto p-2">
            @if ($this->notifications === [])
                <p class="px-3 py-8 text-center text-sm text-muted">Todavía no tienes avisos.</p>
            @else
                <ul class="space-y-1">
                    @foreach ($this->notifications as $notification)
                        @php $data = is_array($notification->data) ? $notification->data : []; @endphp
                        <li wire:key="notification-{{ $notification->id }}">
                            <a href="{{ route('notifications.open', $notification->id) }}"
                                class="flex items-start gap-3 rounded-xl px-3 py-2.5 transition hover:bg-brand-50">
                                <span
                                    @class([
                                        'mt-1.5 size-2 shrink-0 rounded-full',
                                        'bg-emerald-500' => ($data['kind'] ?? '') === 'success',
                                        'bg-rose-500' => ($data['kind'] ?? '') === 'danger',
                                        'bg-amber-500' => ($data['kind'] ?? '') === 'warning',
                                        'bg-black/20' => ! in_array($data['kind'] ?? '', ['success', 'danger', 'warning'], true),
                                    ])
                                ></span>

                                <span class="min-w-0 flex-1">
                                    <span class="flex items-baseline justify-between gap-2">
                                        <span
                                            class="truncate text-sm {{ $notification->read_at === null ? 'font-semibold text-ink' : 'font-medium text-ink-soft' }}">
                                            {{ $data['title'] ?? 'Aviso' }}
                                        </span>
                                        <span class="shrink-0 text-[11px] text-muted">
                                            {{ $notification->created_at?->diffForHumans() }}
                                        </span>
                                    </span>

                                    <span class="mt-0.5 block text-xs text-muted">{{ $data['message'] ?? '' }}</span>

                                    @if (! empty($data['tenant_name']))
                                        <span
                                            class="mt-1 inline-block truncate text-[11px] font-medium text-brand-700">{{ $data['tenant_name'] }}</span>
                                    @endif
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div class="border-t border-line px-4 py-2.5">
            <a href="{{ route('notifications.index') }}" wire:navigate
                class="text-xs font-semibold text-ink-soft transition hover:text-brand-800">
                Ver todas las notificaciones
            </a>
        </div>
    </div>
</div>
