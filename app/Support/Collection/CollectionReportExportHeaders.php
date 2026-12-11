<?php

namespace App\Support\Collection;

use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Models\Tenant;
use App\Models\User;

/**
 * Encabezados comunes de los exports del reporte de cobranzas (PDF y XLSX):
 * empresa, filtros legibles y usuario que genera el archivo.
 */
final class CollectionReportExportHeaders
{
    /**
     * @param  array{status: string|list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>}  $filters
     * @return array{tenantName: ?string, sellerNames: ?string, statusLabel: ?string, paymentMethodLabels: ?string, cityNames: ?string, generatedByName: string}
     */
    public static function for(User $user, array $filters): array
    {
        $tenantName = $user->currentTenantId() !== null
            ? Tenant::query()->whereKey($user->currentTenantId())->value('name')
            : null;

        $sellerNames = $filters['seller_user_id'] === []
            ? null
            : User::query()
                ->whereIn('id', $filters['seller_user_id'])
                ->orderBy('name')
                ->pluck('name')
                ->implode(', ');

        $statusValues = is_array($filters['status']) ? $filters['status'] : [$filters['status']];

        $statusLabels = collect($statusValues)
            ->map(fn (string $status): ?string => CollectionStatus::tryFrom($status)?->label())
            ->filter()
            ->implode(', ');

        $statusLabel = $statusLabels === '' ? null : $statusLabels;

        $paymentMethodLabels = collect($filters['payment_method'])
            ->map(fn (string $method): ?string => PaymentMethod::tryFrom($method)?->label())
            ->filter()
            ->implode(', ');

        $cityNames = $filters['city'] === [] ? null : implode(', ', $filters['city']);

        return [
            'tenantName' => is_string($tenantName) ? $tenantName : null,
            'sellerNames' => $sellerNames === '' ? null : $sellerNames,
            'statusLabel' => $statusLabel,
            'paymentMethodLabels' => $paymentMethodLabels === '' ? null : $paymentMethodLabels,
            'cityNames' => $cityNames,
            'generatedByName' => (string) $user->name,
        ];
    }
}
