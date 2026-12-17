<?php

namespace App\Support\Filters;

/**
 * Presets de periodo reutilizables para paneles de filtros.
 */
final class PeriodPresets
{
    /**
     * @return array<array{label: string, action: string, active: bool}>
     */
    public static function get(string $from, string $to): array
    {
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $last7From = now()->subDays(6)->toDateString();
        $last30From = now()->subDays(29)->toDateString();
        $thisMonthFrom = now()->startOfMonth()->toDateString();
        $thisMonthTo = now()->endOfMonth()->toDateString();

        return [
            ['label' => 'Hoy', 'action' => 'applyToday', 'active' => $from === $today && $to === $today],
            ['label' => 'Ayer', 'action' => 'applyYesterday', 'active' => $from === $yesterday && $to === $yesterday],
            ['label' => '7 días', 'action' => 'applyLast7Days', 'active' => $from === $last7From && $to === $today],
            ['label' => '30 días', 'action' => 'applyLast30Days', 'active' => $from === $last30From && $to === $today],
            ['label' => 'Este mes', 'action' => 'applyThisMonth', 'active' => $from === $thisMonthFrom && $to === $thisMonthTo],
        ];
    }

    /**
     * Comprueba si hay algún preset activo.
     *
     * @param  array<array{label: string, action: string, active: bool}>  $presets
     */
    public static function hasActive(array $presets): bool
    {
        return collect($presets)->contains('active', true);
    }

    /**
     * Devuelve los valores por defecto (hoy).
     *
     * @return array{from: string, to: string}
     */
    public static function defaults(): array
    {
        $today = now()->toDateString();

        return ['from' => $today, 'to' => $today];
    }

    /**
     * Acciones para aplicar presets (para usar en wire:click).
     */
    public const ACTIONS = [
        'applyToday' => 'today',
        'applyYesterday' => 'yesterday',
        'applyLast7Days' => 'last7',
        'applyLast30Days' => 'last30',
        'applyThisMonth' => 'thisMonth',
    ];
}
