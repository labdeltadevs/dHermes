<?php

use App\Actions\Collection\RegisterFlashCollection;
use App\Actions\Collection\RegisterFlashCollectionWithAlternate;
use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\ErpDeliveryNote;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Queries\DeliveryNoteCatalogQuery;
use App\Support\Collection\CardcodeNormalizer;
use App\Support\Collection\DeliveredBy;
use App\Support\Collection\InvoiceNumberList;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] #[Title('Cobro flash')] class extends Component {
    use WithFileUploads;

    public string $amount = '';

    /** @var string UUID generated per page load, used for idempotent submissions. */
    public string $idempotencyKey = '';

    public string $flashInvoiceNumber = '';

    public string $flashCardcode = '';

    public string $flashCustomerName = '';

    public string $paymentMethod = PaymentMethod::Cash->value;

    public ?string $deliveredById = null;

    public string $collectedOn = '';

    public string $notes = '';

    public string $voucherCode = '';

    public string $deliveryNoteNumber = '';

    /** @var list<array{number: string, customer_name: string, cardcode: string, doc_date: string|null, linked: bool}> */
    public array $deliveryNoteSuggestions = [];

    public string $deliveryNoteSource = '';

    public ?TemporaryUploadedFile $proof = null;

    /**
     * Cobro alterno: un segundo cobro flash independiente con otro método
     * de pago, vinculado al principal por mixed_group_id.
     */
    public bool $withAlternate = false;

    public string $alternatePaymentMethod = '';

    public string $alternateAmount = '';

    public string $alternateVoucherCode = '';

    public ?TemporaryUploadedFile $alternateProof = null;

    public bool $confirmed = false;

    /** @var list<array{cardcode: string, name: string}> */
    public array $customerMatches = [];

    /** @var list<array{cardcode: string, name: string}> */
    public array $selectedCustomers = [];

    public ?string $matchedCustomerName = null;

    public function mount(): void
    {
        $this->idempotencyKey = bin2hex(random_bytes(32));

        Gate::authorize('createFlash', CollectionEvent::class);

        $this->collectedOn = now()->toDateString();
    }

    public function getNormalizedCardcodeProperty(): string
    {
        return CardcodeNormalizer::normalize($this->flashCardcode);
    }

    public function getCardcodePayloadProperty(): string
    {
        $codes = array_column($this->selectedCustomers, 'cardcode');

        if ($codes !== []) {
            return CardcodeNormalizer::join($codes);
        }

        return CardcodeNormalizer::join(CardcodeNormalizer::normalizeList($this->flashCardcode));
    }

    public function updatedFlashCardcode(): void
    {
        $this->lookupCustomer();
        $this->refreshDeliveryNoteLookup();
    }

    public function updatedDeliveryNoteNumber(): void
    {
        $this->refreshDeliveryNoteLookup();
    }

    public function updatedFlashInvoiceNumber(): void
    {
        $this->validateOnly('flashInvoiceNumber', [
            'flashInvoiceNumber' => ['string', 'max:1000', function ($attribute, $value, $fail) {
                if ($value !== '' && ! InvoiceNumberList::isValid($value)) {
                    $fail(InvoiceNumberList::VALIDATION_MESSAGE);
                }
            }],
        ]);
    }

    private function firstAlternateMethod(string $principalMethod): string
    {
        foreach (PaymentMethod::cases() as $method) {
            if ($method->value !== $principalMethod) {
                return $method->value;
            }
        }

        return '';
    }

    public function updatedWithAlternate(bool $value): void
    {
        if ($value && ($this->alternatePaymentMethod === '' || $this->alternatePaymentMethod === $this->paymentMethod)) {
            $this->alternatePaymentMethod = $this->firstAlternateMethod($this->paymentMethod);
        }
    }

    public function updatedPaymentMethod(string $value): void
    {
        if ($this->withAlternate && $this->alternatePaymentMethod === $value) {
            $this->alternatePaymentMethod = $this->firstAlternateMethod($value);
        }
    }

    public function pickDeliveryNoteSuggestion(string $number): void
    {
        $this->deliveryNoteNumber = $number;
        $this->deliveryNoteSuggestions = [];
        $this->deliveryNoteSource = 'catalog';
    }

    private function refreshDeliveryNoteLookup(): void
    {
        $value = trim($this->deliveryNoteNumber);

        if ($value === '') {
            $this->deliveryNoteSuggestions = [];
            $this->deliveryNoteSource = '';

            return;
        }

        $user = auth()->user();
        $tenantId = $user?->currentTenantId();

        if ($tenantId === null || $tenantId === '') {
            return;
        }

        $catalog = app(DeliveryNoteCatalogQuery::class);
        $customerIds = $this->deliveryNoteCustomerIds((string) $tenantId);

        $this->deliveryNoteSuggestions = $catalog
            ->searchForCustomers((string) $tenantId, $value, $customerIds)
            ->map(fn (ErpDeliveryNote $note): array => [
                'number' => $note->number,
                'customer_name' => $note->customer?->name ?? '',
                'cardcode' => $note->customer?->cardcode ?? '',
                'doc_date' => $note->doc_date?->format('d/m/Y'),
                'linked' => false,
            ])
            ->values()
            ->all();

        $this->deliveryNoteSource = $catalog->findExact((string) $tenantId, $value, $customerIds) !== null ? 'catalog' : 'manual';
    }

    /**
     * @return list<string>
     */
    private function deliveryNoteCustomerIds(string $tenantId): array
    {
        $codes = $this->selectedCustomers !== []
            ? array_map(fn (array $customer): string => CardcodeNormalizer::normalize((string) $customer['cardcode']), $this->selectedCustomers)
            : CardcodeNormalizer::normalizeList($this->flashCardcode);

        $codes = array_values(array_filter($codes, fn (string $code): bool => $code !== ''));

        if ($codes === []) {
            return [];
        }

        return Customer::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->get(['id', 'cardcode'])
            ->filter(fn (Customer $customer): bool => in_array(CardcodeNormalizer::normalize((string) $customer->cardcode), $codes, true))
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
    }

    public function lookupCustomer(): void
    {
        $this->customerMatches = [];
        $this->matchedCustomerName = null;

        $normalized = $this->normalizedCardcode;

        if ($normalized === '') {
            return;
        }

        $selected = array_column($this->selectedCustomers, 'cardcode');

        $exact = $this->customersMatching($normalized, exact: true)->reject(fn(Customer $customer): bool => in_array((string) $customer->cardcode, $selected, true));

        if ($exact->count() === 1) {
            $customer = $exact->first();

            $this->addSelectedCustomer((string) $customer->cardcode, (string) $customer->name);
            $this->flashCardcode = '';

            return;
        }

        $candidates = $exact->isNotEmpty() ? $exact : $this->customersMatching($normalized, exact: false);

        $this->customerMatches = $candidates
            ->reject(fn(Customer $customer): bool => in_array((string) $customer->cardcode, $selected, true))
            ->take(5)
            ->map(
                fn(Customer $customer): array => [
                    'cardcode' => (string) $customer->cardcode,
                    'name' => (string) $customer->name,
                ],
            )
            ->values()
            ->all();
    }

    public function selectMatch(string $cardcode): void
    {
        $match = collect($this->customerMatches)->firstWhere('cardcode', $cardcode);

        if (!is_array($match)) {
            return;
        }

        $this->addSelectedCustomer((string) $match['cardcode'], (string) $match['name']);
        $this->flashCardcode = '';
        $this->customerMatches = [];
    }

    public function addTypedCode(): void
    {
        $codes = CardcodeNormalizer::normalizeList($this->flashCardcode);

        foreach ($codes as $cardcode) {
            $this->addSelectedCustomer($cardcode, '');
        }

        if ($codes !== []) {
            $this->flashCardcode = '';
            $this->customerMatches = [];
        }
    }

    public function removeSelected(string $cardcode): void
    {
        $this->selectedCustomers = array_values(array_filter($this->selectedCustomers, fn(array $customer): bool => $customer['cardcode'] !== $cardcode));

        $this->syncCustomerName();
        $this->matchedCustomerName = null;
        $this->customerMatches = [];
        $this->refreshDeliveryNoteLookup();
    }

    private function addSelectedCustomer(string $cardcode, string $name): void
    {
        $cardcode = CardcodeNormalizer::normalize($cardcode);

        if ($cardcode === '') {
            return;
        }

        foreach ($this->selectedCustomers as $index => $customer) {
            if ($customer['cardcode'] !== $cardcode) {
                continue;
            }

            if ($name !== '' && $customer['name'] === '') {
                $this->selectedCustomers[$index]['name'] = $name;
                $this->syncCustomerName();
            }

            $this->matchedCustomerName = $name !== '' ? $name : $this->matchedCustomerName;

            return;
        }

        $this->selectedCustomers[] = [
            'cardcode' => $cardcode,
            'name' => $name,
        ];

        $this->matchedCustomerName = $name !== '' ? $name : $this->matchedCustomerName;
        $this->syncCustomerName();
        $this->refreshDeliveryNoteLookup();
    }

    private function syncCustomerName(): void
    {
        $names = array_values(array_filter(array_column($this->selectedCustomers, 'name'), fn(string $name): bool => $name !== ''));

        if ($names !== []) {
            $this->flashCustomerName = implode(', ', $names);
        }
    }

    /**
     * Busca clientes del tenant comparando el CardCode normalizado.
     *
     * @return Collection<int, Customer>
     */
    private function customersMatching(string $normalized, bool $exact): Collection
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $expression = "REGEXP_REPLACE(UPPER(cardcode), '[^A-Z0-9]', '', 'g')";

            return Customer::query()
                ->when($exact, fn($query) => $query->whereRaw("{$expression} = ?", [$normalized]), fn($query) => $query->whereRaw("{$expression} LIKE ? OR ? LIKE '%' || {$expression} || '%'", ["%{$normalized}%", $normalized]))
                ->orderBy('name')
                ->limit(5)
                ->get(['id', 'cardcode', 'name']);
        }

        return Customer::query()
            ->orderBy('name')
            ->get(['id', 'cardcode', 'name'])
            ->filter(function (Customer $customer) use ($normalized, $exact): bool {
                $cardcode = CardcodeNormalizer::normalize((string) $customer->cardcode);

                return $exact ? $cardcode === $normalized : str_contains($cardcode, $normalized) || str_contains($normalized, $cardcode);
            })
            ->values();
    }

    public function save(): void
    {
        $paymentMethod = PaymentMethod::from($this->paymentMethod);

        $cardcodes = $this->selectedCustomers !== [] ? array_column($this->selectedCustomers, 'cardcode') : CardcodeNormalizer::normalizeList($this->flashCardcode);

        $this->flashCardcode = CardcodeNormalizer::join($cardcodes);

        $rules = [
            'amount' => ['required', 'numeric', 'gt:0'],
            'flashInvoiceNumber' => ['required', 'string', 'max:1000', function ($attribute, $value, $fail) {
                if (! InvoiceNumberList::isValid($value)) {
                    $fail(InvoiceNumberList::VALIDATION_MESSAGE);
                }
            }],
            'flashCardcode' => ['required', 'string', 'max:1000'],
            'flashCustomerName' => ['required', 'string', 'max:1000'],
            'voucherCode' => ['nullable', 'string', 'max:64', Rule::requiredIf($paymentMethod !== PaymentMethod::Cash && $paymentMethod !== PaymentMethod::Qr)],
            'collectedOn' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'deliveryNoteNumber' => ['nullable', 'regex:/^\d{1,32}$/'],
            'confirmed' => ['accepted'],
        ];

        $messages = [
            'amount.required' => 'Ingresa el monto del cobro.',
            'amount.gt' => 'El monto debe ser mayor a cero.',
            'flashInvoiceNumber.required' => 'Ingresa el número de factura.',
            'flashCardcode.required' => 'Ingresa el código del cliente.',
            'flashCustomerName.required' => 'Ingresa el nombre del cliente.',
            'voucherCode.required' => 'El código de voucher es obligatorio para este método de pago.',
            'collectedOn.before_or_equal' => 'La fecha de cobro no puede ser posterior a hoy.',
            'confirmed.accepted' => 'Debes confirmar que la información es verdadera antes de registrar el cobro.',
            'deliveryNoteNumber.regex' => 'La nota de remisión solo admite dígitos (1-32).',
        ];

        if ($this->withAlternate) {
            $alternateMethod = PaymentMethod::tryFrom($this->alternatePaymentMethod);

            $rules['alternatePaymentMethod'] = ['required', Rule::enum(PaymentMethod::class), Rule::notIn([$this->paymentMethod])];
            $rules['alternateAmount'] = ['required', 'numeric', 'gt:0'];
            $rules['alternateVoucherCode'] = ['nullable', 'string', 'max:64', Rule::requiredIf($alternateMethod !== null && $alternateMethod !== PaymentMethod::Cash && $alternateMethod !== PaymentMethod::Qr)];
            $rules['alternateProof'] = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'];

            $messages['alternatePaymentMethod.required'] = 'Selecciona el método de pago alterno.';
            $messages['alternatePaymentMethod.not_in'] = 'El método alterno debe ser distinto al método principal.';
            $messages['alternateAmount.required'] = 'Ingresa el monto del cobro alterno.';
            $messages['alternateAmount.gt'] = 'El monto del cobro alterno debe ser mayor a cero.';
            $messages['alternateVoucherCode.required'] = 'El código de voucher alterno es obligatorio para este método de pago.';
        }

        $this->validate($rules, $messages);

        try {
            if ($this->withAlternate) {
                $principalVoucher = trim($this->voucherCode);
                $alternateVoucher = trim($this->alternateVoucherCode);

                if ($principalVoucher !== '' && $alternateVoucher !== '' && $principalVoucher === $alternateVoucher) {
                    $this->addError('alternateVoucherCode', 'El voucher alterno no puede repetirse respecto al voucher principal.');
                }

                if ($this->getErrorBag()->isNotEmpty()) {
                    return;
                }

                $user = auth()->user();

                abort_if($user === null, 403);

                $tenant = Tenant::query()->whereKey($user->currentTenantId())->firstOrFail();
                if ($tenant->requires_delivery_note && $this->deliveryNoteNumber === '') {
                    $this->addError('deliveryNoteNumber', 'La nota de remisión es obligatoria para esta empresa.');
                    return;
                }

                $alternateMethod = PaymentMethod::tryFrom($this->alternatePaymentMethod);
                $alternateRequiresVoucher = $alternateMethod !== null && $alternateMethod !== PaymentMethod::Cash && $alternateMethod !== PaymentMethod::Qr;
                $alternateVoucher = trim($this->alternateVoucherCode);

                app(RegisterFlashCollectionWithAlternate::class)->handle(
                    $user,
                    [
                        'flash_invoice_number' => $this->flashInvoiceNumber,
                        'flash_cardcode' => $this->flashCardcode,
                        'flash_customer_name' => $this->flashCustomerName,
                        'collected_on' => $this->collectedOn,
                        'delivered_by_user_id' => $this->deliveredById,
                        'notes' => $this->notes === '' ? null : $this->notes,
                        'delivery_note_number' => $this->deliveryNoteNumber === '' ? null : $this->deliveryNoteNumber,
                        'idempotency_key' => $this->idempotencyKey,
                    ],
                    [
                        'amount' => $this->amount,
                        'payment_method' => $this->paymentMethod,
                        'voucher_code' => $this->voucherCode === '' ? null : $this->voucherCode,
                        'proof' => $this->proof,
                        'idempotency_key' => $this->idempotencyKey,
                    ],
                    [
                        'amount' => $this->alternateAmount,
                        'payment_method' => $this->alternatePaymentMethod,
                        'voucher_code' => $alternateRequiresVoucher && $alternateVoucher !== '' ? $alternateVoucher : null,
                        'proof' => $this->alternateProof,
                        'idempotency_key' => $this->idempotencyKey,
                    ],
                );

                session()->flash('status', '2 cobros flash registrados correctamente.');
                $this->redirectRoute('collections.index');

                return;
            }

            $user = auth()->user();

            abort_if($user === null, 403);

            $tenant = Tenant::query()->whereKey($user->currentTenantId())->firstOrFail();
            if ($tenant->requires_delivery_note && $this->deliveryNoteNumber === '') {
                $this->addError('deliveryNoteNumber', 'La nota de remisión es obligatoria para esta empresa.');
                return;
            }

            app(RegisterFlashCollection::class)->handle($user, [
                'amount' => $this->amount,
                'flash_invoice_number' => $this->flashInvoiceNumber,
                'flash_cardcode' => $this->flashCardcode,
                'flash_customer_name' => $this->flashCustomerName,
                'payment_method' => $this->paymentMethod,
                'delivered_by_user_id' => $this->deliveredById,
                'collected_on' => $this->collectedOn,
                'notes' => $this->notes === '' ? null : $this->notes,
                'voucher_code' => $this->voucherCode === '' ? null : $this->voucherCode,
                'proof' => $this->proof,
                'delivery_note_number' => $this->deliveryNoteNumber === '' ? null : $this->deliveryNoteNumber,
                'idempotency_key' => $this->idempotencyKey,
            ]);

            session()->flash('status', 'Cobro flash registrado correctamente.');
            $this->redirectRoute('collections.index');
        } catch (ValidationException $e) {
            // Manejo de excepción de idempotencia duplicada
            if (isset($e->errors()['idempotency_duplicate'])) {
                session()->flash('status', $e->errors()['idempotency_duplicate'][0]);
                $this->redirectRoute('collections.index');
                return;
            }

            // Mapear errores de las acciones (snake_case) a propiedades del formulario (camelCase)
            $fieldMap = [
                'flash_invoice_number' => 'flashInvoiceNumber',
                'flash_cardcode' => 'flashCardcode',
                'flash_customer_name' => 'flashCustomerName',
                'collected_on' => 'collectedOn',
                'delivery_note_number' => 'deliveryNoteNumber',
                'alternate_payment_method' => 'alternatePaymentMethod',
                'alternate_voucher_code' => 'alternateVoucherCode',
                'voucher_code' => 'voucherCode',
            ];

            foreach ($fieldMap as $actionField => $formField) {
                if (isset($e->errors()[$actionField])) {
                    foreach ($e->errors()[$actionField] as $message) {
                        $this->addError($formField, $message);
                    }
                }
            }

            // Re-lanzar si quedan errores no mapeados
            if ($this->getErrorBag()->isEmpty()) {
                throw $e;
            }
        }
    }

    public function render()
    {
        $tenant = Tenant::query()->find(app(CurrentTenant::class)->requireId());
        $user = auth()->user();

        $alternateMethod = PaymentMethod::tryFrom($this->alternatePaymentMethod);
        $alternateRequiresVoucher = $alternateMethod !== null && $alternateMethod !== PaymentMethod::Cash && $alternateMethod !== PaymentMethod::Qr;
        $moneyString = fn(mixed $value): string => is_numeric($value) ? bcadd(number_format((float) $value, 6, '.', ''), '0', 6) : '0.000000';

        return $this->view()->with([
            'currency' => $tenant?->local_currency ?? '—',
            'alternateRequiresVoucher' => $alternateRequiresVoucher,
            'alternateCollectedTotal' => bcadd($moneyString($this->amount), $moneyString($this->alternateAmount), 6),
            'today' => now()->toDateString(),
            'deliverers' => $user instanceof User
                ? DeliveredBy::candidatesFor($user)
                    ->map(fn (TenantUser $membership): array => [
                        'value' => $membership->user_id,
                        'label' => $membership->user?->name ?? 'Usuario',
                    ])
                    ->values()
                    ->all()
                : [],
        ]);
    }
};
?>

<div class="space-y-6 sm:space-y-8 max-w-4xl mx-auto pb-12">

    {{-- Encabezado de página --}}
    <header class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end sm:gap-4">
        <div class="min-w-0">
            <x-breadcrumb :items="[
                ['label' => 'Inicio', 'url' => route('dashboard')],
                ['label' => 'Cobranzas', 'url' => route('collections.index')],
                ['label' => 'Cobro flash'],
            ]" />

            <div class="mt-2.5 flex items-center gap-2.5">
                <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-brand-500/10 text-brand-600 ring-1 ring-inset ring-brand-500/20 shadow-sm">
                    <svg class="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z" />
                    </svg>
                </span>
                <h1 class="page-title !text-xl sm:!text-2xl text-ink font-bold tracking-tight">Cobro flash</h1>
            </div>

            <p class="mt-1 text-xs sm:text-sm text-muted leading-relaxed">
                Registra un cobro cuya factura aún no está sincronizada en cartera. Ingresará en estado <span
                    class="font-medium text-amber-700">En revisión</span>.
            </p>
        </div>

        <a href="{{ route('collections.index') }}" wire:navigate
            class="btn btn-outline min-h-[42px] justify-self-start sm:justify-self-end w-full sm:w-auto rounded-xl
                   transition-all duration-200 hover:-translate-y-px hover:shadow-md active:translate-y-0 active:scale-[0.98]
                   focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 focus-visible:ring-offset-2">
            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                    d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
            </svg>
            Volver a cobranzas
        </a>
    </header>

    <form wire:submit="save" class="grid gap-5 sm:gap-6">

        {{-- =====================================================================
            1. IMPORTE Y REFERENCIA
        ===================================================================== --}}
        <section
            class="card p-4 sm:p-6 grid gap-5 rounded-2xl border border-line/80 shadow-sm
                   transition-all duration-300 hover:border-line hover:shadow-md">
            <div class="flex items-center gap-2.5 border-b border-line/70 pb-3">
                <span
                    class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-brand-500/10 text-brand-600 ring-1 ring-inset ring-brand-500/20">
                    <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 6v12m-3-2.818.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.725 0-1.45-.22-2.003-.659-1.106-.879-1.106-2.303 0-3.182s2.9-.879 4.006 0l.415.33M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                    </svg>
                </span>
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted">1. Importe y facturas</h2>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                {{-- Monto + Moneda agrupados --}}
                <div class="min-w-0">
                    <label for="flash-amount" class="label">Monto cobrado</label>
                    <div
                        class="relative mt-1.5 flex rounded-xl border border-line/80 bg-surface shadow-sm
                               transition-all duration-200
                               hover:border-brand-300
                               focus-within:border-brand-400 focus-within:ring-4 focus-within:ring-brand-500/15">
                        <span
                            class="inline-flex shrink-0 items-center border-r border-line/70 bg-canvas/70 px-3.5 text-xs font-semibold text-muted select-none">
                            {{ $currency }}
                        </span>
                        <input id="flash-amount" type="number" step="0.01" min="0" inputmode="decimal"
                            wire:model="amount" placeholder="0,00" required
                            class="w-full min-w-0 border-0 bg-transparent px-3.5 py-3 text-lg font-semibold tabular-nums text-ink placeholder:text-muted/40 focus:ring-0 sm:text-xl">
                        {{-- Hidden para mantener accesibilidad técnica si algún test lo consulta --}}
                        <input id="flash-currency" type="hidden" value="{{ $currency }}" readonly>
                    </div>
                    @error('amount')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                    @if ($withAlternate)
                        <p class="mt-1.5 text-[11px] text-muted">Este es el monto del cobro principal; el alterno se
                            indica más abajo.</p>
                    @endif
                </div>

                {{-- Número de factura --}}
                <div class="min-w-0">
                    <label for="flash-invoice-number" class="label">Número de factura(s)</label>
                    <div class="relative mt-1.5">
                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-muted">
                            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                            </svg>
                        </div>
                        <input id="flash-invoice-number" type="text" maxlength="1000" wire:model="flashInvoiceNumber"
                            placeholder="Ej. 00911, 00912" required
                            class="input pl-10 min-h-[46px] rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                    </div>
                    <p class="mt-1.5 text-[11px] text-muted">
                        Si son varias, sepáralas por coma.
                    </p>
                    @error('flashInvoiceNumber')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </section>

        {{-- =====================================================================
            2. CLIENTE ASOCIADO
        ===================================================================== --}}
        <section
            class="card p-4 sm:p-6 grid gap-5 rounded-2xl border border-line/80 shadow-sm
                   transition-all duration-300 hover:border-line hover:shadow-md">
            <div class="flex items-center gap-2.5 border-b border-line/70 pb-3">
                <span
                    class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-brand-500/10 text-brand-600 ring-1 ring-inset ring-brand-500/20">
                    <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" />
                    </svg>
                </span>
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted">2. Cliente asociado</h2>
            </div>

            {{-- Buscador de código --}}
            <div class="grid gap-2">
                <label for="flash-cardcode" class="label">Buscar código de cliente (SAP)</label>
                <div class="grid grid-cols-[minmax(0,1fr)_auto] gap-2">
                    <div class="relative min-w-0">
                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-muted">
                            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                            </svg>
                        </div>
                        <input id="flash-cardcode" type="text" maxlength="32"
                            wire:model.live.debounce.400ms="flashCardcode" placeholder="Código o referencia..."
                            class="input pl-9 min-h-[44px] rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                    </div>

                    <button type="button" wire:click="addTypedCode"
                        class="btn btn-outline min-h-[44px] shrink-0 px-3.5 text-xs font-semibold rounded-xl
                               transition-all duration-200 hover:-translate-y-px hover:shadow-md active:translate-y-0 active:scale-[0.98]
                               focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 focus-visible:ring-offset-2">
                        Agregar
                    </button>
                </div>
                <p class="text-[11px] text-muted">
                    Escribe para ver sugerencias de la cartera o pulsa “Agregar” para forzar un código manual.
                </p>
                @error('flashCardcode')
                    <p class="field-error">{{ $message }}</p>
                @enderror
            </div>

            {{-- Coincidencias encontradas --}}
            @if (count($customerMatches) > 0)
                <div class="overflow-hidden rounded-2xl border border-brand-200/70 bg-brand-50/20 shadow-sm">
                    <div
                        class="flex items-center justify-between border-b border-brand-200/60 bg-brand-50/60 px-3.5 py-2.5">
                        <span class="text-xs font-semibold text-brand-900">Coincidencias encontradas</span>
                        <span class="rounded-full bg-brand-200/70 px-2 py-0.5 text-[11px] font-bold text-brand-800">
                            {{ count($customerMatches) }}
                        </span>
                    </div>

                    <ul class="divide-y divide-brand-100/70 max-h-60 overflow-y-auto">
                        @foreach ($customerMatches as $match)
                            @php
                                $initial = mb_strtoupper(mb_substr($match['name'] !== '' ? $match['name'] : 'C', 0, 1));
                            @endphp
                            <li>
                                <button type="button" wire:click="selectMatch(@js($match['cardcode']))"
                                    class="group grid w-full grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 p-3 text-left
                                           transition-colors duration-150 hover:bg-brand-50/80 active:bg-brand-100/60
                                           focus-visible:outline-none focus-visible:bg-brand-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500/30">
                                    <span
                                        class="flex size-8 shrink-0 items-center justify-center rounded-full bg-brand-100 text-xs font-bold text-brand-800
                                               transition-all duration-200 group-hover:scale-105 group-hover:bg-brand-500 group-hover:text-white">
                                        {{ $initial }}
                                    </span>
                                    <span class="min-w-0">
                                        <span
                                            class="block truncate text-xs sm:text-sm font-semibold text-ink group-hover:text-brand-900">
                                            {{ $match['name'] }}
                                        </span>
                                        <span class="block font-mono text-[11px] text-muted">
                                            {{ $match['cardcode'] }}
                                        </span>
                                    </span>
                                    <span
                                        class="inline-flex items-center gap-1 text-xs font-medium text-brand-700 transition-transform duration-200 group-hover:translate-x-0.5">
                                        Seleccionar
                                        <svg class="size-3.5" fill="none" stroke="currentColor"
                                            viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M12 4.5v15m7.5-7.5h-15" />
                                        </svg>
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- Códigos aplicados (chips) --}}
            @if (count($selectedCustomers) > 0)
                <div class="rounded-xl border border-line/70 bg-canvas/60 p-3.5">
                    <span class="block text-[11px] font-semibold uppercase tracking-wider text-muted mb-2">
                        Códigos aplicados ({{ count($selectedCustomers) }})
                    </span>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($selectedCustomers as $selected)
                            <span wire:key="selected-customer-{{ $selected['cardcode'] }}"
                                class="inline-flex max-w-full items-center gap-2 rounded-xl border border-brand-200/70 bg-surface px-2.5 py-1.5 text-xs shadow-sm
                                       transition-all duration-200 hover:border-brand-300 hover:shadow">
                                <span
                                    class="font-mono font-semibold text-brand-800">{{ $selected['cardcode'] }}</span>
                                @if ($selected['name'] !== '')
                                    <span
                                        class="truncate max-w-[150px] sm:max-w-[200px] text-muted">{{ $selected['name'] }}</span>
                                @endif
                                <button type="button" wire:click="removeSelected(@js($selected['cardcode']))"
                                    class="ml-0.5 inline-flex size-4 shrink-0 items-center justify-center rounded-full text-muted
                                           transition-all duration-150 hover:scale-110 hover:bg-rose-50 hover:text-rose-600 active:scale-90
                                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/40"
                                    aria-label="Quitar {{ $selected['cardcode'] }}">
                                    <svg class="size-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                        aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                                            d="M6 18 18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </span>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Payload oculto para binding/test --}}
            <input id="flash-cardcode-payload" type="hidden" value="{{ $this->cardcodePayload }}" readonly>

            {{-- Razón Social / Nombre del cliente --}}
            <div class="min-w-0">
                <label for="flash-customer-name" class="label">Razón Social / Nombre visible</label>
                <div class="relative mt-1.5">
                    <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-muted">
                        <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" />
                        </svg>
                    </div>
                    <input id="flash-customer-name" type="text" maxlength="1000" wire:model="flashCustomerName"
                        placeholder="Nombre comercial o razón social del cliente" required
                        class="input pl-10 min-h-[46px] rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                </div>
                <p class="mt-1.5 text-[11px] text-muted">
                    Se autocompleta con las selecciones, pero puedes editarlo antes de guardar.
                </p>
                @error('flashCustomerName')
                    <p class="field-error mt-1.5">{{ $message }}</p>
                @enderror
            </div>
        </section>

        {{-- =====================================================================
            3. FORMA DE PAGO Y EVIDENCIA
        ===================================================================== --}}
        <section
            class="card p-4 sm:p-6 grid gap-5 rounded-2xl border border-line/80 shadow-sm
                   transition-all duration-300 hover:border-line hover:shadow-md">
            <div class="flex items-center gap-2.5 border-b border-line/70 pb-3">
                <span
                    class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-brand-500/10 text-brand-600 ring-1 ring-inset ring-brand-500/20">
                    <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                        aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M2.25 6.75A1.5 1.5 0 0 1 3.75 5.25h16.5a1.5 1.5 0 0 1 1.5 1.5v10.5a1.5 1.5 0 0 1-1.5 1.5H3.75a1.5 1.5 0 0 1-1.5-1.5V6.75Zm0 3.75h19.5M6 15h3" />
                    </svg>
                </span>
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted">3. Pago y comprobante</h2>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                {{-- Método de pago --}}
                <div class="min-w-0">
                    <label for="flash-method" class="label">Tipo de pago</label>
                    <div class="relative mt-1.5">
                        <div
                            class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-muted z-10">
                            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M2.25 6.75A1.5 1.5 0 0 1 3.75 5.25h16.5a1.5 1.5 0 0 1 1.5 1.5v10.5a1.5 1.5 0 0 1-1.5 1.5H3.75a1.5 1.5 0 0 1-1.5-1.5V6.75Zm0 3.75h19.5M6 15h3" />
                            </svg>
                        </div>
                        <select id="flash-method" wire:model.live="paymentMethod" required
                            class="select pl-10 min-h-[46px] rounded-xl appearance-none
                                   transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                            @foreach (\App\Enums\PaymentMethod::cases() as $method)
                                <option value="{{ $method->value }}">{{ $method->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    @error('paymentMethod')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Fecha de cobro --}}
                <div class="min-w-0">
                    <label for="flash-collected-on" class="label">Fecha de cobro</label>
                    <div class="relative mt-1.5">
                        <div
                            class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-muted z-10">
                            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" />
                            </svg>
                        </div>
                        <input id="flash-collected-on" type="date" max="{{ $today }}"
                            wire:model="collectedOn" required
                            class="input pl-10 min-h-[46px] rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                    </div>
                    @error('collectedOn')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Entregado por --}}
                <div class="min-w-0">
                    <label for="flash-delivered-by" class="label">Entregado Por</label>
                    <div class="relative mt-1.5">
                        <div
                            class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-muted z-10">
                            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.5 20.25a7.5 7.5 0 0 1 15 0" />
                            </svg>
                        </div>
                        <select id="flash-delivered-by" wire:model="deliveredById"
                            class="select pl-10 min-h-[46px] rounded-xl appearance-none
                                   transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                            <option value="">Ninguno</option>
                            @foreach ($deliverers as $deliverer)
                                <option value="{{ $deliverer['value'] }}">{{ $deliverer['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    @error('delivered_by_user_id')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Nota de remisión --}}
                <div class="min-w-0">
                    <label for="flash-delivery-note" class="label">Nota de remisión</label>
                    <div class="relative mt-1.5">
                        <div
                            class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-muted z-10">
                            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                            </svg>
                        </div>
                        <input id="flash-delivery-note" type="text" maxlength="32" inputmode="numeric"
                            wire:model.live.debounce.300ms="deliveryNoteNumber" placeholder="Ej. 00100"
                            class="input pl-10 min-h-[46px] rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                    </div>
                    @error('deliveryNoteNumber')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                    @if (!empty($deliveryNoteSuggestions))
                        <ul class="mt-2 divide-y divide-line overflow-hidden rounded-xl border border-line bg-surface">
                            @foreach ($deliveryNoteSuggestions as $suggestion)
                                <li wire:key="flash-dn-suggestion-{{ $suggestion['number'] }}">
                                    <button type="button" wire:click="pickDeliveryNoteSuggestion('{{ $suggestion['number'] }}')" class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-xs transition hover:bg-brand-50">
                                        <span><span class="font-semibold text-ink">{{ $suggestion['number'] }}</span> <span class="text-muted">{{ $suggestion['customer_name'] }} {{ $suggestion['doc_date'] ? '· '.$suggestion['doc_date'] : '' }}</span></span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($deliveryNoteSource === 'catalog')
                        <p class="mt-1.5 text-[11px] font-medium text-emerald-700">Encontrada en ERP</p>
                    @elseif ($deliveryNoteSource === 'manual' && $deliveryNoteNumber !== '')
                        <p class="mt-1.5 text-[11px] text-muted">Manual: se guardará como nota escrita.</p>
                    @endif
                    @php
                        $tenantRequiresNote = $tenant?->requires_delivery_note ?? false;
                    @endphp
                    @if ($tenantRequiresNote)
                        <p class="mt-1 text-[11px] text-muted">Obligatorio para esta empresa.</p>
                    @endif
                </div>

                {{-- Número de voucher --}}
                <div class="min-w-0 sm:col-span-2">
                    <label for="flash-voucher" class="label">N° de voucher / referencia de transferencia</label>
                    <div class="relative mt-1.5">
                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-muted">
                            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M5.25 8.25h15m-16.5 7.5h15m-1.8-13.5-3.9 19.5m-2.1-19.5-3.9 19.5" />
                            </svg>
                        </div>
                        <input id="flash-voucher" type="text" maxlength="64" wire:model="voucherCode"
                            placeholder="Obligatorio para depósitos, transferencias o cheques"
                            class="input pl-10 min-h-[46px] rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                    </div>
                    @error('voucherCode')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                    @error('voucher_code')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Archivo del comprobante --}}
                <div class="min-w-0 sm:col-span-2">
                    <label class="label">Fotografía o archivo del comprobante</label>
                    <div
                        class="mt-1.5 group/dropzone relative flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-line/80 bg-canvas/40 p-5 text-center
                               transition-all duration-300
                               hover:border-brand-400/70 hover:bg-brand-50/30 hover:shadow-sm
                               focus-within:border-brand-400 focus-within:ring-4 focus-within:ring-brand-500/10">
                        <span
                            class="flex size-12 items-center justify-center rounded-2xl bg-brand-500/10 text-brand-600 ring-1 ring-inset ring-brand-500/20
                                   transition-all duration-300 group-hover/dropzone:scale-105 group-hover/dropzone:bg-brand-500/15">
                            <svg class="size-6 text-brand-600" fill="none" stroke="currentColor"
                                viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                    d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
                            </svg>
                        </span>
                        <p class="mt-2 text-xs font-semibold text-ink">
                            Selecciona o arrastra una imagen o PDF
                        </p>
                        <p class="mt-0.5 text-[11px] text-muted">
                            JPG, PNG, WEBP o PDF · Máx. 5 MB
                        </p>
                        <input id="flash-proof" type="file" wire:model="proof"
                            accept=".jpg,.jpeg,.png,.webp,.pdf"
                            class="absolute inset-0 size-full cursor-pointer opacity-0 focus-visible:outline-none">
                    </div>

                    {{-- Indicador de subida Livewire --}}
                    <div wire:loading wire:target="proof"
                        class="mt-2 text-xs text-brand-700 flex items-center gap-1.5">
                        <svg class="size-3.5 animate-spin" viewBox="0 0 24 24" fill="none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor"
                                stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                        </svg>
                        Cargando comprobante...
                    </div>

                    @error('proof')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Notas adicionales --}}
                <div class="min-w-0 sm:col-span-2">
                    <label for="flash-notes" class="label">Observaciones internas (opcional)</label>
                    <div class="mt-1.5">
                        <textarea id="flash-notes" rows="3" maxlength="1000" wire:model="notes"
                            placeholder="Detalles relevantes para el aprobador..."
                            class="input py-2.5 rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15"></textarea>
                    </div>
                    @error('notes')
                        <p class="field-error mt-1.5">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            {{-- Cobro alterno --}}
            <div class="border-t border-line/70 pt-5">
                <label for="flash-with-alternate"
                    class="flex cursor-pointer items-start gap-3 rounded-xl border border-line/70 bg-canvas/60 p-4 transition-colors hover:border-brand-200 has-[:checked]:border-brand-300 has-[:checked]:bg-brand-50/60">
                    <input id="flash-with-alternate" type="checkbox" wire:model.live="withAlternate"
                        class="mt-1 size-4 shrink-0 rounded border-line text-brand-600 focus:ring-brand-500/30">
                    <span>
                        <span class="block text-sm font-semibold text-ink">Con cobro alterno</span>
                        <span class="mt-0.5 block text-xs text-muted">Registra un segundo cobro flash independiente
                            con otro método de pago. El monto de arriba pasa a ser el del cobro principal.</span>
                    </span>
                </label>
                @error('withAlternate')
                    <p class="field-error mt-1.5">{{ $message }}</p>
                @enderror

                @if ($withAlternate)
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div class="min-w-0">
                            <label for="flash-alternate-method" class="label">Método de pago alterno</label>
                            <select id="flash-alternate-method" wire:model.live="alternatePaymentMethod" required
                                class="select min-h-[46px] rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                                @foreach (\App\Enums\PaymentMethod::cases() as $method)
                                    @if ($method->value !== $paymentMethod)
                                        <option value="{{ $method->value }}">{{ $method->label() }}</option>
                                    @endif
                                @endforeach
                            </select>
                            @error('alternatePaymentMethod')
                                <p class="field-error mt-1.5">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="min-w-0">
                            <label for="flash-alternate-amount" class="label">Monto alterno</label>
                            <div class="relative mt-1.5 flex rounded-xl border border-line/80 bg-surface shadow-sm transition-all duration-200 hover:border-brand-300 focus-within:border-brand-400 focus-within:ring-4 focus-within:ring-brand-500/15">
                                <span class="inline-flex shrink-0 items-center border-r border-line/70 bg-canvas/70 px-3.5 text-xs font-semibold text-muted select-none">
                                    {{ $currency }}
                                </span>
                                <input id="flash-alternate-amount" type="number" step="0.01" min="0" inputmode="decimal"
                                    wire:model.live.debounce.500ms="alternateAmount" placeholder="0,00" required
                                    class="w-full min-w-0 border-0 bg-transparent px-3.5 py-3 text-lg font-semibold tabular-nums text-ink placeholder:text-muted/40 focus:ring-0 sm:text-xl">
                            </div>
                            @error('alternateAmount')
                                <p class="field-error mt-1.5">{{ $message }}</p>
                            @enderror
                        </div>

                        @if ($alternateRequiresVoucher)
                            <div class="min-w-0 sm:col-span-2">
                                <label for="flash-alternate-voucher" class="label">N° de voucher alterno / referencia</label>
                                <input id="flash-alternate-voucher" type="text" maxlength="64" wire:model="alternateVoucherCode"
                                    placeholder="Obligatorio para depósitos, transferencias o cheques"
                                    class="input min-h-[46px] rounded-xl transition duration-200 hover:border-brand-300 focus:border-brand-400 focus:ring-4 focus:ring-brand-500/15">
                                @error('alternateVoucherCode')
                                    <p class="field-error mt-1.5">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif

                        <div class="min-w-0 sm:col-span-2">
                            <label for="flash-alternate-proof" class="label">Comprobante alterno <span class="font-normal text-muted">(opcional)</span></label>
                            <input id="flash-alternate-proof" type="file" wire:model="alternateProof"
                                accept=".jpg,.jpeg,.png,.webp,.pdf"
                                class="input min-h-[46px] rounded-xl py-2.5 text-sm text-muted file:mr-3 file:cursor-pointer file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-700 hover:file:bg-brand-100">
                            <p class="mt-1 text-[11px] text-muted">JPG, PNG, WEBP o PDF · Máx. 5 MB</p>
                            @error('alternateProof')
                                <p class="field-error mt-1.5">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="grid gap-2 rounded-xl bg-canvas px-4 py-3 text-sm sm:col-span-2 sm:grid-cols-2" aria-live="polite">
                            <p class="text-muted">
                                Total cobrado: <span class="font-semibold tabular-nums text-ink">{{ $currency }}
                                    {{ number_format((float) $alternateCollectedTotal, 2, ',', '.') }}</span>
                            </p>
                        </div>
                    </div>
                @endif
            </div>
        </section>

        {{-- =====================================================================
            4. AUDITORÍA Y ACCIÓN
        ===================================================================== --}}
        <section
            class="card p-4 sm:p-6 grid gap-4 bg-surface border-line/80 rounded-2xl shadow-sm
                   transition-all duration-300 hover:border-line hover:shadow-md">
            <div
                class="rounded-xl border border-line/70 bg-canvas/60 p-4 transition-colors duration-200
                       hover:border-brand-200 hover:bg-brand-50/40
                       has-[:checked]:border-brand-300 has-[:checked]:bg-brand-50/60">
                <label for="flash-confirmed" class="flex items-start gap-3 cursor-pointer select-none">
                    <input id="flash-confirmed" type="checkbox" wire:model="confirmed"
                        class="mt-1 size-4.5 rounded border-line text-brand-600 focus:ring-brand-500/30 cursor-pointer">
                    <span class="text-xs sm:text-sm text-ink leading-relaxed">
                        Declaro que la información registrada es fidedigna y corresponde al pago real del cliente.
                        Quedará sujeta a revisión contable.
                    </span>
                </label>
                @error('confirmed')
                    <p class="field-error mt-2">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-3 pt-2">
                <a href="{{ route('collections.index') }}" wire:navigate
                    class="btn btn-outline min-h-[46px] w-full sm:w-auto rounded-xl
                           transition-all duration-200 hover:-translate-y-px hover:shadow-md active:translate-y-0 active:scale-[0.98]
                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 focus-visible:ring-offset-2">
                    Cancelar
                </a>

                <button type="submit" wire:loading.attr="disabled" wire:target="save"
                    class="btn btn-primary min-h-[46px] w-full sm:w-auto justify-center px-6 rounded-xl
                           transition-all duration-200 hover:-translate-y-px hover:shadow-lg hover:shadow-brand-500/20 active:translate-y-0 active:scale-[0.98]
                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 focus-visible:ring-offset-2
                           disabled:cursor-not-allowed disabled:opacity-60 disabled:hover:translate-y-0 disabled:hover:shadow-none">
                    <span wire:loading.remove wire:target="save" class="inline-flex items-center gap-2 font-semibold">
                        Registrar cobro flash
                        <svg class="size-4 transition-transform duration-200" fill="none" stroke="currentColor"
                            viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3" />
                        </svg>
                    </span>
                    <span wire:loading wire:target="save" class="inline-flex items-center gap-2">
                        <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor"
                                stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                        </svg>
                        Guardando cobro...
                    </span>
                </button>
            </div>
        </section>

    </form>
</div>
