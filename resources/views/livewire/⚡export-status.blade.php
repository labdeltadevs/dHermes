<?php

use App\Enums\ExportStatus;
use App\Models\Export;
use App\Models\User;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    /**
     * El aviso del padre evita esperar al siguiente poll para mostrar la tarea nueva.
     */
    #[On('exports.requested')]
    public function refresh(): void {}

    public function render()
    {
        $user = auth()->user();

        $recent = $user instanceof User
            ? Export::query()->where('user_id', $user->id)->latest()->limit(4)->get()->all()
            : [];

        return $this->view()->with([
            'recent' => $recent,
            'hasActive' => collect($recent)->contains(fn (Export $export): bool => $export->status->isActive()),
        ]);
    }
};
?>

<div @if ($hasActive) wire:poll.20s @endif>
@if ($recent !== [])
    <div class="rounded-2xl border border-black/[0.07] bg-white px-4 py-3 shadow-[0_1px_2px_rgb(0_0_0/0.04)]">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-xs font-semibold uppercase tracking-[0.08em] text-black/50">Tus exportaciones</p>

            <a href="{{ route('exports.index') }}" wire:navigate
                class="text-xs font-semibold text-brand-700 hover:text-brand-800">
                Ver todas
            </a>
        </div>

        <ul class="mt-2 flex flex-wrap gap-2">
            @foreach ($recent as $export)
                <li wire:key="export-status-{{ $export->id }}"
                    class="flex flex-wrap items-center gap-2 rounded-xl border border-black/[0.07] bg-[#FAFAF8] px-3 py-1.5 text-xs">
                    <span
                        @class([
                            'size-1.5 shrink-0 rounded-full',
                            'animate-pulse bg-brand-500' => $export->status->isActive(),
                            'bg-emerald-500' => $export->status === ExportStatus::Done,
                            'bg-rose-500' => $export->status === ExportStatus::Failed,
                        ])
                    ></span>

                    <span class="font-medium text-ink">{{ $export->type->label() }}</span>
                    <span class="text-muted">{{ $export->status->label() }}</span>

                    @if ($export->isDownloadable())
                        <a href="{{ route('exports.download', $export->id) }}"
                            class="font-semibold text-brand-700 hover:text-brand-800">
                            Descargar
                        </a>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif
</div>
