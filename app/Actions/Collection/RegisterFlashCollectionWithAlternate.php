<?php

namespace App\Actions\Collection;

use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\User;
use App\Support\Collection\CollectionProofStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RegisterFlashCollectionWithAlternate
{
    /**
     * Registra un cobro flash partido en dos eventos independientes: el
     * principal y el alterno, cada uno con su método de pago, voucher y
     * comprobante. Ambos comparten factura(s), cliente, fecha, cobrado por y
     * nota de remisión, y quedan vinculados por mixed_group_id.
     *
     * Máximo dos eventos por operación.
     *
     * @param  array{flash_invoice_number?: mixed, flash_cardcode?: mixed, flash_customer_name?: mixed, collected_on?: mixed, delivered_by_user_id?: mixed, notes?: mixed, delivery_note_number?: mixed}  $data
     * @param  array{amount?: mixed, payment_method?: mixed, voucher_code?: mixed, proof?: mixed}  $principal
     * @param  array{amount?: mixed, payment_method?: mixed, voucher_code?: mixed, proof?: mixed}  $alternate
     * @return list<CollectionEvent>
     */
    public function handle(User $seller, array $data, array $principal, array $alternate): array
    {
        $principalAmount = $this->requiredAmount($principal['amount'] ?? null, 'amount');
        $alternateAmount = $this->requiredAmount($alternate['amount'] ?? null, 'alternate_amount');

        $principalMethod = $this->requiredMethod($principal['payment_method'] ?? null, 'payment_method');
        $alternateMethod = $this->requiredMethod($alternate['payment_method'] ?? null, 'alternate_payment_method');

        if ($principalMethod === $alternateMethod) {
            throw ValidationException::withMessages([
                'alternate_payment_method' => 'El método de pago alterno debe ser distinto al método principal.',
            ]);
        }

        $principalVoucher = $this->voucherCode($principal, $principalMethod, 'voucher_code');
        $alternateVoucher = $this->voucherCode($alternate, $alternateMethod, 'alternate_voucher_code');

        if ($principalVoucher !== null && $alternateVoucher !== null && $principalVoucher === $alternateVoucher) {
            throw ValidationException::withMessages([
                'alternate_voucher_code' => 'El voucher alterno no puede repetirse respecto al voucher principal.',
            ]);
        }

        $shared = [
            'flash_invoice_number' => $data['flash_invoice_number'] ?? null,
            'flash_cardcode' => $data['flash_cardcode'] ?? null,
            'flash_customer_name' => $data['flash_customer_name'] ?? null,
            'collected_on' => $data['collected_on'] ?? null,
            'delivered_by_user_id' => $data['delivered_by_user_id'] ?? null,
            'notes' => $data['notes'] ?? null,
            'delivery_note_number' => $data['delivery_note_number'] ?? null,
            'mixed_group_id' => (string) Str::uuid(),
        ];

        $payloadFor = function (array $payment, string $amount, PaymentMethod $method, ?string $voucher) use ($shared): array {
            return [
                ...$shared,
                'amount' => $amount,
                'payment_method' => $method->value,
                'voucher_code' => $voucher,
                'proof' => $payment['proof'] ?? null,
            ];
        };

        /** @var list<CollectionEvent> $created */
        $created = [];

        try {
            return DB::transaction(function () use ($seller, $payloadFor, $principal, $alternate, $principalAmount, $alternateAmount, $principalMethod, $alternateMethod, $principalVoucher, $alternateVoucher, &$created): array {
                $events = [];

                $events[] = app(RegisterFlashCollection::class)->handle(
                    $seller,
                    $payloadFor($principal, $principalAmount, $principalMethod, $principalVoucher),
                );
                $created = $events;

                $events[] = app(RegisterFlashCollection::class)->handle(
                    $seller,
                    $payloadFor($alternate, $alternateAmount, $alternateMethod, $alternateVoucher),
                );
                $created = $events;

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
     * @return numeric-string
     */
    private function requiredAmount(mixed $value, string $key): string
    {
        if (! is_numeric($value) || bccomp($this->moneyString($value), '0.000000', 6) <= 0) {
            throw ValidationException::withMessages([
                $key => 'El monto debe ser mayor a cero.',
            ]);
        }

        return $this->moneyString($value);
    }

    private function requiredMethod(mixed $value, string $key): PaymentMethod
    {
        $method = $value instanceof PaymentMethod ? $value : PaymentMethod::tryFrom((string) ($value ?? ''));

        if ($method === null) {
            throw ValidationException::withMessages([
                $key => 'Selecciona un método de pago válido.',
            ]);
        }

        return $method;
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function voucherCode(array $payment, PaymentMethod $method, string $key): ?string
    {
        $code = trim((string) ($payment['voucher_code'] ?? ''));

        if ($method !== PaymentMethod::Cash && $method !== PaymentMethod::Qr && $code === '') {
            throw ValidationException::withMessages([
                $key => 'El código de voucher es obligatorio para este método de pago.',
            ]);
        }

        return $code === '' ? null : $code;
    }

    private function deleteStoredProof(CollectionEvent $event): void
    {
        if ($event->proof_path === null) {
            return;
        }

        Storage::disk($event->proof_disk ?? CollectionProofStorage::DISK)->delete($event->proof_path);
    }

    /**
     * @return numeric-string
     */
    private function moneyString(mixed $value): string
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return bcadd(number_format((float) $value, 2, '.', ''), '0', 2);
        }

        return '0.00';
    }
}
