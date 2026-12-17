@props([
    'presets',
    'wireTargets' => '',
    'hasActive' => false,
])

<div class="filter-period-presets">
    <div class="filter-period-label">
        <span>Periodo</span>

        @unless ($hasActive)
            <span class="filter-period-hint">· Personalizado</span>
        @endunless
    </div>

    <div role="group" aria-label="Rangos de fecha rápidos" class="filter-preset-group">
        @foreach ($presets as $preset)
            <button type="button" wire:click="{{ $preset['action'] }}"
                wire:loading.attr="disabled"
                wire:target="{{ $wireTargets }}"
                aria-pressed="{{ $preset['active'] ? 'true' : 'false' }}"
                @class([
                    'filter-preset',
                    'filter-preset-active' => $preset['active'],
                    'filter-preset-inactive' => !$preset['active'],
                ])>
                {{ $preset['label'] }}
            </button>
        @endforeach
    </div>
</div>