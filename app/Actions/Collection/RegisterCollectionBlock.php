<?php

namespace App\Actions\Collection;

use App\Enums\CollectionKind;
use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\Invoice;
use App\Models\InvoiceDeliveryNote;
use App\Models\Tenant;
use App\Models\User;
use App\Queries\PendingCollectionQuery;
use App\Support\Audit\AuditLogger;
use App\Support\Collection\CollectionNumberAllocator;
use App\Support\Collection\CollectionProofStorage;
use App\Support\Collection\DeliveredBy;
use App\Support\Collection\DeliveryNote;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class RegisterCollectionBlock
{
    /**
     * Registra un cobro regular que puede cubrir una o varias facturas.
     *
     * Con una sola factura se respeta el monto y el tipo indicados. Con dos o
     * más facturas, si no se indica «amount» el bloque cobra el saldo completo
     * de cada factura; si se indica, cobra ese monto repartido FIFO (orden
     * canónico: vencimiento, número, id) sobre el disponible de cada factura
     * (saldo menos cobros sin conciliar). Todas pertenecen al mismo cliente y
     * a la misma moneda, y «expected_total» debe coincidir con la suma de
     * saldos del bloque. El tipo (total/parcial) se calcula: es total solo
     * cuando el monto aplicado iguala la suma de saldos.
     *
     * @param  list<string>  $invoiceIds
     * @param  array<string, mixed>  $data
     */
    public function handle(User $seller, array $invoiceIds, array $data, string $idempotencyKey = ''): CollectionEvent
    {
        $tenantId = $seller->currentTenantId();

        abort_if($tenantId === null, 403);

        // Generar clave de idempotencia si no viene (solo en formularios web)
        // Recuperar la clave de idempotencia enviada por el formulario.
        if ($idempotencyKey === '') {
            $idempotencyKey = (string) ($data['idempotency_key'] ?? '');
        }

        // Generar una clave cuando el formulario no proporciona una.
        if ($idempotencyKey === '') {
            $idempotencyKey = bin2hex(random_bytes(32));
        }

        // Convertir la clave a UUID v5 cuando no sea un UUID válido.
        if (!\Ramsey\Uuid\Uuid::isValid($idempotencyKey)) {
            $idempotencyKey = \Ramsey\Uuid\Uuid::uuid5(
                \Ramsey\Uuid\Uuid::NAMESPACE_OID,
                'dhermes:collection:'.$idempotencyKey
            )->toString();
        }

        // Normalizar importes a 2 decimales ANTES de validación (evita que valores
        // de 6 decimales del cast BD desencadenen validation.decimal). Decisión
        // explícita del usuario: valores con 3+ decimales se redondean, no se rechazan.
        if (isset($data['amount']) && is_numeric($data['amount'])) {
            $data['amount'] = bcadd(number_format((float) $data['amount'], 2, '.', ''), '0', 2);
        }
        if (isset($data['local_amount']) && is_numeric($data['local_amount'])) {
            $data['local_amount'] = bcadd(number_format((float) $data['local_amount'], 2, '.', ''), '0', 2);
        }
        if (isset($data['expected_total']) && is_numeric($data['expected_total'])) {
            $data['expected_total'] = bcadd(number_format((float) $data['expected_total'], 2, '.', ''), '0', 2);
        }

        $normalizedIds = $this->normalizeInvoiceIds($invoiceIds);
        $isBlock = count($normalizedIds) > 1;

        $proof = $data['proof'] ?? null;

        // Validación de notas de remisión (array opcional, clave = invoice_id)
        $deliveryNotesRaw = $data['delivery_notes'] ?? [];

        $validated = Validator::make($data, [
            'amount' => ['nullable', 'numeric', 'gt:0'],
            'expected_total' => ['nullable', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'local_amount' => ['nullable', 'numeric'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'delivered_by_user_id' => ['nullable', 'uuid'],
            'collected_on' => ['required', 'date'],
            'kind' => ['nullable', Rule::enum(CollectionKind::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'voucher_item' => ['nullable', 'integer', 'min:0'],
            'voucher_code' => [
                'nullable',
                'string',
                'max:64',
                Rule::unique('collection_events', 'voucher_code')
                    ->where(fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->where('voucher_item', (int) ($data['voucher_item'] ?? 0))
                        ->whereNotIn('status', CollectionStatus::nonVoucherBlocking())),
            ],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'mixed_group_id' => ['nullable', 'uuid'],
            'delivery_notes' => ['nullable', 'array'],
            'delivery_notes.*' => DeliveryNote::rule(),
        ])->validate();

        $deliveryNotes = array_map(fn ($v) => DeliveryNote::normalize($v), $deliveryNotesRaw);

        $paymentMethod = $validated['payment_method'] instanceof PaymentMethod
            ? $validated['payment_method']
            : PaymentMethod::from((string) $validated['payment_method']);

        $kindValue = $validated['kind'] ?? CollectionKind::Full->value;
        $kind = $kindValue instanceof CollectionKind
            ? $kindValue
            : CollectionKind::from((string) $kindValue);

        $mixedGroupId = isset($validated['mixed_group_id']) && is_string($validated['mixed_group_id']) && $validated['mixed_group_id'] !== ''
            ? $validated['mixed_group_id']
            : null;

        if ($isBlock) {
            if (! isset($validated['expected_total']) || $validated['expected_total'] === '') {
                throw ValidationException::withMessages([
                    'expected_total' => 'Confirma el total del bloque antes de registrar el cobro.',
                ]);
            }
        } elseif (! isset($validated['amount']) || $validated['amount'] === '') {
            throw ValidationException::withMessages([
                'amount' => 'El monto es obligatorio.',
            ]);
        }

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
        $voucherItem = (int) ($validated['voucher_item'] ?? 0);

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

        if (Carbon::parse((string) $validated['collected_on'])->startOfDay()->isAfter(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'collected_on' => 'La fecha de cobro no puede ser posterior a hoy.',
            ]);
        }

        $invoices = $this->resolveInvoices($seller, $tenantId, $normalizedIds);

        $customerIds = $invoices->pluck('customer_id')->unique()->values();
        $currencies = $invoices->pluck('currency')->unique()->values();

        if ($customerIds->count() > 1) {
            throw ValidationException::withMessages([
                'invoices' => 'Todas las facturas del bloque deben pertenecer al mismo cliente.',
            ]);
        }

        if ($currencies->count() > 1) {
            throw ValidationException::withMessages([
                'invoices' => 'Todas las facturas del bloque deben estar en la misma moneda.',
            ]);
        }

        $currency = (string) $validated['currency'];

        if ($currencies->first() !== $currency) {
            throw ValidationException::withMessages([
                'currency' => 'La moneda del cobro debe coincidir con la moneda de las facturas.',
            ]);
        }

        foreach ($invoices as $invoice) {
            if (! $invoice->isOpen()) {
                throw ValidationException::withMessages([
                    'invoices' => 'Una o más facturas seleccionadas ya no están abiertas.',
                ]);
            }
        }

        $tenant = Tenant::query()->whereKey($tenantId)->firstOrFail();
        $autoAccept = (bool) $tenant->auto_accept_collections;

        // Validar obligatoriedad de notas de remisión
        if (DeliveryNote::requires($tenant)) {
            foreach ($normalizedIds as $invoiceId) {
                $note = $deliveryNotes[$invoiceId] ?? null;
                if ($note === null || $note === '') {
                    throw ValidationException::withMessages([
                        "delivery_notes.{$invoiceId}" => DeliveryNote::errorForRequirement(),
                    ]);
                }
            }
        }

        // Validar que no se repita el mismo número en el mismo cobro
        $notesInThisBlock = array_filter($deliveryNotes, fn ($v) => $v !== null && $v !== '');
        if (count($notesInThisBlock) !== count(array_unique($notesInThisBlock))) {
            throw ValidationException::withMessages([
                'delivery_notes' => 'No repitas la misma nota de remisión en varias facturas del mismo cobro.',
            ]);
        }

        $singleAmount = isset($validated['amount']) && $validated['amount'] !== ''
            ? $this->moneyString($validated['amount'])
            : null;

        if (! $isBlock && $singleAmount !== null) {
            $this->assertSingleAmount($invoices->firstOrFail(), $singleAmount, $kind, $tenantId);
        }

        $storage = app(CollectionProofStorage::class);
        $storedPath = null;

        try {
            return DB::transaction(function () use ($seller, $tenant, $tenantId, $invoices, $normalizedIds, $isBlock, $singleAmount, $kind, $paymentMethod, $currency, $deliveredById, $voucherCode, $voucherItem, $validated, $autoAccept, $proof, $storage, $deliveryNotes, $mixedGroupId, $idempotencyKey, &$storedPath): CollectionEvent {
                // Idempotencia: si ya existe un evento con esta clave, lanzar excepción para que el caller muestre mensaje
                $existing = CollectionEvent::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    // Ya fue registrado: lanzar excepción para que el caller muestre mensaje y redirija
                    throw ValidationException::withMessages([
                        'idempotency_duplicate' => 'Este cobro ya había sido registrado. Por favor, vuelve a la lista de cobranzas.',
                    ]);
                }

                $lockedById = Invoice::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $normalizedIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $lineAmounts = [];
                $total = '0.000000';
                $balancesTotal = '0.000000';

                foreach ($invoices as $invoice) {
                    $locked = $lockedById->get($invoice->id);

                    if (! $locked instanceof Invoice || ! $locked->isOpen()) {
                        throw ValidationException::withMessages([
                            'invoices' => 'Una o más facturas seleccionadas ya no están abiertas.',
                        ]);
                    }

                    $balancesTotal = bcadd($balancesTotal, $this->moneyString($locked->balance), 6);
                }

                if ($isBlock) {
                    $expectedTotal = $this->moneyString($validated['expected_total']);

                    if ($this->moneyDiffers($expectedTotal, $balancesTotal)) {
                        throw ValidationException::withMessages([
                            'invoices' => 'El total del bloque cambió porque una factura modificó su saldo. Revisa las facturas seleccionadas.',
                        ]);
                    }

                    $target = $singleAmount ?? $balancesTotal;

                    $pendingByInvoice = app(PendingCollectionQuery::class)->amountsByInvoice($normalizedIds, $tenantId);

                    $availableByInvoice = [];
                    $availableTotal = '0.000000';
                    $hasPending = false;

                    foreach ($invoices as $invoice) {
                        $locked = $lockedById->get($invoice->id);
                        $pending = $this->moneyString($pendingByInvoice[$invoice->id] ?? 0.0);

                        if (bccomp($pending, '0.000001', 6) > 0) {
                            $hasPending = true;
                        }

                        $available = bcsub($this->moneyString($locked->balance), $pending, 6);

                        if (bccomp($available, '0.000000', 6) < 0) {
                            $available = '0.000000';
                        }

                        $availableByInvoice[$invoice->id] = $available;
                        $availableTotal = bcadd($availableTotal, $available, 6);
                    }

                    if (bccomp($target, $availableTotal, 6) > 0) {
                        if ($hasPending && $this->moneyDiffers($target, $availableTotal) && bccomp($target, $balancesTotal, 6) === 0) {
                            throw ValidationException::withMessages([
                                'invoices' => 'Una de las facturas ya tiene un cobro pendiente de conciliación.',
                            ]);
                        }

                        throw ValidationException::withMessages([
                            'amount' => 'El monto supera el saldo disponible tras los cobros pendientes de estas facturas.',
                        ]);
                    }

                    // Reparto FIFO sobre el disponible, en el orden canónico
                    // ya resuelto por resolveInvoices().
                    $remaining = $target;

                    foreach ($invoices as $invoice) {
                        if (bccomp($remaining, '0.000000', 6) <= 0) {
                            break;
                        }

                        $available = $availableByInvoice[$invoice->id] ?? '0.000000';
                        $lineAmount = bccomp($available, $remaining, 6) >= 0 ? $remaining : $available;

                        if (bccomp($lineAmount, '0.000000', 6) > 0) {
                            $lineAmounts[$invoice->id] = $lineAmount;
                            $total = bcadd($total, $lineAmount, 6);
                            $remaining = bcsub($remaining, $lineAmount, 6);
                        }
                    }

                    $kind = $this->moneyDiffers($total, $balancesTotal)
                        ? CollectionKind::Partial
                        : CollectionKind::Full;
                } else {
                    if ($singleAmount === null) {
                        throw ValidationException::withMessages([
                            'amount' => 'El monto es obligatorio.',
                        ]);
                    }

                    $this->assertSingleAmount(
                        $lockedById->get($invoices->first()->id) ?? $invoices->first(),
                        $this->moneyString($singleAmount),
                        $kind,
                        $tenantId,
                    );

                    $lineAmounts[$invoices->first()->id] = $singleAmount;
                    $total = $singleAmount;
                }

                $localAmount = $validated['local_amount'] ?? null;

                if ($isBlock && $currency === (string) $tenant->local_currency) {
                    $localAmount = $total;
                }

                $principal = $invoices->first(fn (Invoice $invoice): bool => isset($lineAmounts[$invoice->id])) ?? $invoices->firstOrFail();

                $collectionEvent = CollectionEvent::create([
                    ...app(CollectionNumberAllocator::class)->next($tenantId),
                    'tenant_id' => $tenantId,
                    'idempotency_key' => $idempotencyKey,
                    'invoice_id' => $principal->id,
                    'seller_user_id' => $seller->id,
                    'delivered_by_user_id' => $deliveredById,
                    'amount' => $total,
                    'currency' => $currency,
                    'local_amount' => $localAmount !== null && $localAmount !== '' ? (string) $localAmount : null,
                    'payment_method' => $paymentMethod,
                    'collected_on' => $validated['collected_on'],
                    'kind' => $kind,
                    'verification_version' => 2,
                    'status' => $autoAccept ? CollectionStatus::Accepted : CollectionStatus::Pending,
                    'reviewed_at' => $autoAccept ? now() : null,
                    'notes' => isset($validated['notes']) && is_string($validated['notes']) && $validated['notes'] !== ''
                        ? $validated['notes']
                        : null,
                    'voucher_code' => $voucherCode,
                    'voucher_item' => $voucherItem,
                    'mixed_group_id' => $mixedGroupId,
                ]);

                // Procesar notas de remisión: crear/actualizar invoice_delivery_notes y obtener IDs
                $deliveryNoteData = []; // invoice_id => [id, number]
                $auditDeliveryNotes = [];

                foreach ($normalizedIds as $invoiceId) {
                    $note = $deliveryNotes[$invoiceId] ?? null;
                    $auditDeliveryNotes[$invoiceId] = $note;

                    if ($note !== null && $note !== '') {
                        // Validar unicidad global (excepto facturas de este cobro)
                        DeliveryNote::assertUniqueNumber($tenantId, $note, $invoiceId);

                        $existing = InvoiceDeliveryNote::query()
                            ->where('tenant_id', $tenantId)
                            ->where('invoice_id', $invoiceId)
                            ->first();

                        if ($existing) {
                            // Sin cambio (p. ej. el segundo evento de un cobro
                            // alterno): no se actualiza ni se audita de nuevo.
                            if ((string) $existing->number !== $note) {
                                $oldNumber = (string) $existing->number;
                                $existing->update([
                                    'number' => $note,
                                    'created_by_user_id' => $seller->id,
                                ]);

                                app(AuditLogger::class)->record(
                                    $tenantId,
                                    'invoice_delivery_note.updated',
                                    InvoiceDeliveryNote::class,
                                    $existing->id,
                                    ['old_number' => $oldNumber, 'new_number' => $note, 'invoice_id' => $invoiceId],
                                    $seller,
                                );
                            }

                            $deliveryNoteData[$invoiceId] = ['id' => $existing->id, 'number' => $note];
                        } else {
                            // Nueva nota
                            $created = InvoiceDeliveryNote::create([
                                'tenant_id' => $tenantId,
                                'invoice_id' => $invoiceId,
                                'number' => $note,
                                'created_by_user_id' => $seller->id,
                            ]);

                            app(AuditLogger::class)->record(
                                $tenantId,
                                'invoice_delivery_note.created',
                                InvoiceDeliveryNote::class,
                                $created->id,
                                ['invoice_id' => $invoiceId, 'number' => $note],
                                $seller,
                            );

                            $deliveryNoteData[$invoiceId] = ['id' => $created->id, 'number' => $note];
                        }
                    }
                }

                $lineRows = [];
                $position = 1;

                foreach ($invoices as $invoice) {
                    if (! isset($lineAmounts[$invoice->id])) {
                        continue;
                    }

                    $dnote = $deliveryNoteData[$invoice->id] ?? null;
                    $lineRows[] = [
                        'tenant_id' => $tenantId,
                        'invoice_id' => $invoice->id,
                        'delivery_note_id' => $dnote['id'] ?? null,
                        'delivery_note_number' => $dnote['number'] ?? null,
                        'amount' => $lineAmounts[$invoice->id],
                        'position' => $position++,
                    ];
                }

                $lines = $collectionEvent->invoiceLines()->createMany($lineRows);
                $collectionEvent->setRelation('invoiceLines', $lines);

                if ($proof instanceof UploadedFile) {
                    $storedPath = $storage->store($collectionEvent, $proof);
                }

                app(AuditLogger::class)->record(
                    $tenantId,
                    'collection.created',
                    CollectionEvent::class,
                    $collectionEvent->id,
                    [
                        'number_code' => $collectionEvent->number_code,
                        'invoice_id' => $collectionEvent->invoice_id,
                        'invoice_ids' => $normalizedIds,
                        'invoice_count' => count($normalizedIds),
                        'invoice_amounts' => $lineRows,
                        'amount' => $collectionEvent->amount,
                        'currency' => $collectionEvent->currency,
                        'payment_method' => $collectionEvent->payment_method->value,
                        'delivered_by_user_id' => $collectionEvent->delivered_by_user_id,
                        'voucher_code' => $collectionEvent->voucher_code,
                        'mixed_group_id' => $collectionEvent->mixed_group_id,
                        'has_proof' => $collectionEvent->proof_path !== null,
                        'auto_accepted' => $autoAccept,
                        'delivery_notes' => $auditDeliveryNotes,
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
                'invoices' => 'No repitas una misma factura en el bloque.',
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
     * @param  numeric-string  $amount
     */
    private function assertSingleAmount(Invoice $invoice, string $amount, CollectionKind $kind, string $tenantId): void
    {
        $balance = $this->moneyString($invoice->balance);

        if (bccomp($amount, $balance, 6) > 0) {
            throw ValidationException::withMessages([
                'amount' => 'El monto no puede superar el saldo pendiente de la factura.',
            ]);
        }

        if ($kind === CollectionKind::Full && $this->moneyDiffers($amount, $balance)) {
            throw ValidationException::withMessages([
                'amount' => 'El monto debe ser igual al saldo pendiente para un cobro total.',
            ]);
        }

        if ($kind === CollectionKind::Partial && bccomp($amount, $balance, 6) >= 0) {
            throw ValidationException::withMessages([
                'amount' => 'El monto debe ser menor al saldo pendiente para un cobro parcial.',
            ]);
        }

        $pendingAmount = app(PendingCollectionQuery::class)->amountsByInvoice([$invoice->id], $tenantId)[$invoice->id] ?? 0.0;
        $available = bcsub($balance, $this->moneyString($pendingAmount), 6);

        if (bccomp($amount, $available, 6) > 0) {
            throw ValidationException::withMessages([
                'amount' => 'El monto supera el saldo disponible tras los cobros pendientes de esta factura.',
            ]);
        }
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     */
    private function moneyDiffers(string $left, string $right): bool
    {
        $difference = bcsub($left, $right, 2);

        return bccomp($difference, '0.01', 2) > 0
            || bccomp($difference, '-0.01', 2) < 0;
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
