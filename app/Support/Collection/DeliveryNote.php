<?php

namespace App\Support\Collection;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DeliveryNote
{
    public const MAX_DIGITS = 32;

    /**
     * Normaliza una nota de remisión: recorta espacios, vacíos → null.
     * No elimina ceros a la izquierda.
     */
    public static function normalize(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Reglas de validación Laravel para una nota de remisión.
     *
     * @return list<string>
     */
    public static function rule(): array
    {
        return [
            'nullable',
            'regex:/^\d{1,'.self::MAX_DIGITS.'}$/',
        ];
    }

    /**
     * Indica si el tenant exige nota de remisión.
     */
    public static function requires(Tenant $tenant): bool
    {
        return (bool) $tenant->requires_delivery_note;
    }

    /**
     * Mensaje de error cuando falta la nota y es obligatoria.
     */
    public static function errorForRequirement(): string
    {
        return 'La nota de remisión es obligatoria para esta empresa.';
    }

    /**
     * Valida que el número no esté ya asociado a otra factura en la empresa.
     * Lanza ValidationException si hay conflicto.
     */
    public static function assertUniqueNumber(string $tenantId, string $number, string $currentInvoiceId, ?string $editingInvoiceId = null): void
    {
        $exists = DB::table('invoice_delivery_notes')
            ->where('tenant_id', $tenantId)
            ->where('number', $number)
            ->where('invoice_id', '!=', $currentInvoiceId)
            ->when($editingInvoiceId !== null, fn ($q) => $q->where('invoice_id', '!=', $editingInvoiceId))
            ->exists();

        if ($exists) {
            $existing = DB::table('invoice_delivery_notes')
                ->join('invoices', function ($join) use ($tenantId) {
                    $join->on('invoice_delivery_notes.invoice_id', '=', 'invoices.id')
                        ->where('invoices.tenant_id', '=', $tenantId);
                })
                ->where('invoice_delivery_notes.tenant_id', $tenantId)
                ->where('invoice_delivery_notes.number', $number)
                ->where('invoice_delivery_notes.invoice_id', '!=', $currentInvoiceId)
                ->when($editingInvoiceId !== null, fn ($q) => $q->where('invoice_delivery_notes.invoice_id', '!=', $editingInvoiceId))
                ->select('invoices.number as invoice_number', 'invoices.num_at_card')
                ->first();

            $invoiceRef = ($existing->num_at_card ?? '') !== '' ? $existing->num_at_card : ($existing->invoice_number ?? '');

            throw ValidationException::withMessages([
                'delivery_note_number' => "La remisión {$number} ya está asociada a la factura {$invoiceRef}.",
            ]);
        }
    }
}
