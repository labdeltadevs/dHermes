<?php

namespace App\Actions\Collection;

use App\Enums\CollectionKind;
use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Collection\CardcodeNormalizer;
use App\Support\Collection\CollectionNumberAllocator;
use App\Support\Collection\CollectionProofStorage;
use App\Support\Collection\DeliveredBy;
use App\Support\Collection\DeliveryNote;
use App\Support\Collection\InvoiceNumberList;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Registra un cobro "flash": un pago que se informa en el momento y cuya
 * factura todavía no existe en la cartera sincronizada desde SAP. El evento
 * queda flotante (sin invoice_id) hasta que un aprobador lo revise.
 */
final class RegisterFlashCollection
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $seller, array $data): CollectionEvent
    {
        $tenantId = $seller->currentTenantId();

        abort_if($tenantId === null, 403);

        Gate::authorize('createFlash', CollectionEvent::class);

        $tenant = Tenant::query()->whereKey($tenantId)->firstOrFail();
        $autoAccept = (bool) $tenant->auto_accept_collections;

        $proof = $data['proof'] ?? null;

        $validated = Validator::make($data, [
            'amount' => ['required', 'numeric', 'gt:0'],
            'flash_invoice_number' => ['required', 'string', 'max:1000'],
            'flash_cardcode' => ['required', 'string', 'max:1000'],
            'flash_customer_name' => ['required', 'string', 'max:1000'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'delivered_by_user_id' => ['nullable', 'uuid'],
            'collected_on' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'voucher_code' => [
                'nullable',
                'string',
                'max:64',
                Rule::unique('collection_events', 'voucher_code')
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId)
                        ->whereNotIn('status', CollectionStatus::nonVoucherBlocking())),
            ],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'mixed_group_id' => ['nullable', 'uuid'],
            'delivery_note_number' => DeliveryNote::rule(),
        ])->validate();

        $deliveryNoteNumber = DeliveryNote::normalize($validated['delivery_note_number'] ?? null);

        if (DeliveryNote::requires($tenant) && $deliveryNoteNumber === null) {
            throw ValidationException::withMessages([
                'delivery_note_number' => DeliveryNote::errorForRequirement(),
            ]);
        }

        $paymentMethod = $validated['payment_method'] instanceof PaymentMethod
            ? $validated['payment_method']
            : PaymentMethod::from((string) $validated['payment_method']);

        $deliveredById = isset($validated['delivered_by_user_id'])
            ? trim((string) $validated['delivered_by_user_id'])
            : '';

        $deliveredById = $deliveredById === '' ? null : $deliveredById;

        $deliveredByError = DeliveredBy::errorFor($seller, $tenantId, $deliveredById);

        if ($deliveredByError !== null) {
            throw ValidationException::withMessages([
                'delivered_by_user_id' => $deliveredByError,
            ]);
        }

        $voucherCode = trim((string) ($validated['voucher_code'] ?? ''));

        $cardcodes = CardcodeNormalizer::normalizeList((string) $validated['flash_cardcode']);

        if ($cardcodes === []) {
            throw ValidationException::withMessages([
                'flash_cardcode' => 'El código del cliente no contiene caracteres válidos.',
            ]);
        }

        $cardcode = CardcodeNormalizer::join($cardcodes);

        // Normalizar y validar números de factura del flash (solo dígitos)
        $flashInvoiceNumbers = InvoiceNumberList::normalize((string) $validated['flash_invoice_number']);
        $flashInvoiceNumberNormalized = InvoiceNumberList::join($flashInvoiceNumbers);

        if ($paymentMethod !== PaymentMethod::Cash
            && $paymentMethod !== PaymentMethod::Qr
            && $voucherCode === '') {
            throw ValidationException::withMessages([
                'voucher_code' => 'El código de voucher es obligatorio para este método de pago.',
            ]);
        }

        if ($voucherCode === '') {
            $voucherCode = null;
        }

        $mixedGroupId = isset($validated['mixed_group_id']) && is_string($validated['mixed_group_id']) && $validated['mixed_group_id'] !== ''
            ? $validated['mixed_group_id']
            : null;

        if (Carbon::parse($validated['collected_on'])->startOfDay()->isAfter(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'collected_on' => 'La fecha de cobro no puede ser posterior a hoy.',
            ]);
        }

        $storage = app(CollectionProofStorage::class);
        $storedPath = null;

        try {
            return DB::transaction(function () use ($seller, $tenant, $tenantId, $validated, $paymentMethod, $voucherCode, $deliveredById, $cardcode, $flashInvoiceNumberNormalized, $deliveryNoteNumber, $proof, $storage, $autoAccept, $mixedGroupId, &$storedPath): CollectionEvent {
                $collectionEvent = CollectionEvent::create([
                    ...app(CollectionNumberAllocator::class)->next($tenantId),
                    'tenant_id' => $tenantId,
                    'invoice_id' => null,
                    'flash_invoice_number' => $flashInvoiceNumberNormalized,
                    'flash_cardcode' => $cardcode,
                    'flash_customer_name' => trim((string) $validated['flash_customer_name']),
                    'seller_user_id' => $seller->id,
                    'amount' => $validated['amount'],
                    'currency' => $tenant->local_currency,
                    'local_amount' => null,
                    'payment_method' => $paymentMethod,
                    'delivered_by_user_id' => $deliveredById,
                    'collected_on' => $validated['collected_on'],
                    'kind' => CollectionKind::Partial,
                    'status' => $autoAccept ? CollectionStatus::Accepted : CollectionStatus::Pending,
                    'reviewed_at' => $autoAccept ? now() : null,
                    'notes' => $validated['notes'] ?? null,
                    'voucher_code' => $voucherCode,
                    'mixed_group_id' => $mixedGroupId,
                    'delivery_note_number' => $deliveryNoteNumber,
                ]);

                if ($proof instanceof UploadedFile) {
                    $storedPath = $storage->store($collectionEvent, $proof);
                }

                app(AuditLogger::class)->record(
                    $tenantId,
                    'collection.created',
                    CollectionEvent::class,
                    $collectionEvent->id,
                    [
                        'flash' => true,
                        'number_code' => $collectionEvent->number_code,
                        'invoice_id' => null,
                        'flash_invoice_number' => $collectionEvent->flash_invoice_number,
                        'flash_cardcode' => $collectionEvent->flash_cardcode,
                        'flash_customer_name' => $collectionEvent->flash_customer_name,
                        'amount' => $collectionEvent->amount,
                        'currency' => $collectionEvent->currency,
                        'payment_method' => $collectionEvent->payment_method->value,
                        'delivered_by_user_id' => $collectionEvent->delivered_by_user_id,
                        'voucher_code' => $collectionEvent->voucher_code,
                        'mixed_group_id' => $collectionEvent->mixed_group_id,
                        'delivery_note_number' => $collectionEvent->delivery_note_number,
                        'has_proof' => $collectionEvent->proof_path !== null,
                        'auto_accepted' => $autoAccept,
                    ],
                    $seller,
                );

                return $collectionEvent;
            });
        } catch (\Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk(CollectionProofStorage::DISK)->delete($storedPath);
            }

            throw $exception;
        }
    }
}
