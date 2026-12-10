<?php

use App\Actions\Export\RequeueExport;
use App\Enums\ExportStatus;
use App\Models\Export;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Mis exportaciones')] class extends Component
{
    use WithPagination;

    public string $status = '';

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function retry(string $exportId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $export = Export::query()->findOrFail($exportId);

        Gate::forUser($user)->authorize('retry', $export);

        if ($export->status !== ExportStatus::Failed) {
            return;
        }

        app(RequeueExport::class)->handle($export, $user, 'manual');

        session()->flash('status', 'Exportación reenviada a la cola.');
    }

    public function render()
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $query = Export::query()
            ->with('tenant:id,name')
            ->where('user_id', $user->id)
            ->when(
                $this->status !== '',
                fn (Builder $query): Builder => $query->where('status', $this->status),
            )
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $hasActive = Export::query()
            ->where('user_id', $user->id)
            ->active()
            ->exists();

        return $this->view()->with([
            'exports' => $query,
            'statuses' => ExportStatus::cases(),
            'hasActive' => $hasActive,
        ]);
    }
};
?>

<div class="space-y-5 sm:space-y-6" @if ($hasActive) wire:poll.10s @endif>
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <x-breadcrumb :items="[
                ['label' => 'Inicio', 'url' => route('dashboard')],
                ['label' => 'Exportaciones'],
            ]" />
            <h1 class="page-title">Mis exportaciones</h1>
            <p class="mt-1.5 text-sm text-muted">
                Archivos generados en segundo plano. Cada descarga verifica su huella SHA-256 antes de entregarse.
            </p>
        </div>

        <a href="{{ route('notifications.index') }}" wire:navigate class="btn btn-outline">
            Notificaciones
        </a>
    </div>

    @if ($hasActive)
        <div class="flex items-center gap-2 rounded-xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800">
            <span class="size-2 animate-pulse rounded-full bg-brand-600"></span>
            Tienes exportaciones en curso. Esta lista se actualiza sola.
        </div>
    @endif

    <section class="overflow-hidden rounded-2xl border border-black/[0.07] bg-white shadow-[0_1px_2px_rgb(0_0_0/0.04)]">
        <div class="flex flex-wrap items-center gap-2 border-b border-black/[0.06] bg-[#FAFAF8] px-4 py-3">
            <span class="text-xs font-semibold uppercase tracking-[0.08em] text-black/50">Estado</span>

            <button type="button" wire:click="$set('status', '')"
                class="rounded-lg border px-2.5 py-1 text-xs font-medium transition {{ $status === '' ? 'border-ink bg-white text-ink' : 'border-black/10 bg-white text-muted hover:border-black/20' }}">
                Todos
            </button>

            @foreach ($statuses as $state)
                <button type="button" wire:click="$set('status', '{{ $state->value }}')"
                    class="rounded-lg border px-2.5 py-1 text-xs font-medium transition {{ $status === $state->value ? 'border-ink bg-white text-ink' : 'border-black/10 bg-white text-muted hover:border-black/20' }}">
                    {{ $state->label() }}
                </button>
            @endforeach
        </div>

        @if ($exports->isEmpty())
            <p class="px-4 py-10 text-center text-sm text-muted">
                Todavía no pediste ningún archivo.
            </p>
        @else
            <ul class="divide-y divide-black/[0.06]">
                @foreach ($exports as $export)
                    <li wire:key="export-{{ $export->id }}"
                        class="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold text-ink">{{ $export->type->label() }}</p>

                            <p class="mt-1 text-xs text-muted">
                                {{ $export->created_at?->format('d/m/Y H:i') }}
                                @if ($export->tenant?->name)
                                    · {{ $export->tenant->name }}
                                @endif
                                @if ($export->size_bytes !== null)
                                    · {{ number_format($export->size_bytes / 1024, 0, ',', '.') }} KB
                                @endif
                                @if ($export->expires_at !== null)
                                    · vence el {{ $export->expires_at->format('d/m/Y') }}
                                @endif
                            </p>

                            @if ($export->status === ExportStatus::Failed && $export->error !== null)
                                <p class="mt-1 text-xs text-rose-600">{{ $export->error }}</p>
                            @endif

                            @if ($export->file_name !== null)
                                <p class="mt-1 truncate font-mono text-[11px] text-black/45">{{ $export->file_name }}</p>
                            @endif
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            <span
                                @class([
                                    'badge',
                                    'bg-emerald-100 text-emerald-800' => $export->status === ExportStatus::Done,
                                    'bg-brand-100 text-brand-700' => $export->status === ExportStatus::Processing,
                                    'bg-black/[0.05] text-muted' => $export->status === ExportStatus::Queued,
                                    'bg-rose-100 text-rose-700' => $export->status === ExportStatus::Failed,
                                ])
                            >
                                {{ $export->status->label() }}
                            </span>

                            @if ($export->isDownloadable())
                                <a href="{{ route('exports.download', $export->id) }}" class="btn btn-dark btn-sm">
                                    Descargar
                                </a>
                            @endif

                            @if ($export->status === ExportStatus::Failed)
                                <button type="button" wire:click="retry('{{ $export->id }}')"
                                    class="btn btn-outline btn-sm" wire:loading.attr="disabled">
                                    Reintentar
                                </button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="px-4 py-3">
                {{ $exports->links() }}
            </div>
        @endif
    </section>
</div>
