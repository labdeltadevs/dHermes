<?php

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Notificaciones')] class extends Component
{
    use WithPagination;

    public string $filter = 'all';

    public function updatedFilter(): void
    {
        $this->resetPage();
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
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $notifications = $user->notifications()
            ->when(
                $this->filter === 'unread',
                fn (Builder $query): Builder => $query->whereNull('read_at'),
            )
            ->orderByRaw('read_at is null desc')
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return $this->view()->with([
            'notifications' => $notifications,
            'unreadCount' => $user->unreadNotifications()->count(),
        ]);
    }
};
?>

<div class="space-y-5 sm:space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <x-breadcrumb :items="[
                ['label' => 'Inicio', 'url' => route('dashboard')],
                ['label' => 'Notificaciones'],
            ]" />
            <h1 class="page-title">Notificaciones</h1>
            <p class="mt-1.5 text-sm text-muted">
                Avisos del sistema y del estado de tus tareas encoladas.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('exports.index') }}" wire:navigate class="btn btn-outline">
                Mis exportaciones
            </a>

            @if ($unreadCount > 0)
                <button type="button" wire:click="markAllRead" class="btn btn-primary">
                    Marcar todas como leídas
                </button>
            @endif
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-2">
        <button type="button" wire:click="$set('filter', 'all')"
            class="rounded-xl border px-3 py-2 text-sm font-medium transition {{ $filter === 'all' ? 'border-ink bg-ink text-white' : 'border-line bg-surface text-ink-soft hover:border-brand-200' }}">
            Todas
        </button>
        <button type="button" wire:click="$set('filter', 'unread')"
            class="rounded-xl border px-3 py-2 text-sm font-medium transition {{ $filter === 'unread' ? 'border-ink bg-ink text-white' : 'border-line bg-surface text-ink-soft hover:border-brand-200' }}">
            Sin leer ({{ $unreadCount }})
        </button>
    </div>

    <section class="card p-2 sm:p-3">
        @if ($notifications->isEmpty())
            <p class="px-3 py-10 text-center text-sm text-muted">
                {{ $filter === 'unread' ? 'No tienes avisos sin leer.' : 'Todavía no tienes notificaciones.' }}
            </p>
        @else
            <ul class="divide-y divide-line">
                @foreach ($notifications as $notification)
                    @php $data = is_array($notification->data) ? $notification->data : []; @endphp

                    <li wire:key="notification-{{ $notification->id }}"
                        class="flex flex-col gap-3 px-2 py-4 sm:flex-row sm:items-start sm:gap-4 sm:px-3">
                        <span
                            @class([
                                'mt-1.5 size-2.5 shrink-0 rounded-full',
                                'bg-emerald-500' => ($data['kind'] ?? '') === 'success',
                                'bg-rose-500' => ($data['kind'] ?? '') === 'danger',
                                'bg-amber-500' => ($data['kind'] ?? '') === 'warning',
                                'bg-black/20' => ! in_array($data['kind'] ?? '', ['success', 'danger', 'warning'], true),
                            ])
                        ></span>

                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                <p
                                    class="text-sm {{ $notification->read_at === null ? 'font-semibold text-ink' : 'font-medium text-ink-soft' }}">
                                    {{ $data['title'] ?? 'Aviso' }}
                                </p>

                                @if ($notification->read_at === null)
                                    <span class="badge bg-brand-100 text-brand-700">Nueva</span>
                                @endif

                                @if (! empty($data['tenant_name']))
                                    <span class="text-xs text-muted">· {{ $data['tenant_name'] }}</span>
                                @endif
                            </div>

                            <p class="mt-1 text-sm text-muted">{{ $data['message'] ?? '' }}</p>

                            <p class="mt-1.5 text-xs text-muted">
                                {{ $notification->created_at?->format('d/m/Y H:i') }}
                                · {{ $notification->created_at?->diffForHumans() }}
                            </p>
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            @if (! empty($data['url']))
                                <a href="{{ route('notifications.open', $notification->id) }}" class="btn btn-dark btn-sm">
                                    {{ $data['action_label'] ?? 'Abrir' }}
                                </a>
                            @endif

                            @if ($notification->read_at === null)
                                <button type="button" wire:click="markRead('{{ $notification->id }}')"
                                    class="btn btn-outline btn-sm">
                                    Marcar leída
                                </button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="pt-3">
                {{ $notifications->links() }}
            </div>
        @endif
    </section>
</div>
