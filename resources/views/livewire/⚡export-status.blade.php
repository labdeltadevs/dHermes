<?php

use App\Actions\Export\DeleteExports;
use App\Enums\ExportStatus;
use App\Models\Export;
use App\Models\User;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    public int $removedCount = 0;

    /**
     * El aviso del padre evita esperar al siguiente poll para mostrar la tarea nueva.
     */
    #[On('exports.requested')]
    public function refresh(): void
    {
        $this->removedCount = 0;
    }

    public function deleteAll(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $result = app(DeleteExports::class)->handle($user);

        $this->removedCount = $result['deleted'];
    }

    public function render()
    {
        $user = auth()->user();

        $recent = $user instanceof User ? Export::query()->where('user_id', $user->id)->latest()->limit(4)->get()->all() : [];

        $deletableCount =
            $user instanceof User
                ? Export::query()
                    ->where('user_id', $user->id)
                    ->whereIn('status', [ExportStatus::Done->value, ExportStatus::Failed->value])
                    ->count()
                : 0;

        return $this->view()->with([
            'recent' => $recent,
            'deletableCount' => $deletableCount,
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

<div @if ($hasActive) wire:poll.5s @endif>
    @if ($recent !== [])
        <div class="relative inline-block" x-data="{ open: false, confirmDelete: false }" x-on:click.outside="open = false; confirmDelete = false"
            x-on:keydown.escape.window="open = false; confirmDelete = false">

            {{-- Píldora resumen (una sola línea) --}}
            <button type="button" x-on:click="open = !open" :aria-expanded="open" aria-haspopup="true"
                class="inline-flex items-center gap-2 rounded-full border border-black/[0.08] bg-white py-1.5 px-2 text-xs shadow-[0_1px_2px_rgb(0_0_0/0.04)] transition hover:border-black/20 hover:bg-[#FAFAF8] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
                :class="open && 'border-black/20 bg-[#FAFAF8]'">

                <span class="relative flex size-4 shrink-0 items-center justify-center">
                    @if ($activeCount > 0)
                        {{-- Aro giratorio suave + núcleo fijo --}}
                        <span
                            class="absolute inset-0 animate-[spin_1.2s_linear_infinite] rounded-full border-[1.5px] border-brand-500/20 border-t-brand-500"></span>
                        <span class="size-1 rounded-full bg-brand-500"></span>
                    @elseif ($failedCount > 0 && $readyCount === 0)
                        <span class="size-2 rounded-full bg-rose-500 ring-4 ring-rose-500/15"></span>
                    @else
                        <span class="size-2 rounded-full bg-emerald-500 ring-4 ring-emerald-500/15"></span>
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
                    <div x-show="! confirmDelete" class="flex items-center justify-between gap-2">
                        <a href="{{ route('exports.index') }}" wire:navigate
                            class="inline-flex items-center gap-1 text-xs font-semibold text-brand-700 transition hover:text-brand-800">
                            Ver todas
                            <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                <path fill-rule="evenodd"
                                    d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z"
                                    clip-rule="evenodd" />
                            </svg>
                        </a>

                        @if ($deletableCount > 0)
                            <button type="button" x-on:click="confirmDelete = true"
                                class="inline-flex shrink-0 items-center gap-1.5 rounded-lg px-2 py-1 text-[11px] font-semibold text-rose-600 transition hover:bg-rose-50 hover:text-rose-700">
                                <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="2"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                </svg>
                                Borrar todas
                            </button>
                        @endif
                    </div>

                    <div x-show="confirmDelete" x-cloak class="space-y-2.5">
                        <p class="text-xs leading-5 text-ink-soft">
                            Se borrarán {{ $deletableCount }}
                            {{ $deletableCount === 1 ? 'exportación terminada o fallida' : 'exportaciones terminadas o fallidas' }}
                            y sus archivos. Las que están en curso se conservan.
                        </p>
                        <div class="flex items-center justify-end gap-2">
                            <button type="button" x-on:click="confirmDelete = false" class="btn btn-outline btn-sm">
                                Cancelar
                            </button>
                            <button type="button" wire:click="deleteAll" x-on:click="confirmDelete = false"
                                class="btn btn-danger btn-sm" wire:loading.attr="disabled" wire:target="deleteAll">
                                Borrar
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @elseif ($removedCount > 0)
        <span
            class="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700 shadow-[0_1px_2px_rgb(0_0_0/0.04)]">
            <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"
                aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
            </svg>
            {{ $removedCount }} {{ $removedCount === 1 ? 'exportación borrada' : 'exportaciones borradas' }}
        </span>
    @endif
</div>
