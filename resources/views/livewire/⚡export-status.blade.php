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

        $recent = $user instanceof User ? Export::query()->where('user_id', $user->id)->latest()->limit(4)->get()->all() : [];

        return $this->view()->with([
            'recent' => $recent,
            'hasActive' => collect($recent)->contains(fn(Export $export): bool => $export->status->isActive()),
        ]);
    }
};
?>

@php
    $recentCollection = collect($recent);
    $activeCount = $recentCollection->filter(fn($export) => $export->status->isActive())->count();
    $readyCount = $recentCollection->filter(fn($export) => $export->isDownloadable())->count();
    $failedCount = $recentCollection->filter(fn($export) => $export->status === ExportStatus::Failed)->count();
@endphp

<div @if ($hasActive) wire:poll.10s @endif>
    @if ($recent !== [])
        <div class="relative inline-block" x-data="{ open: false }" x-on:click.outside="open = false"
            x-on:keydown.escape.window="open = false">

            {{-- Píldora resumen (una sola línea) --}}
            <button type="button" x-on:click="open = !open" :aria-expanded="open" aria-haspopup="true"
                class="inline-flex items-center gap-2 rounded-full border border-black/[0.08] bg-white py-1.5 pl-3 pr-2.5 text-xs shadow-[0_1px_2px_rgb(0_0_0/0.04)] transition hover:border-black/20 hover:bg-[#FAFAF8] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
                :class="open && 'border-black/20 bg-[#FAFAF8]'">

                <span class="relative flex size-2 shrink-0">
                    @if ($activeCount > 0)
                        <span class="absolute inline-flex size-full animate-ping rounded-full bg-brand-500/60"></span>
                        <span class="relative inline-flex size-2 rounded-full bg-brand-500"></span>
                    @elseif ($failedCount > 0 && $readyCount === 0)
                        <span class="relative inline-flex size-2 rounded-full bg-rose-500"></span>
                    @else
                        <span class="relative inline-flex size-2 rounded-full bg-emerald-500"></span>
                    @endif
                </span>

                <span class="font-semibold text-ink">Exportaciones</span>

                <span class="hidden items-center gap-1.5 text-muted sm:inline-flex">
                    @if ($activeCount > 0)
                        <span class="text-brand-700">{{ $activeCount }} en curso</span>
                    @endif
                    @if ($readyCount > 0)
                        @if ($activeCount > 0)
                            <span class="text-black/20">·</span>
                        @endif
                        <span class="text-emerald-700">{{ $readyCount }}
                            {{ $readyCount === 1 ? 'lista' : 'listas' }}</span>
                    @endif
                    @if ($failedCount > 0)
                        <span class="text-black/20">·</span>
                        <span class="text-rose-600">{{ $failedCount }}
                            {{ $failedCount === 1 ? 'fallida' : 'fallidas' }}</span>
                    @endif
                </span>

                {{-- En móvil: solo contador total --}}
                <span
                    class="rounded-full bg-black/[0.06] px-1.5 py-0.5 text-[10.5px] font-semibold tabular-nums text-muted sm:hidden">
                    {{ $recentCollection->count() }}
                </span>

                <svg class="size-3.5 shrink-0 text-black/40 transition-transform duration-200"
                    :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2"
                    viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                </svg>
            </button>

            {{-- Popover con el detalle --}}
            <div x-show="open" x-cloak x-transition:enter="transition ease-out duration-150"
                x-transition:enter-start="opacity-0 -translate-y-1 scale-[0.98]"
                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                class="absolute left-0 z-30 mt-2 w-[min(92vw,22rem)] origin-top-left overflow-hidden rounded-2xl border border-black/[0.07] bg-white shadow-pop">

                <div
                    class="flex items-center justify-between gap-2 border-b border-black/[0.06] bg-[#FAFAF8] px-4 py-2.5">
                    <p class="text-[11px] font-semibold uppercase tracking-[0.08em] text-black/50">Tus exportaciones</p>
                    <span
                        class="rounded-full bg-black/[0.06] px-1.5 py-0.5 text-[10.5px] font-semibold tabular-nums text-muted">
                        {{ $recentCollection->count() }}
                    </span>
                </div>

                <ul
                    class="max-h-72 divide-y divide-black/[0.05] overflow-y-auto overscroll-contain [scrollbar-width:thin]">
                    @foreach ($recent as $export)
                        <li wire:key="export-status-{{ $export->id }}"
                            class="flex items-center gap-3 px-4 py-2.5 transition-colors hover:bg-black/[0.02]">
                            <span @class([
                                'size-2 shrink-0 rounded-full',
                                'animate-pulse bg-brand-500' => $export->status->isActive(),
                                'bg-emerald-500' => $export->status === ExportStatus::Done,
                                'bg-rose-500' => $export->status === ExportStatus::Failed,
                            ])></span>

                            <div class="min-w-0 flex-1">
                                <p class="truncate text-[13px] font-medium text-ink">{{ $export->type->label() }}</p>
                                <p class="truncate text-[11px] text-muted">{{ $export->status->label() }}</p>
                            </div>

                            @if ($export->isDownloadable())
                                <a href="{{ route('exports.download', $export->id) }}"
                                    class="inline-flex shrink-0 items-center gap-1 rounded-lg border border-black/[0.08] bg-white px-2 py-1 text-[11px] font-semibold text-brand-700 transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-800">
                                    <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="2"
                                        viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                                    </svg>
                                    Descargar
                                </a>
                            @endif
                        </li>
                    @endforeach
                </ul>

                <div class="border-t border-black/[0.06] bg-[#FAFAF8]/70 px-4 py-2.5">
                    <a href="{{ route('exports.index') }}" wire:navigate
                        class="flex items-center justify-between text-xs font-semibold text-brand-700 transition hover:text-brand-800">
                        Ver todas
                        <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd"
                                d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z"
                                clip-rule="evenodd" />
                        </svg>
                    </a>
                </div>
            </div>
        </div>
    @endif
</div>
