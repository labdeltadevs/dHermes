<?php

use App\Actions\Collection\RegisterCollection;
use App\Actions\Collection\RegisterCollectionBatch;
use App\Actions\Collection\RegisterCollectionBlock;
use App\Enums\CollectionKind;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\CollectionEventInvoice;
use App\Models\ErpDeliveryNote;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Queries\DeliveryNoteCatalogQuery;
use App\Queries\PendingCollectionQuery;
use App\Queries\SellerPortfolioQuery;
use App\Support\Collection\DeliveredBy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] #[Title('Registrar cobro')] class extends Component {
    use WithFileUploads;

    public string $invoiceSearch = '';

    public int $invoiceLimit = 20;

    public string $invoiceId = '';

    /** @var list<string> */
    public array $selectedInvoiceIds = [];

    public string $selectedTotal = '';

    public string $amount = '';

    public string $currency = '';

    public string $paymentMethod = PaymentMethod::Cash->value;

    public ?string $deliveredById = null;

    public string $collectedOn = '';

    public string $kind = CollectionKind::Full->value;

    public string $localAmount = '';

    public string $notes = '';

    /**
     * Notas de remisión por factura (clave = invoice_id).
     *
     * @var array<string, string>
     */
    public array $deliveryNotes = [];

    /**
     * Sugerencias del catálogo ERP por factura (clave = invoice_id).
     *
     * @var array<string, list<array{number: string, customer_name: string, cardcode: string, doc_date: string|null, linked: bool}>>
     */
    public array $deliveryNoteSuggestions = [];

    /**
     * Origen visual de la nota por factura: 'catalog' o 'manual'.
     *
     * @var array<string, string>
     */
    public array $deliveryNoteSources = [];

    public string $voucherCode = '';

    /**
     * Método de pago compartido del lote: se copia en cada cliente.
     */
    public string $sharedPaymentMethod = '';

    /**
     * Voucher compartido del lote: se copia en el pago de cada cliente.
     */
    public string $sharedVoucherCode = '';

    public ?TemporaryUploadedFile $proof = null;

    /**
     * Datos de pago por cliente cuando la selección abarca varios clientes.
     *
     * @var array<string, array{payment_method: string, voucher_code: string, local_amount: string, proof: TemporaryUploadedFile|null}>
     */
    public array $payments = [];

    /** @var array<string, string> */
    public array $expectedTotals = [];

    public bool $confirmed = false;

    public bool $duplicateConfirmed = false;

    public bool $embedded = false;

    public bool $showConfirmation = false;

    public function mount(?string $invoice = null, bool $embedded = false): void
    {
        $this->embedded = $embedded;

        $invoiceId = $invoice ?? request()->query('invoice');

        if (is_string($invoiceId) && $invoiceId !== '') {
            $this->selectInvoice($invoiceId);
            $this->showConfirmation = true;

            return;
        }

        Gate::authorize('viewAny', Invoice::class);
    }

    public function selectInvoice(string $invoiceId): void
    {
        $user = auth()->user();
        $invoice = Invoice::query()
            ->withoutGlobalScope('tenant')
            ->with(['customer', 'salesRep'])
            ->find($invoiceId);

        abort_if($invoice === null, 404);
        abort_unless($invoice->tenant_id === $user->currentTenantId(), 403);

        Gate::authorize('create', [CollectionEvent::class, $invoice]);

        $this->selectedInvoiceIds = [$invoice->id];
        $this->invoiceId = $invoice->id;
        $this->selectedTotal = bcadd((string) $invoice->balance, '0', 6);
        $this->amount = (string) $invoice->balance;
        $this->currency = $invoice->currency;
        $this->paymentMethod = PaymentMethod::Cash->value;
        $this->collectedOn = now()->toDateString();
        $this->kind = CollectionKind::Full->value;
        $this->localAmount = '';
        $this->notes = '';
        $this->voucherCode = '';
        $this->sharedPaymentMethod = '';
        $this->sharedVoucherCode = '';
        $this->invoiceLimit = 20;
        $this->proof = null;
        $this->payments = [];
        $this->expectedTotals = [(string) $invoice->customer_id => $this->selectedTotal];
        $this->confirmed = false;
        $this->duplicateConfirmed = false;
        $this->showConfirmation = false;
        $this->deliveryNoteSuggestions = [];
        $this->deliveryNoteSources = [];
        $this->deliveryNotes = [];

        $existingNote = \App\Models\InvoiceDeliveryNote::query()->where('tenant_id', $user->currentTenantId())->where('invoice_id', $invoice->id)->first();

        if ($existingNote !== null) {
            $this->deliveryNotes[$invoice->id] = $existingNote->number;
            $this->refreshDeliveryNoteLookup($invoice->id, $invoice);
        }

        $this->resetValidation();
    }

    /**
     * Marca o desmarca una factura del bloque, igual en la pantalla completa
     * y en el modal embebido.
     */
    public function toggleInvoiceSelection(string $invoiceId): void
    {
        if (in_array($invoiceId, $this->selectedInvoiceIds, true)) {
            $this->selectedInvoiceIds = array_values(array_filter($this->selectedInvoiceIds, fn(string $selectedId): bool => $selectedId !== $invoiceId));
            $this->syncInvoiceSelection();

            return;
        }

        $user = auth()->user();
        $invoice = Invoice::query()
            ->withoutGlobalScope('tenant')
            ->with(['customer', 'salesRep'])
            ->find($invoiceId);

        abort_if($invoice === null, 404);
        abort_unless($invoice->tenant_id === $user->currentTenantId(), 403);

        Gate::authorize('create', [CollectionEvent::class, $invoice]);

        if ($this->selectedInvoiceIds !== []) {
            $firstSelected = Invoice::query()->withoutGlobalScope('tenant')->find($this->selectedInvoiceIds[0]);

            if ($firstSelected instanceof Invoice && $invoice->currency !== $firstSelected->currency) {
                $this->addError('invoices', 'Solo puedes seleccionar facturas en la misma moneda para un cobro.');

                return;
            }
        }

        $this->selectedInvoiceIds[] = $invoice->id;
        $this->syncInvoiceSelection();
    }

    /**
     * Paso 2: mostrar el resumen y el formulario de cobro. Sin selección no
     * se avanza.
     */
    public function openConfirmation(): void
    {
        if ($this->selectedInvoiceIds === []) {
            $this->addError('invoices', 'Selecciona al menos una factura para continuar.');

            return;
        }

        $this->showConfirmation = true;
    }

    /**
     * Vuelve al paso de selección conservando facturas y datos del formulario.
     */
    public function backToSelection(): void
    {
        $this->showConfirmation = false;
    }

    public function changeInvoice(): void
    {
        $this->reset(['invoiceId', 'selectedInvoiceIds', 'selectedTotal', 'amount', 'currency', 'paymentMethod', 'deliveredById', 'collectedOn', 'kind', 'localAmount', 'notes', 'voucherCode', 'sharedPaymentMethod', 'sharedVoucherCode', 'proof', 'payments', 'expectedTotals', 'confirmed', 'duplicateConfirmed', 'showConfirmation', 'invoiceSearch', 'invoiceLimit', 'deliveryNotes', 'deliveryNoteSuggestions', 'deliveryNoteSources']);
        $this->resetValidation();
        Gate::authorize('viewAny', Invoice::class);
    }

    private function syncInvoiceSelection(): void
    {
        $this->resetValidation('invoices');
        $this->duplicateConfirmed = false;

        if ($this->selectedInvoiceIds === []) {
            $this->reset(['invoiceId', 'selectedTotal', 'amount', 'currency', 'kind', 'localAmount', 'payments', 'expectedTotals', 'sharedPaymentMethod', 'sharedVoucherCode']);
            $this->confirmed = false;
            $this->showConfirmation = false;
            $this->deliveryNotes = [];
            $this->deliveryNoteSuggestions = [];
            $this->deliveryNoteSources = [];

            return;
        }

        $invoices = $this->selectedInvoices();

        if ($invoices->isEmpty()) {
            $this->reset(['invoiceId', 'selectedInvoiceIds', 'selectedTotal', 'amount', 'currency', 'kind', 'localAmount', 'payments', 'expectedTotals', 'sharedPaymentMethod', 'sharedVoucherCode', 'showConfirmation']);
            $this->deliveryNotes = [];
            $this->deliveryNoteSuggestions = [];
            $this->deliveryNoteSources = [];

            return;
        }

        $previousInvoiceId = $this->invoiceId;
        $previousCustomerIds = array_map('strval', array_keys($this->payments));

        $principal = $invoices->first();

        $this->invoiceId = $principal->id;
        $this->currency = $principal->currency;
        $this->selectedTotal = $invoices->reduce(fn(string $carry, Invoice $invoice): string => bcadd($carry, (string) $invoice->balance, 6), '0.000000');

        $defaultPayment = [
            'payment_method' => PaymentMethod::Cash->value,
            'voucher_code' => '',
            'local_amount' => '',
            'proof' => null,
        ];

        /** @var \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, Invoice>> $groups */
        $groups = $invoices->groupBy(fn(Invoice $invoice): string => (string) $invoice->customer_id);

        $expectedTotals = [];
        $payments = [];

        foreach ($groups as $customerId => $group) {
            $customerId = (string) $customerId;

            $expectedTotals[$customerId] = $group->reduce(fn(string $carry, Invoice $invoice): string => bcadd($carry, (string) $invoice->balance, 6), '0.000000');

            $payments[$customerId] = isset($this->payments[$customerId]) ? array_merge($defaultPayment, is_array($this->payments[$customerId]) ? $this->payments[$customerId] : []) : $defaultPayment;
        }

        if ($groups->count() > 1 && count($previousCustomerIds) <= 1) {
            $seedCustomerId = count($previousCustomerIds) === 1 ? $previousCustomerIds[0] : $invoices->firstWhere('id', $previousInvoiceId)?->customer_id;

            $singlePayment = [
                'payment_method' => $this->paymentMethod !== '' ? $this->paymentMethod : PaymentMethod::Cash->value,
                'voucher_code' => $this->voucherCode,
                'local_amount' => $this->localAmount,
                'proof' => $this->proof,
            ];

            $singlePaymentHasData = $singlePayment['payment_method'] !== PaymentMethod::Cash->value || $singlePayment['voucher_code'] !== '' || $singlePayment['local_amount'] !== '' || $singlePayment['proof'] !== null;

            if ($singlePaymentHasData && is_string($seedCustomerId) && isset($payments[$seedCustomerId])) {
                $payments[$seedCustomerId] = $singlePayment;
            }

            $this->sharedPaymentMethod = (string) $singlePayment['payment_method'];
            $this->sharedVoucherCode = (string) $singlePayment['voucher_code'];

            foreach (array_keys($payments) as $paymentCustomerId) {
                $payments[(string) $paymentCustomerId]['payment_method'] = $this->sharedPaymentMethod;

                if ($this->sharedVoucherCode !== '') {
                    $payments[(string) $paymentCustomerId]['voucher_code'] = $this->sharedVoucherCode;
                }
            }
        } elseif ($groups->count() <= 1) {
            $remainingCustomerId = (string) $invoices->first()->customer_id;
            $remainingPayment = $this->payments[$remainingCustomerId] ?? null;

            if (count($previousCustomerIds) > 1 && is_array($remainingPayment)) {
                $this->paymentMethod = (string) ($remainingPayment['payment_method'] ?? PaymentMethod::Cash->value);
                $this->voucherCode = (string) ($remainingPayment['voucher_code'] ?? '');
                $this->localAmount = (string) ($remainingPayment['local_amount'] ?? '');
                $this->proof = ($remainingPayment['proof'] ?? null) instanceof TemporaryUploadedFile ? $remainingPayment['proof'] : null;
            }

            $this->sharedPaymentMethod = '';
            $this->sharedVoucherCode = '';
        }

        $this->payments = $payments;
        $this->expectedTotals = $expectedTotals;

        foreach (array_keys($this->payments) as $paymentCustomerId) {
            $paymentCustomerId = (string) $paymentCustomerId;

            if (in_array($paymentCustomerId, $previousCustomerIds, true)) {
                continue;
            }

            if ($this->sharedPaymentMethod !== '') {
                $this->payments[$paymentCustomerId]['payment_method'] = $this->sharedPaymentMethod;
            }

            if ($this->sharedVoucherCode !== '') {
                $this->payments[$paymentCustomerId]['voucher_code'] = $this->sharedVoucherCode;
            }
        }

        // Pre-poblar notas de remisión desde invoice_delivery_notes (solo claves vacías)
        $existingNotes = \App\Models\InvoiceDeliveryNote::query()
            ->where('tenant_id', auth()->user()->currentTenantId())
            ->whereIn('invoice_id', $this->selectedInvoiceIds)
            ->get()
            ->keyBy('invoice_id');

        $this->deliveryNotes = array_filter($this->deliveryNotes, fn($invoiceId): bool => in_array((string) $invoiceId, $this->selectedInvoiceIds, true), ARRAY_FILTER_USE_KEY);
        $this->deliveryNoteSuggestions = array_filter($this->deliveryNoteSuggestions, fn($invoiceId): bool => in_array((string) $invoiceId, $this->selectedInvoiceIds, true), ARRAY_FILTER_USE_KEY);
        $this->deliveryNoteSources = array_filter($this->deliveryNoteSources, fn($invoiceId): bool => in_array((string) $invoiceId, $this->selectedInvoiceIds, true), ARRAY_FILTER_USE_KEY);

        foreach ($this->selectedInvoiceIds as $invoiceId) {
            if (!isset($this->deliveryNotes[$invoiceId]) || $this->deliveryNotes[$invoiceId] === '') {
                $this->deliveryNotes[$invoiceId] = $existingNotes->get($invoiceId)?->number ?? '';
            }

            if (($this->deliveryNotes[$invoiceId] ?? '') !== '') {
                $this->refreshDeliveryNoteLookup($invoiceId, $invoices->firstWhere('id', $invoiceId));
            }
        }

        if (count($this->selectedInvoiceIds) === 1) {
            $this->amount = (string) $principal->balance;
        } else {
            $this->kind = CollectionKind::Full->value;
            $this->localAmount = '';
        }

        if ($this->collectedOn === '') {
            $this->collectedOn = now()->toDateString();
        }
    }

    /**
     * Copia el método de pago compartido al pago de cada cliente.
     */
    public function updatedSharedPaymentMethod(string $value): void
    {
        foreach (array_keys($this->payments) as $customerId) {
            $this->payments[(string) $customerId]['payment_method'] = $value;
        }
    }

    /**
     * Vuelve al primer tramo del listado al cambiar la búsqueda.
     */
    public function updatedInvoiceSearch(): void
    {
        $this->invoiceLimit = 20;
    }

    /**
     * Carga el siguiente tramo de facturas en el listado.
     */
    public function showMoreInvoices(): void
    {
        $this->invoiceLimit += 20;
    }

    /**
     * Copia el voucher compartido al pago de cada cliente mientras se escribe.
     */
    public function updatedSharedVoucherCode(string $value): void
    {
        foreach (array_keys($this->payments) as $customerId) {
            $this->payments[(string) $customerId]['voucher_code'] = $value;
        }
    }

    /**
     * Al escribir una nota de remisión busca coincidencias en el catálogo ERP
     * de la empresa para la factura indicada.
     */
    public function updated(string $propertyName, mixed $value): void
    {
        if ($propertyName === 'deliveryNotes' && is_array($value)) {
            foreach (array_keys($value) as $invoiceId) {
                $this->refreshDeliveryNoteLookup((string) $invoiceId);
            }

            return;
        }

        if (str_starts_with($propertyName, 'deliveryNotes.')) {
            $this->refreshDeliveryNoteLookup(substr($propertyName, strlen('deliveryNotes.')));
        }
    }

    /**
     * Completa la nota con una sugerencia elegida del catálogo ERP.
     */
    public function pickDeliveryNoteSuggestion(string $invoiceId, string $number): void
    {
        $this->deliveryNotes[$invoiceId] = $number;
        $this->deliveryNoteSuggestions[$invoiceId] = [];
        $this->deliveryNoteSources[$invoiceId] = 'catalog';
    }

    /**
     * @param  Invoice|null  $invoice  Factura ya resuelta por el llamador (opcional)
     */
    private function refreshDeliveryNoteLookup(string $invoiceId, ?Invoice $invoice = null): void
    {
        $value = trim((string) ($this->deliveryNotes[$invoiceId] ?? ''));

        if ($value === '') {
            $this->deliveryNoteSuggestions[$invoiceId] = [];
            $this->deliveryNoteSources[$invoiceId] = '';

            return;
        }

        $user = auth()->user();
        $tenantId = $user?->currentTenantId();

        if ($tenantId === null || $tenantId === '') {
            return;
        }

        $invoice ??= $this->selectedInvoices()->firstWhere('id', $invoiceId);
        $catalog = app(DeliveryNoteCatalogQuery::class);
        $customerIds = $invoice instanceof Invoice ? [(string) $invoice->customer_id] : [];
        $linkedIds = $catalog->linkedDeliveryNoteIds((string) $tenantId, $invoiceId);

        $this->deliveryNoteSuggestions[$invoiceId] = $catalog
            ->searchForInvoice((string) $tenantId, $value, $invoice instanceof Invoice ? $invoice : null)
            ->map(
                fn(ErpDeliveryNote $note): array => [
                    'number' => $note->number,
                    'customer_name' => $note->customer?->name ?? '',
                    'cardcode' => $note->customer?->cardcode ?? '',
                    'doc_date' => $note->doc_date?->format('d/m/Y'),
                    'linked' => in_array($note->id, $linkedIds, true),
                ],
            )
            ->values()
            ->all();

        $this->deliveryNoteSources[$invoiceId] = $catalog->findExact((string) $tenantId, $value, $customerIds) !== null ? 'catalog' : 'manual';
    }

    /**
     * Facturas seleccionadas en orden canónico: vencimiento, número e id.
     *
     * @return \Illuminate\Support\Collection<int, Invoice>
     */
    private function selectedInvoices(): \Illuminate\Support\Collection
    {
        if ($this->selectedInvoiceIds === []) {
            return collect();
        }

        return Invoice::query()
            ->withoutGlobalScope('tenant')
            ->with(['customer', 'salesRep'])
            ->whereIn('id', $this->selectedInvoiceIds)
            ->get()
            ->sort(function (Invoice $left, Invoice $right): int {
                $leftDue = $left->due_date?->timestamp ?? PHP_INT_MAX;
                $rightDue = $right->due_date?->timestamp ?? PHP_INT_MAX;

                return $leftDue <=> $rightDue ?: strcmp($left->number, $right->number) ?: strcmp($left->id, $right->id);
            })
            ->values();
    }

    /**
     * Advertencias de posible duplicidad para las facturas indicadas: cobros
     * aún no conciliados en dHermes y estado pagado/anulado en el ERP.
     *
     * @param  \Illuminate\Support\Collection<int, Invoice>  $invoices
     * @return list<array{invoice_id: string, invoice_number: string, currency: string, balance: string, pending_total: string, available: string, erp_reason: string|null, events: list<array{number_code: string, collected_on: string, status_label: string, amount: string, currency: string}>, events_total: int}>
     */
    private function duplicateWarnings(\Illuminate\Support\Collection $invoices, string $tenantId): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }

        $invoiceIds = $invoices->map(fn(Invoice $invoice): string => $invoice->id)->values()->all();

        $pendingQuery = app(PendingCollectionQuery::class);
        $pendingAmounts = $pendingQuery->amountsByInvoice($invoiceIds, $tenantId);
        $pendingEvents = $pendingQuery->eventsForInvoices($invoiceIds, $tenantId);

        $warnings = [];

        foreach ($invoices as $invoice) {
            $pendingTotal = bcadd(number_format($pendingAmounts[$invoice->id] ?? 0.0, 6, '.', ''), '0', 6);
            $balance = bcadd((string) $invoice->balance, '0', 6);

            $erpReason = match (true) {
                $invoice->cancelled => 'Figura anulada en el ERP',
                bccomp($balance, '0.000000', 6) <= 0 => 'Figura pagada en el ERP (saldo 0)',
                $invoice->status === InvoiceStatus::Closed => 'Figura cerrada en el ERP',
                default => null,
            };

            if ($erpReason === null && bccomp($pendingTotal, '0.000001', 6) <= 0) {
                continue;
            }

            $available = bcsub($balance, $pendingTotal, 6);

            if (bccomp($available, '0.000000', 6) < 0) {
                $available = '0.000000';
            }

            $events = [];

            foreach ($pendingEvents as $event) {
                $amountForInvoice = null;

                if ($event->relationLoaded('invoiceLines')) {
                    foreach ($event->invoiceLines as $line) {
                        if ($line instanceof CollectionEventInvoice && $line->invoice_id === $invoice->id) {
                            $amountForInvoice = bcadd(number_format((float) $line->amount, 6, '.', ''), '0', 6);
                            break;
                        }
                    }
                }

                if ($amountForInvoice === null && $event->invoice_id === $invoice->id) {
                    $amountForInvoice = bcadd(number_format((float) $event->amount, 6, '.', ''), '0', 6);
                }

                if ($amountForInvoice === null) {
                    continue;
                }

                $events[] = [
                    'number_code' => $event->number_code ?? '—',
                    'collected_on' => $event->collected_on->format('d/m/Y'),
                    'status_label' => $event->status->label(),
                    'amount' => $amountForInvoice,
                    'currency' => $event->currency,
                ];
            }

            $warnings[] = [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->displayNumber(),
                'currency' => $invoice->currency,
                'balance' => $balance,
                'pending_total' => $pendingTotal,
                'available' => $available,
                'erp_reason' => $erpReason,
                'events' => $events,
                'events_total' => count($events),
            ];
        }

        return $warnings;
    }

    public function save(): void
    {
        $user = auth()->user();

        abort_if($user === null, 403);

        $selectedInvoices = $this->selectedInvoices();

        /** @var \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, Invoice>> $groups */
        $groups = $selectedInvoices->groupBy(fn(Invoice $invoice): string => (string) $invoice->customer_id);
        $isMultipleCustomers = $groups->count() > 1;
        $isBlock = count($this->selectedInvoiceIds) > 1;

        $hasDuplicateWarning = $this->duplicateWarnings($selectedInvoices, (string) $user->currentTenantId()) !== [];

        $rules = [
            'selectedInvoiceIds' => ['required', 'array', 'min:1'],
            'selectedInvoiceIds.*' => ['string', 'uuid'],
            'confirmed' => ['accepted'],
        ];

        $messages = [
            'selectedInvoiceIds.required' => 'Selecciona una factura para registrar el cobro.',
            'selectedInvoiceIds.min' => 'Selecciona una factura para registrar el cobro.',
            'confirmed.accepted' => 'Debes confirmar la información antes de registrar el cobro.',
        ];

        if ($isMultipleCustomers) {
            $rules['payments'] = ['required', 'array'];
            $rules['payments.*.payment_method'] = ['required', Rule::enum(PaymentMethod::class)];
            $rules['payments.*.voucher_code'] = ['nullable', 'string', 'max:64'];
            $rules['payments.*.local_amount'] = ['nullable', 'numeric'];
            $rules['payments.*.proof'] = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'];
            $rules['expectedTotals.*'] = ['nullable', 'numeric', 'gt:0'];

            $messages['payments.*.payment_method.required'] = 'Selecciona el método de pago de cada cliente.';
            $messages['payments.*.voucher_code.max'] = 'El código de voucher no puede superar 64 caracteres.';
            $messages['payments.*.local_amount.numeric'] = 'El monto en moneda local debe ser numérico.';
        } else {
            $paymentMethod = PaymentMethod::tryFrom($this->paymentMethod);

            $rules['paymentMethod'] = ['required', Rule::enum(PaymentMethod::class)];
            $rules['voucherCode'] = ['nullable', 'string', 'max:64', Rule::requiredIf($paymentMethod !== null && $paymentMethod !== PaymentMethod::Cash && $paymentMethod !== PaymentMethod::Qr)];
            $rules['proof'] = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'];

            $messages['voucherCode.required'] = 'El código de voucher es obligatorio para este método de pago.';
        }

        if ($hasDuplicateWarning) {
            $rules['duplicateConfirmed'] = ['accepted'];
            $messages['duplicateConfirmed.accepted'] = 'Debes confirmar que entiendes el posible cobro duplicado.';
        }

        // Validación de notas de remisión
        $rules['deliveryNotes'] = ['nullable', 'array'];
        $rules['deliveryNotes.*'] = ['nullable', 'regex:/^\d{1,32}$/'];
        $messages['deliveryNotes.*.regex'] = 'La nota de remisión solo admite dígitos (1-32).';

        $this->validate($rules, $messages);

        if ($isMultipleCustomers) {
            $this->assertBatchPayments($groups->keys()->map(fn($customerId): string => (string) $customerId)->all());

            if ($this->getErrorBag()->isNotEmpty()) {
                return;
            }
        }

        $invoice = $selectedInvoices->first();

        abort_if($invoice === null, 404);

        Gate::authorize('create', [CollectionEvent::class, $invoice]);

        if ($isMultipleCustomers) {
            $paymentsByCustomer = [];

            foreach ($groups as $customerId => $group) {
                $customerId = (string) $customerId;
                $payment = is_array($this->payments[$customerId] ?? null) ? $this->payments[$customerId] : [];
                $capturedTotal = $this->expectedTotals[$customerId] ?? null;
                $groupTotal = $group->reduce(fn(string $carry, Invoice $groupInvoice): string => bcadd($carry, (string) $groupInvoice->balance, 6), '0.000000');

                $method = PaymentMethod::tryFrom((string) ($payment['payment_method'] ?? PaymentMethod::Cash->value));
                $voucherCode = trim((string) ($payment['voucher_code'] ?? ''));
                $voucherApplies = $method !== null && $method !== PaymentMethod::Cash && $method !== PaymentMethod::Qr;

                $paymentsByCustomer[$customerId] = [
                    'payment_method' => $method?->value ?? PaymentMethod::Cash->value,
                    'voucher_code' => $voucherApplies && $voucherCode !== '' ? $voucherCode : null,
                    'local_amount' => isset($payment['local_amount']) && $payment['local_amount'] !== '' ? $payment['local_amount'] : null,
                    'proof' => $payment['proof'] ?? null,
                    'amount' => $capturedTotal !== null && $capturedTotal !== '' ? $capturedTotal : $groupTotal,
                    'expected_total' => $capturedTotal !== null && $capturedTotal !== '' ? $capturedTotal : $groupTotal,
                ];
            }

            $events = app(RegisterCollectionBatch::class)->handle($user, $this->selectedInvoiceIds, $paymentsByCustomer, [
                'currency' => $this->currency,
                'delivered_by_user_id' => $this->deliveredById,
                'collected_on' => $this->collectedOn,
                'notes' => $this->notes === '' ? null : $this->notes,
                'delivery_notes' => $this->deliveryNotes,
            ]);

            $collectionCount = count($events);

            if ($this->embedded) {
                $this->dispatch('collection-created', collectionId: $events[0]->id, collectionCount: $collectionCount);

                return;
            }

            session()->flash('status', $collectionCount === 1 ? 'Cobro registrado correctamente.' : "{$collectionCount} cobros registrados correctamente.");
            $this->redirectRoute('collections.index');

            return;
        }

        $singleMethodRequiresVoucher = $this->paymentMethod !== PaymentMethod::Cash->value && $this->paymentMethod !== PaymentMethod::Qr->value;

        $basePayload = [
            'currency' => $this->currency,
            'local_amount' => $this->localAmount === '' ? null : $this->localAmount,
            'payment_method' => $this->paymentMethod,
            'delivered_by_user_id' => $this->deliveredById,
            'collected_on' => $this->collectedOn,
            'notes' => $this->notes === '' ? null : $this->notes,
            'voucher_code' => $singleMethodRequiresVoucher && $this->voucherCode !== '' ? $this->voucherCode : null,
            'proof' => $this->proof,
            'delivery_notes' => $this->deliveryNotes,
        ];

        $collection = $isBlock ? app(RegisterCollectionBlock::class)->handle($user, $this->selectedInvoiceIds, [...$basePayload, 'expected_total' => $this->selectedTotal === '' ? null : $this->selectedTotal, 'kind' => CollectionKind::Full->value]) : app(RegisterCollection::class)->handle($user, $invoice, [...$basePayload, 'amount' => $this->amount, 'kind' => $this->kind]);

        if ($this->embedded) {
            $this->dispatch('collection-created', collectionId: $collection->id, collectionCount: 1);

            return;
        }

        session()->flash('status', 'Cobro registrado correctamente.');
        $this->redirectRoute('collections.index');
    }

    /**
     * Valida a mano lo que depende de cada método de pago por cliente: el
     * voucher es obligatorio para los métodos que lo exigen.
     *
     * @param  list<string>  $customerIds
     */
    private function assertBatchPayments(array $customerIds): void
    {
        foreach ($customerIds as $customerId) {
            $payment = $this->payments[$customerId] ?? null;

            if (!is_array($payment)) {
                $this->addError('payments', 'Falta el pago de uno de los clientes seleccionados.');

                continue;
            }

            $method = PaymentMethod::tryFrom((string) ($payment['payment_method'] ?? ''));
            $voucherCode = trim((string) ($payment['voucher_code'] ?? ''));

            if ($method !== null && $method !== PaymentMethod::Cash && $method !== PaymentMethod::Qr && $voucherCode === '') {
                $this->addError("payments.{$customerId}.voucher_code", 'El código de voucher es obligatorio para este método de pago.');
            }
        }

        foreach (array_keys($this->payments) as $paymentCustomerId) {
            if (!in_array((string) $paymentCustomerId, $customerIds, true)) {
                $this->addError('payments', 'Hay pagos para clientes que no están en la selección.');
            }
        }
    }

    public function render()
    {
        $user = auth()->user();
        $membership = $user->currentMembership();

        abort_if($membership === null, 403);

        $selectedInvoices = $this->selectedInvoices();
        $invoice =
            $selectedInvoices->first() ??
            ($this->invoiceId !== ''
                ? Invoice::query()
                    ->with(['customer', 'salesRep'])
                    ->find($this->invoiceId)
                : null);

        $canCreate = $membership->role->sells();
        $isBlock = $selectedInvoices->count() > 1;

        $selectionGroups = $selectedInvoices
            ->groupBy(fn(Invoice $selectedInvoice): string => (string) $selectedInvoice->customer_id)
            ->map(function (\Illuminate\Support\Collection $groupInvoices, string $customerId): array {
                $payment = $this->payments[$customerId] ?? [];
                $method = PaymentMethod::tryFrom((string) ($payment['payment_method'] ?? ''));

                return [
                    'customer_id' => $customerId,
                    'customer' => $groupInvoices->first()?->customer,
                    'invoices' => $groupInvoices,
                    'currency' => $groupInvoices->first()?->currency,
                    'requires_voucher' => $method !== null && $method !== PaymentMethod::Cash && $method !== PaymentMethod::Qr,
                    'total' => $groupInvoices->reduce(fn(string $carry, Invoice $groupInvoice): string => bcadd($carry, (string) $groupInvoice->balance, 6), '0.000000'),
                ];
            })
            ->values();

        $isMultipleCustomers = $selectionGroups->count() > 1;
        $customerCount = $selectionGroups->count();

        $singleMethod = PaymentMethod::tryFrom($this->paymentMethod);
        $requiresVoucher = $singleMethod !== null && $singleMethod !== PaymentMethod::Cash && $singleMethod !== PaymentMethod::Qr;
        $hasVoucherMethod = $isMultipleCustomers && $selectionGroups->contains('requires_voucher', true);

        $tenantLocalCurrency = Tenant::query()->whereKey($membership->tenant_id)->value('local_currency');

        $invoiceQuery = $canCreate ? app(SellerPortfolioQuery::class)->filtered($user, ['search' => $this->invoiceSearch, 'sort' => 'due_asc']) : null;

        $invoiceTotal = $invoiceQuery?->count() ?? 0;
        $invoices = $invoiceQuery !== null ? $invoiceQuery->limit($this->invoiceLimit)->get() : collect();

        $tenantId = (string) $membership->tenant_id;
        $pendingCollectionQuery = app(PendingCollectionQuery::class);

        $visiblePendingAmounts = $invoices->isEmpty() ? [] : $pendingCollectionQuery->amountsByInvoice($invoices->map(fn(Invoice $option): string => $option->id)->values()->all(), $tenantId);

        $duplicateWarnings = $this->duplicateWarnings($selectedInvoices, $tenantId);

        $availableBalance = null;
        $remainingBalance = null;
        $amountExceedsAvailable = false;

        if (!$isBlock && $invoice !== null) {
            $singlePendingTotal = '0.000000';

            foreach ($duplicateWarnings as $warning) {
                if ($warning['invoice_id'] === $invoice->id) {
                    $singlePendingTotal = $warning['pending_total'];
                    break;
                }
            }

            $availableBalance = bcsub(bcadd((string) $invoice->balance, '0', 6), $singlePendingTotal, 6);

            if (bccomp($availableBalance, '0.000000', 6) < 0) {
                $availableBalance = '0.000000';
            }

            $enteredAmount = is_numeric($this->amount) ? bcadd(number_format((float) $this->amount, 6, '.', ''), '0', 6) : '0.000000';

            $remainingBalance = bcsub($availableBalance, $enteredAmount, 6);
            $amountExceedsAvailable = bccomp($enteredAmount, $availableBalance, 6) > 0;
        }

        return $this->view()->with([
            'invoice' => $invoice,
            'selectedInvoices' => $selectedInvoices,
            'duplicateWarnings' => $duplicateWarnings,
            'visiblePendingAmounts' => $visiblePendingAmounts,
            'availableBalance' => $availableBalance,
            'remainingBalance' => $remainingBalance,
            'amountExceedsAvailable' => $amountExceedsAvailable,
            'isBlock' => $isBlock,
            'isMultipleCustomers' => $isMultipleCustomers,
            'customerCount' => $customerCount,
            'selectionGroups' => $selectionGroups,
            'requiresVoucher' => $requiresVoucher,
            'hasVoucherMethod' => $hasVoucherMethod,
            'blockTotal' => (float) $this->selectedTotal,
            'tenantLocalCurrency' => is_string($tenantLocalCurrency) ? $tenantLocalCurrency : null,
            'invoices' => $invoices,
            'invoiceTotal' => $invoiceTotal,
            'canCreate' => $canCreate,
            'today' => now()->toDateString(),
            'deliverers' =>
                $user instanceof User
                    ? DeliveredBy::candidatesFor($user)
                        ->map(
                            fn(TenantUser $membership): array => [
                                'value' => $membership->user_id,
                                'label' => $membership->user?->name ?? 'Usuario',
                            ],
                        )
                        ->values()
                        ->all()
                    : [],
        ]);
    }
};
?>

@php
    $money = fn(string|int|float|null $value): string => number_format((float) $value, 2, ',', '.');

    $selectionBase = $selectedInvoices->first();
    $selectionCount = $selectedInvoices->count();
    $selectionCurrency = $selectionBase?->currency ?? $invoice?->currency;
    $onConfirmStep = $invoice !== null && $showConfirmation;
    $hasDuplicateWarning = !empty($duplicateWarnings);
@endphp

<div class="space-y-4 sm:space-y-6">
    {{-- ───────────── Encabezado ───────────── --}}
    @if (!$embedded)
        <header class="space-y-3">
            <x-breadcrumb :items="[
                ['label' => 'Inicio', 'url' => route('dashboard')],
                ['label' => 'Cobranzas', 'url' => route('collections.index')],
                ['label' => 'Registrar cobro'],
            ]" />

            <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                <div class="min-w-0">
                    <h1 class="page-title">Registrar cobro</h1>
                </div>
                <a href="{{ route('collections.index') }}" wire:navigate
                    class="btn btn-outline w-full justify-center sm:w-auto">
                    <svg class="size-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"
                        aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
                    </svg>
                    Volver a cobranzas
                </a>
            </div>
        </header>
    @endif

    {{-- ───────────── Indicador de pasos ───────────── --}}
    <ol class="flex items-center gap-3 text-xs font-medium sm:text-sm" aria-label="Progreso">
        <li class="flex items-center gap-2 {{ $onConfirmStep ? 'text-muted' : 'text-ink' }}"
            @if (!$onConfirmStep) aria-current="step" @endif>
            <span
                class="flex size-6 items-center justify-center rounded-full text-xs font-semibold
                {{ $onConfirmStep ? 'bg-brand-100 text-brand-700' : 'bg-brand-600 text-white' }}">
                @if ($onConfirmStep)
                    <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"
                        aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                    </svg>
                @else
                    1
                @endif
            </span>
            Facturas
        </li>

        <li class="h-px w-8 bg-line sm:w-12" aria-hidden="true"></li>

        <li class="flex items-center gap-2 {{ $onConfirmStep ? 'text-ink' : 'text-muted' }}"
            @if ($onConfirmStep) aria-current="step" @endif>
            <span
                class="flex size-6 items-center justify-center rounded-full text-xs font-semibold
                {{ $onConfirmStep ? 'bg-brand-600 text-white' : 'border border-line bg-surface text-muted' }}">
                2
            </span>
            Datos del cobro
        </li>
    </ol>

    {{-- ═════════════ PASO 1 · Selección de facturas ═════════════ --}}
    @if (!$showConfirmation)
        <section class="card">
            <div class="space-y-4 border-b border-line p-4">
                <div>
                    <h2 class="text-sm font-semibold text-ink">Selecciona una o varias facturas</h2>
                </div>

                <div>
                    <label for="invoice-search" class="sr-only">Buscar factura o cliente</label>
                    <div class="relative">
                        <svg class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted"
                            fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                        <input id="invoice-search" type="search" wire:model.live.debounce.400ms="invoiceSearch"
                            placeholder="Factura o cliente..." class="input pl-9 pr-4">
                        <svg wire:loading wire:target="invoiceSearch"
                            class="absolute right-3 top-1/2 size-4 -translate-y-1/2 animate-spin text-muted"
                            fill="none" viewBox="0 0 24 24" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor"
                                stroke-width="4" />
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                        </svg>
                    </div>
                </div>
            </div>

            @php
                $hasSelection = $selectedInvoices->isNotEmpty();

                $alertIcon = <<<'HTML'
                    <svg class="mt-0.5 size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                    </svg>
                HTML;
            @endphp

            @if (!$canCreate)
                {{-- ─────────── Sin permiso ─────────── --}}
                <div class="px-4 pb-4 sm:px-6 sm:pb-6">
                    <div class="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-3 text-sm text-amber-800"
                        role="alert">
                        {!! $alertIcon !!}
                        <p class="min-w-0">Tu rol no permite registrar cobros.</p>
                    </div>
                </div>
            @else
                <div class="space-y-3 p-4 sm:space-y-4">
                    @error('invoices')
                        <p class="field-error">{{ $message }}</p>
                    @enderror

                    {{-- ─────────── Selección actual ─────────── --}}
                    @if ($hasSelection)
                        <div class="rounded-xl bg-brand-50/70 px-3 py-2.5 ring-1 ring-brand-200 sm:px-4"
                            aria-live="polite">
                            <div class="flex items-center justify-between gap-3">
                                <p class="min-w-0 truncate text-sm font-semibold text-ink">
                                    @if ($isMultipleCustomers)
                                        {{ $customerCount }} clientes
                                    @else
                                        {{ $selectionBase?->customer?->name }}
                                    @endif
                                </p>
                                <p class="shrink-0 text-xs tabular-nums text-muted">
                                    @if ($isMultipleCustomers)
                                        {{ $customerCount }} clientes · {{ $selectionCount }} facturas ·
                                        {{ $selectionCurrency }} {{ $money($blockTotal) }}
                                    @else
                                        {{ $selectionCount }} · {{ $selectionCurrency }} {{ $money($blockTotal) }}
                                    @endif
                                </p>
                                <button type="button" wire:click="changeInvoice"
                                    class="shrink-0 rounded-md px-1.5 py-0.5 text-xs font-medium text-brand-700 transition hover:bg-brand-100 hover:text-brand-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
                                    Limpiar
                                </button>
                            </div>

                            <div class="mt-2 flex flex-wrap gap-1">
                                @foreach ($selectedInvoices as $selectedInvoice)
                                    <span wire:key="selected-chip-{{ $selectedInvoice->id }}"
                                        class="inline-flex items-center gap-1 rounded-md bg-white py-0.5 pl-2 pr-0.5 text-[11px] font-medium text-ink ring-1 ring-brand-200">
                                        {{ $selectedInvoice->displayNumber() }}
                                        <button type="button"
                                            wire:click="toggleInvoiceSelection('{{ $selectedInvoice->id }}')"
                                            aria-label="Quitar factura {{ $selectedInvoice->displayNumber() }}"
                                            class="flex size-4 items-center justify-center rounded text-brand-700 transition hover:bg-brand-100 hover:text-brand-900">
                                            <svg class="size-2.5" fill="none" stroke="currentColor"
                                                stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    d="M6 18 18 6M6 6l12 12" />
                                            </svg>
                                        </button>
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- ─────────── Posible duplicidad ─────────── --}}
                    @if ($hasDuplicateWarning)
                        <div class="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-2 text-amber-800"
                            role="alert">
                            {!! $alertIcon !!}
                            <div class="min-w-0 text-xs">
                                <p class="font-semibold text-amber-900">Posible duplicidad de cobro</p>
                                <p class="mt-0.5">
                                    La deuda ya tiene un cobro existente!
                                </p>
                                <ul class="mt-1 space-y-0.5 font-medium text-amber-900">
                                    @foreach ($duplicateWarnings as $warning)
                                        <li wire:key="duplicate-warning-step1-{{ $warning['invoice_id'] }}">
                                            {{ $warning['invoice_number'] }}
                                            @if (bccomp($warning['pending_total'], '0.000001', 6) > 0)
                                                <span class="font-normal">· {{ $warning['currency'] }}
                                                    {{ $money($warning['pending_total']) }} pendiente de
                                                    conciliar</span>
                                            @endif
                                            @if ($warning['erp_reason'])
                                                <span class="font-normal">· {{ $warning['erp_reason'] }}</span>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    @endif

                    {{-- ─────────── Lista de facturas ─────────── --}}
                    <div class="space-y-1 transition-opacity sm:max-h-[56dvh] sm:overflow-y-auto sm:overscroll-contain sm:pr-1"
                        wire:loading.class="opacity-50" wire:target="invoiceSearch" role="group"
                        aria-label="Facturas disponibles">
                        @forelse ($invoices as $option)
                            @php
                                $isSelected = in_array($option->id, $selectedInvoiceIds, true);
                                $isBlocked =
                                    !$isSelected && $hasSelection && $option->currency !== $selectionBase->currency;
                                $isOverdue = (bool) $option->due_date?->isPast();
                                $hasPendingCollection = ($visiblePendingAmounts[$option->id] ?? 0) > 0.000001;
                            @endphp

                            <button type="button" wire:key="invoice-option-{{ $option->id }}"
                                wire:click="toggleInvoiceSelection('{{ $option->id }}')"
                                @disabled($isBlocked) aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                                class="flex w-full items-start gap-2.5 rounded-xl border p-2 text-left transition
                        focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-1
                        disabled:cursor-not-allowed disabled:opacity-50 sm:gap-3 sm:px-3.5
                        {{ $isSelected
                            ? 'border-brand-300 bg-brand-50/70'
                            : 'border-line bg-surface hover:border-brand-300 hover:bg-brand-50/40' }}">

                                {{-- Checkbox --}}
                                <span
                                    class="mt-0.5 flex size-[18px] shrink-0 items-center justify-center rounded-[5px] border transition
                        {{ $isSelected ? 'border-brand-600 bg-brand-600 text-white' : 'border-line bg-white text-transparent' }}">
                                    <svg class="size-3" fill="none" stroke="currentColor" stroke-width="3"
                                        viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="m4.5 12.75 6 6 9-13.5" />
                                    </svg>
                                </span>

                                {{-- Contenido: 2 líneas base, badges solo si aplican --}}
                                <span class="min-w-0 flex-1">
                                    <span class="flex items-baseline justify-between gap-3">
                                        <span
                                            class="min-w-0 truncate text-sm font-semibold text-ink">{{ $option->customer?->name }}</span>
                                        <span
                                            class="shrink-0 text-sm font-semibold tabular-nums text-ink">{{ $money($option->balance) }}</span>
                                    </span>

                                    <span class="mt-0.5 flex items-baseline justify-between gap-3">
                                        <span class="min-w-0 truncate text-[11px] text-muted">
                                            {{ $option->displayNumber() }} · {{ $option->customer?->cardcode }} ·
                                            Vence
                                            {{ $option->due_date?->format('d/m/Y') ?? '—' }}
                                        </span>
                                        <span class="shrink-0 text-[11px] text-muted">{{ $option->currency }}</span>
                                    </span>

                                    @if ($isOverdue || $hasPendingCollection || $isBlocked)
                                        <span class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                            @if ($isOverdue)
                                                <span
                                                    class="rounded-full bg-red-50 px-1.5 py-px text-[10px] font-semibold uppercase tracking-wide text-red-700">
                                                    Vencida
                                                </span>
                                            @endif
                                            @if ($hasPendingCollection)
                                                <span
                                                    class="rounded-full bg-amber-100 px-1.5 py-px text-[10px] font-semibold uppercase tracking-wide text-amber-800">
                                                    Cobro pendiente
                                                </span>
                                            @endif
                                            @if ($isBlocked)
                                                <span class="text-[11px] text-muted">Otra moneda</span>
                                            @endif
                                        </span>
                                    @endif
                                </span>
                            </button>
                        @empty
                            <div class="flex flex-col items-center gap-1.5 px-4 py-10 text-center">
                                <svg class="size-7 text-muted/70" fill="none" stroke="currentColor"
                                    stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                                </svg>
                                <p class="text-sm font-medium text-ink">No hay facturas abiertas con estos criterios.
                                </p>
                                <p class="text-xs text-muted">Prueba con otro número, documento o cliente.</p>
                            </div>
                        @endforelse

                        @if ($invoices->count() < $invoiceTotal)
                            <div class="flex flex-col items-center gap-2">
                                <p class="text-xs text-muted">
                                    Mostrando {{ $invoices->count() }} de {{ $invoiceTotal }} facturas
                                </p>
                                <button type="button" wire:click="showMoreInvoices" wire:loading.attr="disabled"
                                    wire:target="showMoreInvoices"
                                    class="btn btn-outline w-full justify-center disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                                    <span wire:loading.remove wire:target="showMoreInvoices">Mostrar más</span>
                                    <span wire:loading wire:target="showMoreInvoices">Cargando…</span>
                                </button>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- ─────────── Barra de acción ─────────── --}}
                <div
                    class="sticky bottom-0 z-10 flex items-center justify-between gap-3 rounded-b-[inherit] border-t border-line bg-surface/95 px-4 py-2.5 backdrop-blur sm:px-6 sm:py-3">
                    <div class="min-w-0">
                        @if ($hasSelection)
                            <p class="text-xs text-muted">
                                @if ($isMultipleCustomers)
                                    {{ $selectionCount }} facturas · {{ $customerCount }} clientes seleccionados
                                @else
                                    {{ $selectionCount }}
                                    {{ $selectionCount === 1 ? 'factura seleccionada' : 'facturas seleccionadas' }}
                                @endif
                            </p>
                            <p class="text-sm font-semibold tabular-nums text-ink">
                                {{ $selectionCurrency }} {{ $money($blockTotal) }}
                            </p>
                        @else
                            <p class="text-sm text-muted">Selecciona facturas para continuar</p>
                        @endif
                    </div>

                    <button type="button" wire:click="openConfirmation" @disabled(!$hasSelection)
                        class="btn btn-dark shrink-0 disabled:cursor-not-allowed disabled:opacity-50">
                        Continuar
                        <svg class="size-4" fill="none" stroke="currentColor" stroke-width="2"
                            viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3" />
                        </svg>
                    </button>
                </div>
            @endif
        </section>
    @endif

    {{-- ═════════════ PASO 2 · Confirmación y datos ═════════════ --}}
    @if ($onConfirmStep)
        {{-- Resumen --}}
        <section class="card">
            <div class="flex items-start justify-between gap-3 p-4 sm:p-6">
                <div class="min-w-0">
                    <p class="stat-label">
                        {{ $isMultipleCustomers ? 'Facturas seleccionadas' : ($isBlock ? 'Bloque seleccionado' : 'Factura seleccionada') }}
                    </p>
                    <h2 class="mt-1 truncate text-base font-semibold text-ink sm:text-lg">
                        @if ($isMultipleCustomers)
                            {{ $customerCount }} clientes
                        @else
                            {{ $invoice->customer?->name }}
                        @endif
                    </h2>
                    <p class="mt-0.5 text-sm text-muted">
                        @if ($isMultipleCustomers)
                            {{ $selectedInvoices->count() }} facturas · {{ $selectionCurrency }}
                            {{ $money($blockTotal) }}
                        @elseif ($isBlock)
                            {{ $invoice->customer?->cardcode }} · {{ $selectedInvoices->count() }} facturas
                        @else
                            {{ $invoice->displayNumber() }} · {{ $invoice->docentry }} ·
                            {{ $invoice->customer?->cardcode }}
                        @endif
                    </p>
                </div>

                <button type="button" wire:click="backToSelection"
                    class="shrink-0 rounded-md text-sm font-medium text-brand-700 transition hover:text-brand-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
                    Cambiar
                </button>
            </div>

            <div class="border-t border-line p-4 sm:p-6">
                @if ($isMultipleCustomers)
                    <div class="space-y-5">
                        @foreach ($selectionGroups as $group)
                            <div wire:key="summary-group-{{ $group['customer_id'] }}">
                                <div class="flex items-baseline justify-between gap-3">
                                    <p class="min-w-0 truncate font-medium text-ink">
                                        {{ $group['customer']?->name }}
                                        <span
                                            class="ml-1 font-mono text-[11px] font-normal text-muted">{{ $group['customer']?->cardcode }}</span>
                                    </p>
                                    <p class="shrink-0 font-medium tabular-nums text-ink">
                                        {{ $group['currency'] }} {{ $money($group['total']) }}
                                    </p>
                                </div>

                                <ul class="divide-y divide-line text-sm">
                                    @foreach ($group['invoices'] as $selectedInvoice)
                                        <li wire:key="selected-summary-{{ $selectedInvoice->id }}"
                                            class="flex items-start justify-between gap-3 py-2.5 first:pt-0">
                                            <div class="min-w-0">
                                                <p class="font-medium text-ink">
                                                    {{ $selectedInvoice->displayNumber() }}
                                                    <span
                                                        class="ml-1 font-mono text-[11px] font-normal text-muted">{{ $selectedInvoice->docentry }}</span>
                                                </p>
                                                <p class="mt-0.5 text-xs text-muted">Vence
                                                    {{ $selectedInvoice->due_date?->format('d/m/Y') ?? '—' }}</p>
                                            </div>
                                            <p class="shrink-0 font-medium tabular-nums text-ink">
                                                {{ $selectedInvoice->currency }}
                                                {{ $money($selectedInvoice->balance) }}
                                            </p>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach

                        <div class="flex items-center justify-between gap-3 rounded-xl bg-canvas px-4 py-3">
                            <p class="text-sm font-medium text-muted">Total general</p>
                            <p class="text-base font-semibold tabular-nums text-ink">
                                {{ $selectionCurrency }} {{ $money($blockTotal) }}
                            </p>
                        </div>
                    </div>
                @elseif ($isBlock)
                    <ul class="divide-y divide-line text-sm">
                        @foreach ($selectedInvoices as $selectedInvoice)
                            <li wire:key="selected-summary-{{ $selectedInvoice->id }}"
                                class="flex items-start justify-between gap-3 py-2.5 first:pt-0">
                                <div class="min-w-0">
                                    <p class="font-medium text-ink">
                                        {{ $selectedInvoice->displayNumber() }}
                                        <span
                                            class="ml-1 font-mono text-[11px] font-normal text-muted">{{ $selectedInvoice->docentry }}</span>
                                    </p>
                                    <p class="mt-0.5 text-xs text-muted">Vence
                                        {{ $selectedInvoice->due_date?->format('d/m/Y') ?? '—' }}</p>
                                </div>
                                <p class="shrink-0 font-medium tabular-nums text-ink">
                                    {{ $selectedInvoice->currency }} {{ $money($selectedInvoice->balance) }}
                                </p>
                            </li>
                        @endforeach
                    </ul>

                    <div class="mt-3 flex items-center justify-between gap-3 rounded-xl bg-canvas px-4 py-3">
                        <p class="text-sm font-medium text-muted">Total del bloque</p>
                        <p class="text-base font-semibold tabular-nums text-ink">
                            {{ $invoice->currency }} {{ $money($blockTotal) }}
                        </p>
                    </div>
                @else
                    <dl class="grid grid-cols-2 gap-x-4 gap-y-4 text-sm sm:grid-cols-4">
                        <div class="min-w-0">
                            <dt class="text-xs text-muted">Cliente</dt>
                            <dd class="mt-0.5 truncate font-medium text-ink">{{ $invoice->customer?->name }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="text-xs text-muted">Vendedor</dt>
                            <dd class="mt-0.5 truncate font-medium text-ink">{{ $invoice->salesRep?->name ?? '—' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted">Moneda</dt>
                            <dd class="mt-0.5 font-medium text-ink">{{ $invoice->currency }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted">Saldo pendiente</dt>
                            <dd class="mt-0.5 font-semibold tabular-nums text-ink">
                                {{ $invoice->currency }} {{ $money($invoice->balance) }}
                            </dd>
                        </div>
                    </dl>
                @endif
            </div>
        </section>

        {{-- Posible duplicidad de cobro --}}
        @if ($hasDuplicateWarning)
            <div class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 sm:p-5"
                role="alert">
                <svg class="mt-0.5 size-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2"
                    viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round"
                        d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                </svg>
                <div class="min-w-0">
                    <p class="font-semibold text-amber-900">Posible duplicidad de cobro</p>
                    <p class="mt-1">
                        @if ($isBlock || $isMultipleCustomers)
                            Una o más de estas facturas ya tienen cobros registrados sin conciliar o figuran pagadas en
                            el ERP. Verifica que no sea el mismo pago antes de registrar uno nuevo.
                        @else
                            Esta factura ya tiene cobros registrados sin conciliar o figura pagada en el ERP. Verifica
                            que no sea el mismo pago antes de registrar uno nuevo.
                        @endif
                    </p>

                    <ul class="mt-3 space-y-3">
                        @foreach ($duplicateWarnings as $warning)
                            <li wire:key="duplicate-warning-step2-{{ $warning['invoice_id'] }}">
                                <p class="font-medium text-amber-900">{{ $warning['invoice_number'] }}</p>

                                @if ($warning['erp_reason'])
                                    <p class="mt-0.5">{{ $warning['erp_reason'] }}</p>
                                @endif

                                @if ($warning['events'] !== [])
                                    <ul class="mt-1 space-y-0.5">
                                        @foreach (array_slice($warning['events'], 0, 5) as $eventIndex => $event)
                                            <li
                                                wire:key="duplicate-warning-event-{{ $warning['invoice_id'] }}-{{ $eventIndex }}">
                                                {{ $event['number_code'] }} · {{ $event['collected_on'] }} ·
                                                {{ $event['status_label'] }} · {{ $event['currency'] }}
                                                {{ $money($event['amount']) }}
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if ($warning['events_total'] > 5)
                                        <p class="mt-0.5 text-xs">y {{ $warning['events_total'] - 5 }} más</p>
                                    @endif
                                @endif

                                @if (bccomp($warning['pending_total'], '0.000001', 6) > 0)
                                    <p class="mt-1">
                                        Cobros sin conciliar: <span
                                            class="font-semibold tabular-nums">{{ $warning['currency'] }}
                                            {{ $money($warning['pending_total']) }}</span>
                                    </p>
                                @endif

                                <p>
                                    Saldo disponible para nuevos cobros: <span
                                        class="font-semibold tabular-nums">{{ $warning['currency'] }}
                                        {{ $money($warning['available']) }}</span>
                                </p>
                            </li>
                        @endforeach
                    </ul>

                    @if ($isMultipleCustomers)
                        <p class="mt-3 font-medium text-amber-900">
                            Cada cobro por cliente no podrá registrarse mientras existan cobros sin conciliar en sus
                            facturas.
                        </p>
                    @elseif ($isBlock)
                        <p class="mt-3 font-medium text-amber-900">
                            En un bloque, el cobro no podrá registrarse mientras existan cobros sin conciliar en estas
                            facturas.
                        </p>
                    @endif
                </div>
            </div>
        @endif

        {{-- Formulario --}}
        <section class="card">
            <form wire:submit="save">
                <div class="space-y-6 p-4 sm:p-6">
                    <h2 class="text-base font-semibold text-ink">
                        {{ $isMultipleCustomers ? 'Datos de los cobros' : 'Datos del cobro' }}</h2>

                    @if (!$isBlock || $isMultipleCustomers)
                        @error('invoices')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                    @endif

                    @if (!$isMultipleCustomers)
                        {{-- Importe --}}
                        <fieldset>
                            <legend class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted">Importe
                            </legend>

                            <div class="grid gap-4 sm:grid-cols-2">
                                @if ($isBlock)
                                    <div>
                                        <label for="collection-block-total" class="label">Total del bloque</label>
                                        <div class="relative">
                                            <input id="collection-block-total" type="text"
                                                value="{{ $money($blockTotal) }}" readonly
                                                class="input bg-canvas pr-14 font-semibold tabular-nums">
                                            <span
                                                class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm font-medium text-muted">
                                                {{ $currency }}
                                            </span>
                                        </div>
                                        @error('invoices')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                        @error('currency')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @else
                                    <div>
                                        <label for="collection-amount" class="label">Monto</label>
                                        <div class="relative">
                                            <input id="collection-amount" type="number" step="0.000001"
                                                min="0" inputmode="decimal"
                                                wire:model.live.debounce.500ms="amount" required
                                                class="input pr-16 tabular-nums">
                                            <span
                                                class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm font-medium text-muted">
                                                {{ $currency }}
                                            </span>
                                        </div>
                                        @error('amount')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                        @error('currency')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                    </div>

                                    <div>
                                        <label for="collection-kind" class="label">Tipo de cobro</label>
                                        <select id="collection-kind" wire:model.live="kind" required class="select">
                                            <option value="full">Total</option>
                                            <option value="partial">Parcial</option>
                                        </select>
                                        @error('kind')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @endif

                            </div>

                            @if (
                                !$isBlock &&
                                    $kind === \App\Enums\CollectionKind::Partial->value &&
                                    $availableBalance !== null &&
                                    $remainingBalance !== null)
                                <div class="mt-4 grid gap-2 rounded-xl bg-canvas px-4 py-3 text-sm sm:grid-cols-2"
                                    aria-live="polite">
                                    <p class="text-muted">
                                        Saldo disponible:
                                        <span class="font-semibold tabular-nums text-ink">{{ $currency }}
                                            {{ $money($availableBalance) }}</span>
                                    </p>
                                    <p class="{{ $amountExceedsAvailable ? 'text-red-700' : 'text-muted' }}">
                                        Saldo restante después de este cobro:
                                        <span
                                            class="font-semibold tabular-nums {{ $amountExceedsAvailable ? 'text-red-700' : 'text-ink' }}">{{ $currency }}
                                            {{ $money($remainingBalance) }}</span>
                                    </p>
                                </div>
                            @endif
                        </fieldset>
                    @endif

                    @if ($isMultipleCustomers)
                        {{-- Pago por cliente --}}
                        <fieldset>
                            <legend class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted">Pago por
                                cliente</legend>

                            @error('payments')
                                <p class="field-error mb-3">{{ $message }}</p>
                            @enderror

                            <div class="mb-4 rounded-xl border border-brand-100 bg-brand-50/50 p-4">
                                <label for="collection-shared-method" class="label">Método de pago</label>
                                <select id="collection-shared-method" wire:model.live="sharedPaymentMethod"
                                    class="select">
                                    @foreach (\App\Enums\PaymentMethod::cases() as $method)
                                        <option value="{{ $method->value }}">{{ $method->label() }}</option>
                                    @endforeach
                                </select>
                                <p class="mt-1 text-xs text-muted">
                                    Se aplica a todos los clientes; puedes cambiarlo en una tarjeta si lo necesitas.
                                </p>
                            </div>

                            @if ($hasVoucherMethod)
                                <div class="mb-4 rounded-xl border border-brand-100 bg-brand-50/50 p-4">
                                    <label for="collection-shared-voucher" class="label">Id. Transferencia /
                                        Voucher</label>
                                    <input id="collection-shared-voucher" type="text" maxlength="64"
                                        wire:model.live.debounce.300ms="sharedVoucherCode"
                                        placeholder="Ej. 1120101023" aria-describedby="collection-shared-voucher-help"
                                        class="input">
                                    <p id="collection-shared-voucher-help" class="mt-1 text-xs text-muted">
                                        Se copia en todos los clientes; puedes ajustar uno en su tarjeta si hace falta.
                                    </p>
                                    @error('voucher_code')
                                        <p class="field-error">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif

                            <div class="space-y-4">
                                @foreach ($selectionGroups as $group)
                                    @php $customerId = $group['customer_id']; @endphp

                                    <div wire:key="payment-group-{{ $customerId }}"
                                        class="space-y-4 rounded-xl border border-line bg-canvas/60 p-4">
                                        <div class="flex items-baseline justify-between gap-3">
                                            <p class="min-w-0 truncate font-medium text-ink">
                                                {{ $group['customer']?->name }}
                                                <span
                                                    class="ml-1 font-mono text-[11px] font-normal text-muted">{{ $group['customer']?->cardcode }}</span>
                                            </p>
                                            <p class="shrink-0 text-xs text-muted">
                                                {{ $group['invoices']->count() }}
                                                {{ $group['invoices']->count() === 1 ? 'factura' : 'facturas' }} · se
                                                creará un cobro
                                            </p>
                                        </div>

                                        <div class="grid gap-4 sm:grid-cols-2">
                                            <div>
                                                <label for="collection-payment-total-{{ $customerId }}"
                                                    class="label">Total del cliente</label>
                                                <div class="relative">
                                                    <input id="collection-payment-total-{{ $customerId }}"
                                                        type="text" value="{{ $money($group['total']) }}"
                                                        readonly
                                                        class="input bg-canvas pr-14 font-semibold tabular-nums">
                                                    <span
                                                        class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm font-medium text-muted">
                                                        {{ $group['currency'] }}
                                                    </span>
                                                </div>
                                            </div>

                                            <div>
                                                <label for="collection-payment-method-{{ $customerId }}"
                                                    class="label">Método de pago</label>
                                                <select id="collection-payment-method-{{ $customerId }}"
                                                    wire:model.live="payments.{{ $customerId }}.payment_method"
                                                    required class="select">
                                                    @foreach (\App\Enums\PaymentMethod::cases() as $method)
                                                        <option value="{{ $method->value }}">{{ $method->label() }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                                @error('payments.' . $customerId . '.payment_method')
                                                    <p class="field-error">{{ $message }}</p>
                                                @enderror
                                            </div>

                                            @if ($group['requires_voucher'])
                                                <div>
                                                    <label for="collection-payment-voucher-{{ $customerId }}"
                                                        class="label">Id. Transferencia / Voucher</label>
                                                    <input id="collection-payment-voucher-{{ $customerId }}"
                                                        type="text" maxlength="64"
                                                        wire:model="payments.{{ $customerId }}.voucher_code"
                                                        placeholder="Ej. 1120101023"
                                                        aria-describedby="collection-payment-voucher-help-{{ $customerId }}"
                                                        class="input">
                                                    <p id="collection-payment-voucher-help-{{ $customerId }}"
                                                        class="mt-1 text-xs text-muted">
                                                        Obligatorio para este método de pago.
                                                    </p>
                                                    @error('payments.' . $customerId . '.voucher_code')
                                                        <p class="field-error">{{ $message }}</p>
                                                    @enderror
                                                </div>
                                            @endif

                                            @if ($group['currency'] !== $tenantLocalCurrency)
                                                <div>
                                                    <label for="collection-payment-local-amount-{{ $customerId }}"
                                                        class="label">
                                                        Monto en moneda local
                                                        <span class="font-normal text-muted">(opcional)</span>
                                                    </label>
                                                    <input id="collection-payment-local-amount-{{ $customerId }}"
                                                        type="number" step="0.000001" min="0"
                                                        inputmode="decimal"
                                                        wire:model="payments.{{ $customerId }}.local_amount"
                                                        class="input tabular-nums">
                                                    @error('payments.' . $customerId . '.local_amount')
                                                        <p class="field-error">{{ $message }}</p>
                                                    @enderror
                                                </div>
                                            @endif
                                        </div>

                                        <div>
                                            <label for="collection-payment-proof-{{ $customerId }}"
                                                class="label">
                                                Comprobante <span class="font-normal text-muted">(opcional)</span>
                                            </label>
                                            <div class="rounded-xl border border-dashed border-line bg-canvas p-3">
                                                <input id="collection-payment-proof-{{ $customerId }}"
                                                    type="file" wire:model="payments.{{ $customerId }}.proof"
                                                    accept=".jpg,.jpeg,.png,.webp,.pdf"
                                                    class="block w-full text-sm text-muted file:mr-3 file:cursor-pointer file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-700 hover:file:bg-brand-100">
                                                <div
                                                    class="mt-2 flex items-center justify-between gap-2 text-xs text-muted">
                                                    <span>JPG, PNG, WEBP o PDF · máx. 5 MB</span>
                                                    <span wire:loading
                                                        wire:target="payments.{{ $customerId }}.proof"
                                                        class="font-medium text-brand-700">Subiendo…</span>
                                                </div>
                                            </div>
                                            @error('payments.' . $customerId . '.proof')
                                                <p class="field-error">{{ $message }}</p>
                                            @enderror
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </fieldset>
                    @endif

                    {{-- Pago --}}
                    <fieldset class="border-t border-line pt-6">
                        <legend class="sr-only">Pago</legend>
                        <p class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted" aria-hidden="true">
                            Pago</p>

                        <div class="grid gap-4 sm:grid-cols-2">
                            @if (!$isMultipleCustomers)
                                <div>
                                    <label for="collection-method" class="label">Método de pago</label>
                                    <select id="collection-method" wire:model.live="paymentMethod" required
                                        class="select">
                                        @foreach (\App\Enums\PaymentMethod::cases() as $method)
                                            <option value="{{ $method->value }}">{{ $method->label() }}</option>
                                        @endforeach
                                    </select>
                                    @error('payment_method')
                                        <p class="field-error">{{ $message }}</p>
                                    @enderror
                                </div>

                                @if ($requiresVoucher)
                                    <div>
                                        <label for="collection-voucher" class="label">Id. Transferencia /
                                            Voucher</label>
                                        <input id="collection-voucher" type="text" maxlength="64"
                                            wire:model="voucherCode" placeholder="Ej. 1120101023"
                                            aria-describedby="collection-voucher-help" class="input">
                                        <p id="collection-voucher-help" class="mt-1 text-xs text-muted">
                                            Obligatorio para este método de pago.
                                        </p>
                                        @error('voucherCode')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                        @error('voucher_code')
                                            <p class="field-error">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @endif
                            @endif

                            <div>
                                <label for="collection-date" class="label">Fecha de cobro</label>
                                <input id="collection-date" type="date" max="{{ $today }}"
                                    wire:model="collectedOn" required class="input">
                                @error('collected_on')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="collection-delivered-by" class="label">Entregado por</label>
                                <select id="collection-delivered-by" wire:model="deliveredById" class="select"
                                    @if ($isBlock || $isMultipleCustomers) aria-describedby="collection-delivered-by-help" @endif>
                                    <option value="">Ninguno</option>
                                    @foreach ($deliverers as $deliverer)
                                        <option value="{{ $deliverer['value'] }}">{{ $deliverer['label'] }}
                                        </option>
                                    @endforeach
                                </select>
                                @if ($isMultipleCustomers)
                                    <p id="collection-delivered-by-help" class="mt-1 text-xs text-muted">Aplica a
                                        todos
                                        los cobros.</p>
                                @elseif ($isBlock)
                                    <p id="collection-delivered-by-help" class="mt-1 text-xs text-muted">Aplica a todo
                                        el bloque.</p>
                                @endif
                                @error('delivered_by_user_id')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    </fieldset>

                    {{-- Notas de remisión --}}
                    @if (!$isMultipleCustomers)
                        <fieldset class="border-t border-line pt-5 sm:pt-6">
                            <legend class="sr-only">Notas de remisión</legend>
                            <p class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted"
                                aria-hidden="true">
                                Notas de remisión
                            </p>

                            @php
                                $selectedForNotes = $selectedInvoices;
                                $tenantRequiresNote =
                                    $selectedForNotes->first()?->tenant?->requires_delivery_note ?? false;
                            @endphp

                            @if (filled($selectedForNotes))
                                <fieldset class="min-w-0">

                                    {{-- Encabezado general --}}
                                    <legend class="mb-3 w-full">
                                        <span class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">

                                            <span
                                                class="inline-flex items-center gap-2 text-sm font-semibold text-ink">
                                                Notas de entrega

                                                <span
                                                    class="inline-flex h-5 min-w-5 items-center justify-center
                                 rounded-full bg-brand-100 px-1.5 text-xs font-semibold
                                 tabular-nums text-brand-800">
                                                    {{ count($selectedForNotes) }}
                                                </span>
                                            </span>

                                            @if ($tenantRequiresNote)
                                                <span
                                                    class="inline-flex items-center gap-1 text-xs font-medium text-muted">
                                                    <span class="text-rose-600" aria-hidden="true">*</span>
                                                    Obligatorias
                                                </span>
                                            @else
                                                <span class="text-xs text-muted">
                                                    Opcionales
                                                </span>
                                            @endif

                                        </span>
                                    </legend>

                                    {{-- Grid responsive según el espacio disponible --}}
                                    <div
                                        class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,18rem),1fr))]
                    items-start gap-3">

                                        @foreach ($selectedForNotes as $noteInvoice)
                                            @php
                                                $id = (string) $noteInvoice->id;
                                                $invoiceNumber = $noteInvoice->displayNumber();
                                                $inputId = "delivery-note-{$id}";
                                                $field = "deliveryNotes.{$id}";

                                                $source = $deliveryNoteSources[$id] ?? '';
                                                $value = $deliveryNotes[$id] ?? '';
                                                $suggestions = $deliveryNoteSuggestions[$id] ?? [];

                                                $hasError = $errors->has($field);
                                                $isCatalog = $source === 'catalog';
                                                $isManual = $source === 'manual' && $value !== '';
                                            @endphp

                                            {{-- Tarjeta de factura --}}
                                            <div wire:key="delivery-note-card-{{ $id }}"
                                                @class([
                                                    'min-w-0 rounded-xl border bg-surface p-3 transition-colors',
                                                    'border-line focus-within:border-brand-500' => !$hasError,
                                                    'border-rose-300' => $hasError,
                                                ])>

                                                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">

                                                    {{-- Factura y estado --}}
                                                    <div
                                                        class="flex min-w-0 flex-[1_1_12rem] items-center
                                    justify-between gap-2">

                                                        <div class="flex min-w-0 items-baseline gap-1.5">
                                                            <span class="shrink-0 text-xs font-medium text-muted">
                                                                Factura
                                                            </span>

                                                            <span
                                                                class="min-w-0 break-all text-sm font-semibold
                                             tabular-nums text-ink">
                                                                {{ $invoiceNumber }}
                                                            </span>
                                                        </div>

                                                        {{-- Indicador de origen --}}
                                                        <span id="{{ $inputId }}-status" role="status"
                                                            class="shrink-0">
                                                            @if ($isCatalog && !$hasError)
                                                                <span
                                                                    class="inline-flex items-center gap-1.5 rounded-full
                                                 bg-emerald-50 px-2 py-0.5 text-xs
                                                 font-medium text-emerald-700">

                                                                    <span
                                                                        class="h-1.5 w-1.5 rounded-full bg-emerald-500"
                                                                        aria-hidden="true"></span>

                                                                    En ERP
                                                                </span>
                                                            @elseif ($isManual && !$hasError)
                                                                <span title="Se guardará como nota escrita"
                                                                    class="inline-flex items-center gap-1 rounded-full
                                               bg-amber-50 px-2 py-0.5 text-xs
                                               font-medium text-amber-700">
                                                                    <svg class="h-3 w-3" fill="none"
                                                                        viewBox="0 0 24 24" stroke="currentColor"
                                                                        stroke-width="2" aria-hidden="true">
                                                                        <path stroke-linecap="round"
                                                                            stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875
                                                   1.875 0 112.652 2.652L10.582
                                                   16.07a4.5 4.5 0 01-1.897
                                                   1.13L6 18l.8-2.685a4.5 4.5 0
                                                   011.13-1.897l8.932-8.931zm0
                                                   0L19.5 7.125" />
                                                                    </svg>

                                                                    Manual
                                                                </span>
                                                            @endif
                                                        </span>

                                                    </div>

                                                    {{-- Campo de entrada --}}
                                                    <div @class([
                                                        'flex min-w-0 flex-[1_1_14rem] items-center rounded-lg',
                                                        'border bg-surface transition focus-within:ring-2',
                                                        'border-line focus-within:border-brand-500 focus-within:ring-brand-100' => !$hasError,
                                                        'border-rose-400 focus-within:border-rose-500 focus-within:ring-rose-100' => $hasError,
                                                    ])>

                                                        <label for="{{ $inputId }}"
                                                            class="flex shrink-0 cursor-text items-center self-stretch
                                       border-r border-line px-3 text-xs font-medium text-muted">
                                                            N.º nota

                                                            <span class="sr-only">
                                                                de entrega para la factura {{ $invoiceNumber }}
                                                            </span>
                                                        </label>

                                                        <input id="{{ $inputId }}" type="text"
                                                            inputmode="numeric" maxlength="32" autocomplete="off"
                                                            placeholder="Ej. 00100"
                                                            wire:model.live.debounce.300ms="{{ $field }}"
                                                            @required($tenantRequiresNote)
                                                            aria-invalid="{{ $hasError ? 'true' : 'false' }}"
                                                            aria-describedby="{{ $inputId }}-{{ $hasError ? 'error' : 'status' }}"
                                                            class="h-11 min-w-0 flex-1 rounded-r-lg border-0
                                       bg-transparent px-3 py-0 text-base font-medium
                                       tabular-nums text-ink placeholder:font-normal
                                       placeholder:text-muted focus:outline-none
                                       focus:ring-0 md:h-10 md:text-sm">

                                                    </div>

                                                </div>

                                                {{-- Error de validación --}}
                                                @error($field)
                                                    <p id="{{ $inputId }}-error" role="alert"
                                                        class="mt-1.5 text-xs font-medium text-rose-600">
                                                        {{ $message }}
                                                    </p>
                                                @enderror

                                                {{-- Sugerencias del ERP --}}
                                                @if (filled($suggestions))
                                                    <ul aria-label="Notas sugeridas para la factura {{ $invoiceNumber }}"
                                                        class="mt-2 max-h-52 divide-y divide-line overflow-y-auto
                                   overscroll-contain rounded-lg border border-line bg-surface">

                                                        @foreach ($suggestions as $suggestion)
                                                            @php
                                                                $noteNumber = (string) $suggestion['number'];
                                                            @endphp

                                                            <li
                                                                wire:key="dn-suggestion-{{ $id }}-{{ $noteNumber }}">

                                                                <button type="button"
                                                                    wire:click="pickDeliveryNoteSuggestion(@js($id), @js($noteNumber))"
                                                                    class="group block w-full px-3 py-2.5 text-left
                                               transition-colors hover:bg-brand-50
                                               focus-visible:bg-brand-50
                                               focus-visible:outline-none
                                               focus-visible:ring-2
                                               focus-visible:ring-inset
                                               focus-visible:ring-brand-500">

                                                                    {{-- Número y vinculación --}}
                                                                    <span
                                                                        class="flex items-center justify-between gap-2">

                                                                        <span
                                                                            class="min-w-0 break-all text-sm font-semibold
                                                         tabular-nums text-ink
                                                         group-hover:text-brand-800">

                                                                            {{ $noteNumber }}

                                                                        </span>

                                                                        @if ($suggestion['linked'])
                                                                            <span
                                                                                class="inline-flex shrink-0 items-center
                                                             gap-1 rounded-full bg-brand-100
                                                             px-2 py-0.5 text-[11px]
                                                             font-semibold text-brand-800">

                                                                                <svg class="h-3 w-3" fill="none"
                                                                                    viewBox="0 0 24 24"
                                                                                    stroke="currentColor"
                                                                                    stroke-width="2.5"
                                                                                    aria-hidden="true">
                                                                                    <path stroke-linecap="round"
                                                                                        stroke-linejoin="round"
                                                                                        d="M5 13l4 4L19 7" />
                                                                                </svg>

                                                                                Vinculada

                                                                                <span class="sr-only">
                                                                                    a esta factura
                                                                                </span>
                                                                            </span>
                                                                        @endif

                                                                    </span>

                                                                    {{-- Cliente y fecha --}}
                                                                    <span
                                                                        class="mt-0.5 flex items-baseline
                                                     justify-between gap-2 text-xs text-muted">

                                                                        <span class="min-w-0 flex-1 break-words">
                                                                            {{ $suggestion['customer_name'] }}
                                                                        </span>

                                                                        @if (!empty($suggestion['doc_date']))
                                                                            <span class="shrink-0 tabular-nums">
                                                                                {{ $suggestion['doc_date'] }}
                                                                            </span>
                                                                        @endif

                                                                    </span>

                                                                </button>

                                                            </li>
                                                        @endforeach

                                                    </ul>
                                                @endif

                                            </div>
                                        @endforeach

                                    </div>

                                    {{-- Información compartida, sin repetirla en cada factura --}}
                                    @if (collect($deliveryNoteSources ?? [])->contains('manual'))
                                        <p class="mt-2.5 flex items-start gap-1.5 text-xs text-muted">

                                            <svg class="mt-0.5 h-3.5 w-3.5 shrink-0" fill="none"
                                                viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"
                                                aria-hidden="true">
                                                <circle cx="12" cy="12" r="9" />
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    d="M12 11v5m0-8h.01" />
                                            </svg>

                                            <span>
                                                Las notas marcadas como
                                                <strong class="font-medium text-amber-700">Manual</strong>
                                                se guardarán como texto.
                                            </span>

                                        </p>
                                    @endif

                                </fieldset>
                            @endif
                        </fieldset>
                    @else
                        <fieldset class="border-t border-line pt-5 sm:pt-6">
                            <legend class="sr-only">Notas de remisión</legend>
                            <p class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted"
                                aria-hidden="true">
                                Notas de remisión
                            </p>

                            @php
                                $tenantRequiresNote =
                                    $selectedInvoices->first()?->tenant?->requires_delivery_note ?? false;
                            @endphp

                            @foreach ($selectionGroups as $group)
                                <div class="mb-4">
                                    <p class="font-medium text-ink mb-2">
                                        {{ $group['customer']?->name }}
                                        <span
                                            class="ml-1 font-mono text-[11px] font-normal text-muted">{{ $group['customer']?->cardcode }}</span>
                                    </p>
                                    @foreach ($group['invoices'] as $noteInvoice)
                                        <div class="mb-3 ml-4">
                                            <label for="delivery-note-{{ $noteInvoice->id }}" class="label">
                                                NR de Fact -> {{ $noteInvoice->displayNumber() }}
                                                @if ($tenantRequiresNote)
                                                    <span class="text-rose-600 ml-1" aria-hidden="true">*</span>
                                                @endif
                                            </label>
                                            <input id="delivery-note-{{ $noteInvoice->id }}" type="text"
                                                maxlength="32" inputmode="numeric"
                                                wire:model.live.debounce.300ms="deliveryNotes.{{ $noteInvoice->id }}"
                                                placeholder="Ej. 00100"
                                                @if ($tenantRequiresNote) required @endif class="input">
                                            @error("deliveryNotes.{{ $noteInvoice->id }}")
                                                <p class="field-error mt-1.5">{{ $message }}</p>
                                            @enderror
                                            @if (!empty($deliveryNoteSuggestions[$noteInvoice->id] ?? []))
                                                <ul
                                                    class="mt-2 divide-y divide-line overflow-hidden rounded-xl border border-line bg-surface">
                                                    @foreach ($deliveryNoteSuggestions[$noteInvoice->id] as $suggestion)
                                                        <li
                                                            wire:key="dn-suggestion-{{ $noteInvoice->id }}-{{ $suggestion['number'] }}">
                                                            <button type="button"
                                                                wire:click="pickDeliveryNoteSuggestion('{{ $noteInvoice->id }}', '{{ $suggestion['number'] }}')"
                                                                class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-xs transition hover:bg-brand-50">
                                                                <span><span
                                                                        class="font-semibold text-ink">{{ $suggestion['number'] }}</span>
                                                                    <span
                                                                        class="text-muted">{{ $suggestion['customer_name'] }}
                                                                        {{ $suggestion['doc_date'] ? '· ' . $suggestion['doc_date'] : '' }}</span></span>
                                                                @if ($suggestion['linked'])
                                                                    <span
                                                                        class="shrink-0 rounded-full bg-brand-100 px-1.5 py-px text-[10px] font-semibold text-brand-800">Vinculada
                                                                        a esta factura</span>
                                                                @endif
                                                            </button>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                            @if (($deliveryNoteSources[$noteInvoice->id] ?? '') === 'catalog')
                                                <p class="mt-1.5 text-[11px] font-medium text-emerald-700">Encontrada
                                                    en ERP</p>
                                            @elseif (($deliveryNoteSources[$noteInvoice->id] ?? '') === 'manual' && ($deliveryNotes[$noteInvoice->id] ?? '') !== '')
                                                <p class="mt-1.5 text-[11px] text-muted">Manual: se guardará como nota
                                                    escrita.</p>
                                            @endif
                                            @if ($tenantRequiresNote)
                                                <p class="mt-1 text-[11px] text-muted">Obligatorio para esta empresa.
                                                </p>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        </fieldset>
                    @endif

                    {{-- Respaldo --}}
                    <fieldset class="border-t border-line pt-5 sm:pt-6" x-data="{
                        dragging: false,
                        uploading: false,
                        uploaded: false,
                        failed: false,
                        progress: 0,
                        fileName: '',
                        fileSize: '',

                        setFile(file) {
                            if (!file) return;

                            this.fileName = file.name;
                            this.fileSize = (file.size / 1024 / 1024).toFixed(2) + ' MB';
                            this.uploading = false;
                            this.uploaded = false;
                            this.failed = false;
                            this.progress = 0;
                        },
                    }"
                        x-on:livewire-upload-start="
        uploading = true;
        uploaded = false;
        failed = false;
        progress = 0;
    "
                        x-on:livewire-upload-progress="progress = $event.detail.progress"
                        x-on:livewire-upload-finish="
        uploading = false;
        uploaded = true;
        progress = 100;
    "
                        x-on:livewire-upload-error="
        uploading = false;
        failed = true;
    "
                        x-on:livewire-upload-cancel="
        uploading = false;
        progress = 0;
    ">
                        <legend class="sr-only">Respaldo</legend>

                        <div class="mb-3.5 flex items-center justify-between gap-2 sm:mb-4">
                            <p class="text-xs font-semibold uppercase tracking-wider text-muted" aria-hidden="true">
                                Respaldo
                            </p>
                            <span class="text-xs text-muted">Opcional</span>
                        </div>

                        <div class="grid gap-4 sm:gap-5">
                            @if (!$isMultipleCustomers)
                                <div>
                                    <label for="collection-proof" class="label">
                                        Comprobante
                                        <span class="font-normal text-muted">(opcional)</span>
                                    </label>

                                    <label for="collection-proof" :aria-busy="uploading"
                                        x-on:dragover.prevent="if (! uploading) dragging = true"
                                        x-on:dragleave.prevent="dragging = false"
                                        x-on:drop.prevent="
                        dragging = false;

                        if (! uploading && $event.dataTransfer.files.length) {
                            $refs.proof.files = $event.dataTransfer.files;
                            $refs.proof.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    "
                                        :class="{
                                            'border-brand-400 bg-brand-50/70 ring-4 ring-brand-500/10': dragging,
                                            'border-brand-300 bg-brand-50/40': uploading && !dragging,
                                            'border-emerald-300 bg-emerald-50/40': uploaded && !uploading,
                                            'border-rose-300 bg-rose-50/40': failed && !uploading,
                                            'border-line bg-canvas active:bg-brand-50/50 hover:border-brand-300 hover:bg-brand-50/30':
                                                !dragging && !uploading && !uploaded && !failed
                                        }"
                                        class="group mt-2 block cursor-pointer rounded-xl border border-dashed p-3.5 transition duration-200 active:scale-[0.99] sm:rounded-2xl sm:p-5 sm:active:scale-100">
                                        <input x-ref="proof" id="collection-proof" type="file"
                                            wire:model="proof" accept=".jpg,.jpeg,.png,.webp,.pdf" class="sr-only"
                                            x-on:change="setFile($event.target.files[0])" :disabled="uploading">

                                        {{-- En móvil: apilado limpio o alineado arriba; en sm+: fila centrada --}}
                                        <div
                                            class="pointer-events-none flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
                                            {{-- Fila superior en móvil: Ícono + Badge de estado --}}
                                            <div class="flex items-center justify-between gap-3 sm:contents">
                                                {{-- Icono de estado --}}
                                                <span
                                                    :class="{
                                                        'border-brand-200 bg-brand-100 text-brand-700': uploading,
                                                        'border-emerald-200 bg-emerald-100 text-emerald-700': uploaded &&
                                                            !uploading,
                                                        'border-rose-200 bg-rose-100 text-rose-700': failed && !
                                                            uploading,
                                                        'border-line bg-surface text-muted group-hover:border-brand-200 group-hover:text-brand-700':
                                                            !uploading && !uploaded && !failed
                                                    }"
                                                    class="flex size-10 shrink-0 items-center justify-center rounded-xl border transition-colors sm:size-12">
                                                    {{-- Reposo --}}
                                                    <svg x-show="! uploading && ! uploaded && ! failed" class="size-5"
                                                        fill="none" stroke="currentColor" stroke-width="1.7"
                                                        stroke-linecap="round" stroke-linejoin="round"
                                                        viewBox="0 0 24 24" aria-hidden="true">
                                                        <path d="M12 16V4m0 0L8 8m4-4 4 4" />
                                                        <path d="M20 15v4a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-4" />
                                                    </svg>

                                                    {{-- Procesando --}}
                                                    <svg x-show="uploading" x-cloak
                                                        class="size-5 motion-safe:animate-spin" fill="none"
                                                        viewBox="0 0 24 24" aria-hidden="true">
                                                        <circle cx="12" cy="12" r="9"
                                                            stroke="currentColor" stroke-opacity=".25"
                                                            stroke-width="2.5" />
                                                        <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor"
                                                            stroke-width="2.5" stroke-linecap="round" />
                                                    </svg>

                                                    {{-- Completado --}}
                                                    <svg x-show="uploaded && ! uploading" x-cloak class="size-5"
                                                        fill="none" stroke="currentColor" stroke-width="2"
                                                        stroke-linecap="round" stroke-linejoin="round"
                                                        viewBox="0 0 24 24" aria-hidden="true">
                                                        <path d="m5 12 4 4L19 6" />
                                                    </svg>

                                                    {{-- Error --}}
                                                    <svg x-show="failed && ! uploading" x-cloak class="size-5"
                                                        fill="none" stroke="currentColor" stroke-width="1.8"
                                                        stroke-linecap="round" stroke-linejoin="round"
                                                        viewBox="0 0 24 24" aria-hidden="true">
                                                        <path d="M12 9v4m0 4h.01" />
                                                        <path
                                                            d="M10.3 3.7 2.6 17a2 2 0 0 0 1.7 3h15.4a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0Z" />
                                                    </svg>
                                                </span>

                                                {{-- Badge visible arriba en móvil, y al final en sm+ --}}
                                                <div class="sm:order-last sm:shrink-0">
                                                    <span x-show="! uploading && ! uploaded && ! failed"
                                                        class="inline-flex rounded-full border border-line bg-surface px-3 py-1 text-xs font-semibold text-ink-soft transition group-hover:border-brand-200 group-hover:text-brand-700 sm:px-2.5 sm:text-[11px]">
                                                        Examinar
                                                    </span>

                                                    <span x-show="uploading" x-cloak
                                                        class="text-xs font-semibold tabular-nums text-brand-700"
                                                        x-text="progress + '%'"></span>

                                                    <span x-show="uploaded && ! uploading" x-cloak
                                                        class="inline-flex rounded-full bg-emerald-100 px-2.5 py-1 text-[11px] font-semibold text-emerald-700">
                                                        Listo
                                                    </span>
                                                </div>
                                            </div>

                                            {{-- Texto --}}
                                            <span class="min-w-0 flex-1">
                                                <span class="block text-sm font-semibold leading-snug text-ink"
                                                    aria-live="polite"
                                                    x-text="
                                    uploading
                                        ? 'Subiendo comprobante…'
                                        : uploaded
                                            ? 'Comprobante cargado'
                                            : failed
                                                ? 'No se pudo subir el archivo'
                                                : 'Sube tu comprobante'
                                "></span>

                                                <span class="mt-0.5 block text-xs leading-relaxed text-muted"
                                                    :class="{ 'truncate': fileName }"
                                                    x-text="
                                    fileName
                                        ? fileName
                                        : 'Toca para seleccionar o arrastra tu archivo aquí'
                                "></span>

                                                <span
                                                    class="mt-1.5 flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-[11px] text-muted">
                                                    <template x-if="fileName">
                                                        <span class="font-medium text-ink-soft"
                                                            x-text="fileSize + ' ·'"></span>
                                                    </template>
                                                    <span>JPG, PNG, WEBP o PDF</span>
                                                    <span aria-hidden="true">·</span>
                                                    <span>máx. 5 MB</span>
                                                </span>
                                            </span>
                                        </div>
                                    </label>

                                    {{-- Progreso real de Livewire --}}
                                    <div x-show="uploading || uploaded" x-cloak class="mt-3" aria-live="polite">
                                        <div class="h-1.5 overflow-hidden rounded-full bg-line/70" role="progressbar"
                                            aria-label="Progreso de carga del comprobante" aria-valuemin="0"
                                            aria-valuemax="100" :aria-valuenow="progress">
                                            <div class="h-full rounded-full transition-[width] duration-200 ease-out"
                                                :class="uploaded ? 'bg-emerald-500' : 'bg-brand-500'"
                                                :style="`width: ${progress}%`"></div>
                                        </div>

                                        <p class="mt-1.5 text-xs text-muted"
                                            x-text="
                            uploading
                                ? 'Procesando la carga, espera un momento…'
                                : 'El archivo se adjuntará al guardar el registro.'
                        ">
                                        </p>
                                    </div>

                                    @error('proof')
                                        <p class="field-error" role="alert">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif

                            {{-- Notas --}}
                            <div x-data="{ count: {{ mb_strlen($notes ?? '') }} }">
                                <div class="flex flex-wrap items-baseline justify-between gap-2">
                                    <label for="collection-notes" class="label">
                                        Notas
                                        <span class="font-normal text-muted">(opcional)</span>
                                    </label>

                                    <span class="text-[11px] tabular-nums text-muted">
                                        <span x-text="count"></span>/1000
                                    </span>
                                </div>

                                <textarea id="collection-notes" rows="3" maxlength="1000" wire:model="notes"
                                    x-on:input="count = $event.target.value.length"
                                    class="input mt-2 min-h-24 w-full resize-y text-base leading-6 sm:min-h-28 sm:text-sm"
                                    placeholder="Agrega información útil para el equipo de cobranzas…"></textarea>

                                <p class="mt-1.5 text-xs leading-relaxed text-muted">
                                    Puedes incluir referencias, acuerdos o detalles del pago.
                                </p>

                                @error('notes')
                                    <p class="field-error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    </fieldset>

                    {{-- Confirmación --}}
                    <div class="space-y-3">
                        @if ($hasDuplicateWarning)
                            <div>
                                <label for="collection-duplicate-confirmed"
                                    class="flex cursor-pointer items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 transition has-[:checked]:border-amber-400 has-[:checked]:bg-amber-100/60">
                                    <input id="collection-duplicate-confirmed" type="checkbox"
                                        wire:model="duplicateConfirmed"
                                        class="mt-0.5 size-4 shrink-0 rounded border-amber-300 text-amber-700 focus:ring-amber-500">
                                    <span>Entiendo que podría tratarse de un cobro duplicado y aun así quiero
                                        registrarlo.</span>
                                </label>
                                @error('duplicateConfirmed')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif

                        <div>
                            <label for="collection-confirmed"
                                class="flex cursor-pointer items-start gap-3 rounded-xl border border-line bg-canvas p-4 text-sm text-ink transition has-[:checked]:border-brand-300 has-[:checked]:bg-brand-50/50">
                                <input id="collection-confirmed" type="checkbox" wire:model="confirmed"
                                    class="mt-0.5 size-4 shrink-0 rounded border-line text-brand-700 focus:ring-brand-500">
                                <span>Confirmo que los datos del cobro son correctos y que adjunté el comprobante cuando
                                    correspondía.</span>
                            </label>
                            @error('confirmed')
                                <p class="field-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </div>

                {{-- Acciones: fijas en móvil, estáticas en desktop --}}
                <div
                    class="sticky bottom-0 z-10 flex flex-col-reverse gap-2 rounded-b-[inherit] border-t border-line bg-surface/95 px-4 py-3 backdrop-blur sm:static sm:flex-row sm:items-center sm:justify-between sm:bg-surface sm:px-6 sm:py-4">
                    <button type="button" wire:click="backToSelection"
                        class="btn btn-outline w-full justify-center sm:w-auto">
                        Volver a la selección
                    </button>

                    <button type="submit" wire:loading.attr="disabled" wire:target="save,proof,payments"
                        class="btn btn-dark w-full justify-center disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                        <svg wire:loading wire:target="save" class="size-4 animate-spin" fill="none"
                            viewBox="0 0 24 24" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor"
                                stroke-width="4" />
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                        </svg>
                        <span wire:loading.remove
                            wire:target="save">{{ $isMultipleCustomers ? "Registrar {$customerCount} cobros" : 'Registrar cobro' }}</span>
                        <span wire:loading wire:target="save">Registrando…</span>
                    </button>
                </div>
            </form>
        </section>
    @endif
</div>
