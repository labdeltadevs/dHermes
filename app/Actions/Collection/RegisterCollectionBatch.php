<?php

namespace App\Actions\Collection;

use App\Enums\CollectionKind;
use App\Enums\CollectionStatus;
use App\Models\CollectionEvent;
use App\Models\Invoice;
use App\Models\User;
use App\Support\Collection\CollectionProofStorage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class RegisterCollectionBatch
{
    /**
     * Registra un cobro independiente por cliente dentro de una sola
     * transacción: si un grupo falla, no queda ningún cobro registrado.
     *
     * Cada grupo se delega en RegisterCollectionBlock, que conserva la
     * invariante de un mismo cliente y una misma moneda por cobro. Los
     * grupos de una sola factura se registran por el saldo capturado en
     * «amount» o «expected_total»; los de dos o más facturas, por el total
     * esperado del grupo.
     *
     * @param  list<string>  $invoiceIds
     * @param  array<string, array{payment_method?: mixed, voucher_code?: mixed, local_amount?: mixed, proof?: mixed, amount?: mixed, expected_total?: mixed}>  $paymentsByCustomer
     * @param  array{currency?: mixed, delivered_by_user_id?: mixed, collected_on?: mixed, notes?: mixed, delivery_notes?: array<string, string>}  $data
     * @return list<CollectionEvent>
     */
    public function handle(User $seller, array $invoiceIds, array $paymentsByCustomer, array $data): array
    {
        $tenantId = $seller->currentTenantId();

        abort_if($tenantId === null, 403);

        $normalizedIds = $this->normalizeInvoiceIds($invoiceIds);
        $invoices = $this->resolveInvoices($seller, $tenantId, $normalizedIds);

        $currencies = $invoices->pluck('currency')->unique()->values();

        if ($currencies->count() > 1) {
            throw ValidationException::withMessages([
                'invoices' => 'Todas las facturas seleccionadas deben estar en la misma moneda.',
            ]);
        }

        /** @var Collection<string, Collection<int, Invoice>> $groups */
        $groups = $invoices->groupBy(fn (Invoice $invoice): string => (string) $invoice->customer_id);

        $customerIds = [];

        foreach ($groups as $customerId => $group) {
            $customerIds[] = (string) $customerId;
        }

        $this->assertPaymentsCoverGroups($paymentsByCustomer, $customerIds);
        $this->assertVouchersAreAvailable($tenantId, $paymentsByCustomer);

        $deliveryNotes = $data['delivery_notes'] ?? [];

        $created = [];

        try {
            return DB::transaction(function () use ($seller, $groups, $customerIds, $paymentsByCustomer, $data, $deliveryNotes, &$created): array {
                $events = [];
                /** @var array<string, int> $voucherCounters */
                $voucherCounters = [];

                foreach ($customerIds as $customerId) {
                    $group = $groups->get($customerId);
                    $payment = $paymentsByCustomer[$customerId];

                    $voucherCode = trim((string) ($payment['voucher_code'] ?? ''));
                    $voucherItem = 0;

                    if ($voucherCode !== '') {
                        $voucherCounters[$voucherCode] = ($voucherCounters[$voucherCode] ?? 0) + 1;
                        $voucherItem = $voucherCounters[$voucherCode];
                    }

                    $total = $group->reduce(
                        fn (string $carry, Invoice $invoice): string => bcadd($carry, $this->moneyString($invoice->balance), 6),
                        '0.000000',
                    );

                    $expectedTotal = $this->expectedTotal($payment);

                    $groupInvoiceIds = [];

                    foreach ($group as $groupInvoice) {
                        $groupInvoiceIds[] = $groupInvoice->id;
                    }

                    // Filtrar notas de remisión para las facturas de este grupo
                    $groupDeliveryNotes = [];
                    foreach ($groupInvoiceIds as $invoiceId) {
                        if (isset($deliveryNotes[$invoiceId])) {
                            $groupDeliveryNotes[$invoiceId] = $deliveryNotes[$invoiceId];
                        }
                    }

                    $payload = [
                        'currency' => $data['currency'] ?? $group->first()->currency,
                        'local_amount' => $payment['local_amount'] ?? null,
                        'payment_method' => $payment['payment_method'] ?? null,
                        'delivered_by_user_id' => $data['delivered_by_user_id'] ?? null,
                        'collected_on' => $data['collected_on'] ?? null,
                        'notes' => $data['notes'] ?? null,
                        'voucher_code' => $voucherCode === '' ? null : $voucherCode,
                        'voucher_item' => $voucherItem,
                        'proof' => $payment['proof'] ?? null,
                        'kind' => CollectionKind::Full->value,
                        'delivery_notes' => $groupDeliveryNotes,
                    ];

                    if ($group->count() === 1) {
                        $payload['amount'] = $payment['amount']
                            ?? $expectedTotal
                            ?? $group->first()->balance;
                    } else {
                        $payload['expected_total'] = $expectedTotal ?? $total;
                    }

                    $events[] = app(RegisterCollectionBlock::class)->handle(
                        $seller,
                        $groupInvoiceIds,
                        $payload,
                    );

                    $created = $events;
                }

                return $events;
            });
        } catch (\Throwable $exception) {
            foreach ($created as $event) {
                $this->deleteStoredProof($event);
            }

            throw $exception;
        }
    }

    /**
     * @param  list<string>  $invoiceIds
     * @return list<string>
     */
    private function normalizeInvoiceIds(array $invoiceIds): array
    {
        $normalized = [];

        foreach ($invoiceIds as $invoiceId) {
            $invoiceId = trim($invoiceId);

            if ($invoiceId === '') {
                continue;
            }

            $normalized[] = $invoiceId;
        }

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'invoices' => 'Selecciona al menos una factura.',
            ]);
        }

        if (count($normalized) !== count(array_unique($normalized))) {
            throw ValidationException::withMessages([
                'invoices' => 'No repitas una misma factura en la selección.',
            ]);
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $invoiceIds
     * @return Collection<int, Invoice>
     */
    private function resolveInvoices(User $seller, string $tenantId, array $invoiceIds): Collection
    {
        $invoices = Invoice::query()
            ->withoutGlobalScope('tenant')
            ->with(['customer', 'salesRep'])
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $invoiceIds)
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->orderBy('number')
            ->orderBy('id')
            ->get();

        if ($invoices->count() !== count($invoiceIds)) {
            throw ValidationException::withMessages([
                'invoices' => 'Una o más facturas seleccionadas no existen en tu empresa.',
            ]);
        }

        foreach ($invoices as $invoice) {
            Gate::forUser($seller)->authorize('create', [CollectionEvent::class, $invoice]);
        }

        return $invoices;
    }

    /**
     * @param  array<string, array{payment_method?: mixed, voucher_code?: mixed, local_amount?: mixed, proof?: mixed, amount?: mixed, expected_total?: mixed}>  $paymentsByCustomer
     * @param  list<string>  $customerIds
     */
    private function assertPaymentsCoverGroups(array $paymentsByCustomer, array $customerIds): void
    {
        $paymentCustomerIds = array_map('strval', array_keys($paymentsByCustomer));

        foreach ($customerIds as $customerId) {
            if (! in_array($customerId, $paymentCustomerIds, true)) {
                throw ValidationException::withMessages([
                    'invoices' => 'Falta el pago de uno de los clientes seleccionados.',
                ]);
            }
        }

        if (array_diff($paymentCustomerIds, $customerIds) !== []) {
            throw ValidationException::withMessages([
                'invoices' => 'Hay pagos para clientes que no están en la selección.',
            ]);
        }
    }

    /**
     * Un comprobante físico puede cubrir a varios clientes: dentro del mismo
     * lote el código se comparte y cada cobro recibe un ítem distinto. Entre
     * operaciones distintas el código sigue siendo único por empresa.
     * Los cobros en estado 'cancelled' o 'rejected' no bloquean el voucher.
     *
     * @param  array<string, array{payment_method?: mixed, voucher_code?: mixed, local_amount?: mixed, proof?: mixed, amount?: mixed, expected_total?: mixed}>  $paymentsByCustomer
     */
    private function assertVouchersAreAvailable(string $tenantId, array $paymentsByCustomer): void
    {
        $checked = [];

        foreach ($paymentsByCustomer as $customerId => $payment) {
            $voucherCode = trim((string) ($payment['voucher_code'] ?? ''));

            if ($voucherCode === '' || isset($checked[$voucherCode])) {
                continue;
            }

            $checked[$voucherCode] = true;

            $exists = CollectionEvent::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('voucher_code', $voucherCode)
                ->whereNotIn('status', CollectionStatus::nonVoucherBlocking())
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'payments.'.(string) $customerId.'.voucher_code' => 'El código de voucher ya fue registrado en esta empresa.',
                ]);
            }
        }
    }

    /**
     * @param  array{payment_method?: mixed, voucher_code?: mixed, local_amount?: mixed, proof?: mixed, amount?: mixed, expected_total?: mixed}  $payment
     */
    private function expectedTotal(array $payment): ?string
    {
        foreach (['expected_total', 'amount'] as $key) {
            $value = $payment[$key] ?? null;

            if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value) && trim($value) !== '')) {
                return $this->moneyString($value);
            }
        }

        return null;
    }

    /**
     * @return numeric-string
     */
    private function moneyString(mixed $value): string
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return bcadd(number_format((float) $value, 6, '.', ''), '0', 6);
        }

        return '0.000000';
    }

    private function deleteStoredProof(CollectionEvent $event): void
    {
        if ($event->proof_path === null) {
            return;
        }

        Storage::disk($event->proof_disk ?? CollectionProofStorage::DISK)->delete($event->proof_path);
    }
}
