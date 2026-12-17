@props([
    'from' => '',
    'to' => '',
    'presets',
    'wireTargets' => '',
])

<?php
    $hasActive = collect($presets)->contains('active', true);
?>

<div class="filter-period">
    {{-- Atajos --}}
    <x-filter-presets :presets="$presets" :wireTargets="$wireTargets" :hasActive="$hasActive" />

    {{-- Fechas: juntas cuando el contenedor lo permite --}}
    <div class="filter-period-dates">
        <div class="filter-date-field">
            <label for="{{ $from . '-from' ?? 'filters-from' }}" class="filter-date-label">Desde</label>
            <input id="{{ $from . '-from' ?? 'filters-from' }}" type="date" wire:model.live="{{ $from }}"
                class="filter-date-input tabular-nums">
        </div>

        <div class="filter-date-field">
            <label for="{{ $to . '-to' ?? 'filters-to' }}" class="filter-date-label">Hasta</label>
            <input id="{{ $to . '-to' ?? 'filters-to' }}" type="date" wire:model.live="{{ $to }}"
                class="filter-date-input tabular-nums">
        </div>
    </div>
</div>