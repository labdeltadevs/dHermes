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
    <button type="button" x-on:click="bellOpen = ! bellOpen" :aria-expanded="bellOpen" aria-haspopup="true"
        aria-label="Notificaciones"
        class="relative flex size-11 items-center justify-center rounded-xl border border-line bg-surface text-ink-soft transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-800">
        <svg xmlns="http://www.w3.org/2000/svg" class="icon"
            style="vertical-align: middle; fill: currentcolor; overflow: hidden;" version="1.1" viewBox="0 0 1024 1024"
            fill="#333333">
            <g id="SVGRepo_bgCarrier" stroke-width="0"></g>
            <g id="SVGRepo_tracerCarrier" stroke-linecap="round" stroke-linejoin="round"></g>
            <g id="SVGRepo_iconCarrier">
                <path
                    d="M512 203.190857c139.946667 0 233.374476 134.339048 237.177905 264.679619 1.462857 49.444571 9.606095 96.158476 28.281905 132.534857 5.948952 11.50781 14.140952 24.478476 23.600761 37.692953 18.041905 25.404952 18.285714 56.661333 7.021715 81.091047-11.312762 24.624762-35.59619 44.714667-68.071619 44.763429H283.989333c-32.426667 0-56.758857-20.138667-68.071619-44.763429a81.237333 81.237333 0 0 1 7.021715-81.091047c9.45981-13.214476 17.65181-26.185143 23.600761-37.692953 18.67581-36.376381 26.819048-83.090286 28.281905-132.534857C278.625524 337.529905 372.053333 203.190857 512 203.190857z m0 48.761905c-104.545524 0-185.10019 103.326476-188.416 217.380571-1.560381 52.857905-10.288762 107.812571-33.743238 153.356191a370.590476 370.590476 0 0 1-27.111619 43.641905 32.572952 32.572952 0 0 0-2.535619 32.475428c4.729905 10.24 13.458286 16.335238 23.795809 16.384h456.021334c10.337524 0 19.017143-6.095238 23.795809-16.384a32.572952 32.572952 0 0 0-2.535619-32.475428 370.44419 370.44419 0 0 1-27.111619-43.641905c-23.405714-45.543619-32.182857-100.449524-33.743238-153.356191-3.31581-114.102857-83.870476-217.380571-188.416-217.380571z"
                    fill="#1A1A1A"></path>
                <path
                    d="M512 316.952381c80.457143 0 138.873905 67.388952 138.142476 138.435048a24.380952 24.380952 0 0 1-48.761905-0.487619A89.770667 89.770667 0 0 0 512 365.714286a24.380952 24.380952 0 0 1 0-48.761905zM422.619429 739.57181a89.380571 89.380571 0 0 0 178.809904 0h48.761905a138.191238 138.191238 0 0 1-276.333714 0h48.761905zM487.619048 227.57181V170.666667a24.380952 24.380952 0 0 1 48.761904 0v56.905143a24.380952 24.380952 0 0 1-48.761904 0z"
                    fill="#1A1A1A"></path>
            </g>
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
                                <span @class([
                                    'mt-1.5 size-2 shrink-0 rounded-full',
                                    'bg-emerald-500' => ($data['kind'] ?? '') === 'success',
                                    'bg-rose-500' => ($data['kind'] ?? '') === 'danger',
                                    'bg-amber-500' => ($data['kind'] ?? '') === 'warning',
                                    'bg-black/20' => !in_array(
                                        $data['kind'] ?? '',
                                        ['success', 'danger', 'warning'],
                                        true),
                                ])></span>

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

                                    @if (!empty($data['tenant_name']))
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
