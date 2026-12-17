@props([
    'id',
    'label',
    'type' => 'text',
    'wireModel' => '',
    'placeholder' => '',
    'options' => [],
    'selected' => [],
    'multiple' => false,
    'searchIcon' => false,
    'wireLoadingTarget' => '',
])

@php
    $hasSearchIcon = $searchIcon;
    $hasLoading = $wireLoadingTarget !== '';
    $isSelect = $type === 'select';
    $isMultiSelect = $isSelect && $multiple;
    $isDate = $type === 'date';
@endphp

<div class="filter-field">
    <label for="{{ $id }}" class="filter-field-label">{{ $label }}</label>

    @if ($isMultiSelect)
        <x-multi-select :id="$id" :label="$label" :property="$wireModel"
            :options="$options" :selected="$selected" :placeholder="$placeholder" />
    @elseif ($isSelect)
        <select id="{{ $id }}" wire:model.live="{{ $wireModel }}" class="select filter-field-input">
            <option value="">{{ $placeholder ?: 'Todos' }}</option>
            @foreach ($options as $option)
                <option wire:key="opt-{{ $option['value'] ?? $option }}" value="{{ $option['value'] ?? $option }}">
                    {{ $option['label'] ?? $option }}
                </option>
            @endforeach
        </select>
    @elseif ($hasSearchIcon)
        <div class="filter-search-wrapper">
            <span class="filter-search-icon" aria-hidden="true">
                <svg wire:loading.remove wire:target="{{ $wireLoadingTarget }}" class="size-4" fill="none"
                    viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                    <path stroke-linecap="round" stroke-linejoin="round"
                        d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                </svg>

                <svg wire:loading wire:target="{{ $wireLoadingTarget }}" class="size-4 motion-safe:animate-spin" fill="none"
                    viewBox="0 0 24 24" aria-hidden="true">
                    <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2.5"
                        class="opacity-20" />
                    <path d="M12 3a9 9 0 019 9" stroke="currentColor" stroke-width="2.5"
                        stroke-linecap="round" />
                </svg>
            </span>

            <input id="{{ $id }}" type="search" wire:model.live.debounce.400ms="{{ $wireModel }}"
                placeholder="{{ $placeholder }}" autocomplete="off"
                class="filter-search-input">
        </div>
    @elseif ($isDate)
        <input id="{{ $id }}" type="date" wire:model.live="{{ $wireModel }}"
            class="filter-date-input tabular-nums">
    @else
        <input id="{{ $id }}" type="{{ $type }}" wire:model.live="{{ $wireModel }}"
            placeholder="{{ $placeholder }}" class="input filter-field-input">
    @endif
</div>