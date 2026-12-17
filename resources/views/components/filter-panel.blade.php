@props([
    'id' => 'filters',
    'heading' => 'Filtros',
    'activeCount' => 0,
    'summary' => '',
    'clearAction' => 'clearAllFilters',
    'wireTargets' => '',
])

@php
    $panelId = $id;
    $bodyId = $panelId . '-body';
    $headingId = $panelId . '-heading';
    $hasActive = $activeCount > 0;
    $collapsedSummary = $summary ?: 'Configurar periodo y criterios';
@endphp

<section x-data="{ open: false }" aria-labelledby="{{ $headingId }}"
    class="filter-panel">
    <header class="flex items-center gap-2 px-3 py-1.5 sm:px-4">
        <button type="button" @click="open = !open" :aria-expanded="open.toString()"
            aria-controls="{{ $bodyId }}"
            class="filter-toggle">
            <span class="filter-toggle-icon" aria-hidden="true">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 7h9m4 0h3M4 17h3m4 0h9" />
                    <circle cx="15" cy="7" r="2" />
                    <circle cx="9" cy="17" r="2" />
                </svg>
            </span>

            <div class="flex min-w-0 flex-1 flex-col gap-0.5 sm:flex-row sm:items-center sm:gap-3">
                <div class="flex shrink-0 items-center gap-2">
                    <h2 id="{{ $headingId }}" class="filter-title">
                        {{ $heading }}
                    </h2>

                    @if ($hasActive)
                        <span class="filter-count" title="{{ $activeCount }} filtros adicionales activos">
                            {{ $activeCount }}
                        </span>
                    @endif
                </div>

                <p x-show="!open" class="filter-summary" title="{{ $collapsedSummary }}">
                    {{ $collapsedSummary }}
                </p>
            </div>

            <span class="filter-hint" x-text="open ? 'Click para ocultar' : 'Click para ver'"></span>

            <svg class="filter-chevron" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                stroke-width="1.8" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" />
            </svg>
        </button>

        @if ($hasActive)
            <span class="filter-divider" aria-hidden="true"></span>

            <button type="button" wire:click="{{ $clearAction }}" wire:loading.attr="disabled"
                class="filter-clear">
                Limpiar
            </button>
        @endif
    </header>

    {{-- Contenido: comienza colapsado --}}
    <div id="{{ $bodyId }}" x-show="open" x-cloak x-transition.opacity.duration.150ms
        class="filter-body">
        <div wire:loading.class="opacity-60" class="filter-body-inner">
            {{ $slot }}
        </div>
    </div>
</section>