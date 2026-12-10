<?php

use App\Actions\Collection\RegisterCollection;
use App\Actions\Collection\RegisterCollectionBlock;
use App\Enums\CollectionKind;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\CollectionEventInvoice;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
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

    public string $voucherCode = '';

    public ?TemporaryUploadedFile $proof = null;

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
        $this->proof = null;
        $this->confirmed = false;
        $this->duplicateConfirmed = false;
        $this->showConfirmation = false;
        $this->resetValidation();
    }

    /**
     * Marca o desmarca una factura del bloque, igual en la pantalla completa
     * y en el modal embebido.
     */
    public function toggleInvoiceSelection(string $invoiceId): void
    {
        if (in_array($invoiceId, $this->selectedInvoiceIds, true)) {
            $this->selectedInvoiceIds = array_values(array_filter(
                $this->selectedInvoiceIds,
                fn (string $selectedId): bool => $selectedId !== $invoiceId,
            ));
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
            $firstSelected = Invoice::query()
                ->withoutGlobalScope('tenant')
                ->find($this->selectedInvoiceIds[0]);

            if ($firstSelected instanceof Invoice) {
                if ($invoice->customer_id !== $firstSelected->customer_id) {
                    $this->addError('invoices', 'Solo puedes seleccionar facturas del mismo cliente para un bloque.');

                    return;
                }

                if ($invoice->currency !== $firstSelected->currency) {
                    $this->addError('invoices', 'Solo puedes seleccionar facturas en la misma moneda para un bloque.');

                    return;
                }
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
        $this->reset(['invoiceId', 'selectedInvoiceIds', 'selectedTotal', 'amount', 'currency', 'paymentMethod', 'deliveredById', 'collectedOn', 'kind', 'localAmount', 'notes', 'voucherCode', 'proof', 'confirmed', 'duplicateConfirmed', 'showConfirmation']);
        $this->resetValidation();
        Gate::authorize('viewAny', Invoice::class);
    }

    private function syncInvoiceSelection(): void
    {
        $this->resetValidation('invoices');
        $this->duplicateConfirmed = false;

        if ($this->selectedInvoiceIds === []) {
            $this->reset(['invoiceId', 'selectedTotal', 'amount', 'currency', 'kind', 'localAmount']);
            $this->confirmed = false;
            $this->showConfirmation = false;

            return;
        }

        $invoices = $this->selectedInvoices();

        if ($invoices->isEmpty()) {
            $this->reset(['invoiceId', 'selectedInvoiceIds', 'selectedTotal', 'amount', 'currency', 'kind', 'localAmount', 'showConfirmation']);

            return;
        }

        $principal = $invoices->first();

        $this->invoiceId = $principal->id;
        $this->currency = $principal->currency;
        $this->selectedTotal = $invoices->reduce(
            fn (string $carry, Invoice $invoice): string => bcadd($carry, (string) $invoice->balance, 6),
            '0.000000',
        );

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

                return $leftDue <=> $rightDue
                    ?: strcmp($left->number, $right->number)
                    ?: strcmp($left->id, $right->id);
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

        $invoiceIds = $invoices
            ->map(fn (Invoice $invoice): string => $invoice->id)
            ->values()
            ->all();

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
                'invoice_number' => $invoice->number,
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
        $paymentMethod = PaymentMethod::from($this->paymentMethod);
        $isBlock = count($this->selectedInvoiceIds) > 1;

        $currentUser = auth()->user();
        $hasDuplicateWarning = $this->duplicateWarnings(
            $this->selectedInvoices(),
            (string) $currentUser->currentTenantId(),
        ) !== [];

        $rules = [
            'selectedInvoiceIds' => ['required', 'array', 'min:1'],
            'selectedInvoiceIds.*' => ['string', 'uuid'],
            'voucherCode' => ['nullable', 'string', 'max:64', Rule::requiredIf($paymentMethod !== PaymentMethod::Cash && $paymentMethod !== PaymentMethod::Qr)],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'confirmed' => ['accepted'],
        ];

        $messages = [
            'selectedInvoiceIds.required' => 'Selecciona una factura para registrar el cobro.',
            'selectedInvoiceIds.min' => 'Selecciona una factura para registrar el cobro.',
            'voucherCode.required' => 'El código de voucher es obligatorio para este método de pago.',
            'confirmed.accepted' => 'Debes confirmar la información antes de registrar el cobro.',
        ];

        if ($hasDuplicateWarning) {
            $rules['duplicateConfirmed'] = ['accepted'];
            $messages['duplicateConfirmed.accepted'] = 'Debes confirmar que entiendes el posible cobro duplicado.';
        }

        $this->validate($rules, $messages);

        $user = auth()->user();
        $selectedInvoices = $this->selectedInvoices();
        $invoice = $selectedInvoices->first();

        abort_if($invoice === null, 404);

        Gate::authorize('create', [CollectionEvent::class, $invoice]);

        $basePayload = [
            'currency' => $this->currency,
            'local_amount' => $this->localAmount === '' ? null : $this->localAmount,
            'payment_method' => $this->paymentMethod,
            'delivered_by_user_id' => $this->deliveredById,
            'collected_on' => $this->collectedOn,
            'notes' => $this->notes === '' ? null : $this->notes,
            'voucher_code' => $this->voucherCode === '' ? null : $this->voucherCode,
            'proof' => $this->proof,
        ];

        $collection = $isBlock
            ? app(RegisterCollectionBlock::class)->handle($user, $this->selectedInvoiceIds, [
                ...$basePayload,
                'expected_total' => $this->selectedTotal === '' ? null : $this->selectedTotal,
                'kind' => CollectionKind::Full->value,
            ])
            : app(RegisterCollection::class)->handle($user, $invoice, [
                ...$basePayload,
                'amount' => $this->amount,
                'kind' => $this->kind,
            ]);

        if ($this->embedded) {
            $this->dispatch('collection-created', collectionId: $collection->id);

            return;
        }

        session()->flash('status', 'Cobro registrado correctamente.');
        $this->redirectRoute('collections.index');
    }

    public function render()
    {
        $user = auth()->user();
        $membership = $user->currentMembership();

        abort_if($membership === null, 403);

        $selectedInvoices = $this->selectedInvoices();
        $invoice = $selectedInvoices->first()
            ?? ($this->invoiceId !== ''
                ? Invoice::query()
                    ->with(['customer', 'salesRep'])
                    ->find($this->invoiceId)
                : null);

        $canCreate = $membership->role->sells();
        $isBlock = $selectedInvoices->count() > 1;
        $tenantLocalCurrency = Tenant::query()->whereKey($membership->tenant_id)->value('local_currency');

        $invoices =
            $canCreate
                ? app(SellerPortfolioQuery::class)
                    ->filtered($user, ['search' => $this->invoiceSearch, 'sort' => 'due_asc'])
                    ->limit(20)
                    ->get()
                : collect();

        $tenantId = (string) $membership->tenant_id;
        $pendingCollectionQuery = app(PendingCollectionQuery::class);

        $visiblePendingAmounts = $invoices->isEmpty()
            ? []
            : $pendingCollectionQuery->amountsByInvoice(
                $invoices->map(fn (Invoice $option): string => $option->id)->values()->all(),
                $tenantId,
            );

        $duplicateWarnings = $this->duplicateWarnings($selectedInvoices, $tenantId);

        $availableBalance = null;
        $remainingBalance = null;
        $amountExceedsAvailable = false;

        if (! $isBlock && $invoice !== null) {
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

            $enteredAmount = is_numeric($this->amount)
                ? bcadd(number_format((float) $this->amount, 6, '.', ''), '0', 6)
                : '0.000000';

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
            'blockTotal' => (float) $this->selectedTotal,
            'tenantLocalCurrency' => is_string($tenantLocalCurrency) ? $tenantLocalCurrency : null,
            'invoices' => $invoices,
            'canCreate' => $canCreate,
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

@php
    $money = fn(string|int|float|null $value): string => number_format((float) $value, 2, ',', '.');

    $selectionBase = $selectedInvoices->first();
    $selectionCount = $selectedInvoices->count();
    $selectionCurrency = $selectionBase?->currency ?? $invoice?->currency;
    $onConfirmStep = $invoice !== null && $showConfirmation;
    $hasDuplicateWarning = ! empty($duplicateWarnings);
@endphp

<div class="space-y-4 sm:space-y-6">
    {{-- ───────────── Encabezado ───────────── --}}
    @if (! $embedded)
        <header class="space-y-3">
            <x-breadcrumb :items="[
                ['label' => 'Inicio', 'url' => route('dashboard')],
                ['label' => 'Cobranzas', 'url' => route('collections.index')],
                ['label' => 'Registrar cobro'],
            ]" />

            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div class="min-w-0">
                    <h1 class="page-title">Registrar cobro</h1>
                    <p class="page-subtitle">Informa un cobro para una o varias facturas abiertas de tu cartera.</p>
                </div>

                <a href="{{ route('collections.index') }}" wire:navigate
                    class="btn btn-outline w-full justify-center sm:w-auto">
                    <svg class="size-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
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
            @if (! $onConfirmStep) aria-current="step" @endif>
            <span class="flex size-6 items-center justify-center rounded-full text-xs font-semibold
                {{ $onConfirmStep ? 'bg-brand-100 text-brand-700' : 'bg-brand-600 text-white' }}">
                @if ($onConfirmStep)
                    <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24" aria-hidden="true">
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
            <span class="flex size-6 items-center justify-center rounded-full text-xs font-semibold
                {{ $onConfirmStep ? 'bg-brand-600 text-white' : 'border border-line bg-surface text-muted' }}">
                2
            </span>
            Datos del cobro
        </li>
    </ol>

    {{-- ═════════════ PASO 1 · Selección de facturas ═════════════ --}}
    @if (! $showConfirmation)
        <section class="card">
            <div class="space-y-4 border-b border-line p-4 sm:p-6">
                <div>
                    <h2 class="text-base font-semibold text-ink">Selecciona una o varias facturas</h2>
                    <p class="mt-1 text-sm text-muted">
                        Puedes agrupar facturas del mismo cliente y la misma moneda en un solo cobro.
                    </p>
                </div>

                <div>
                    <label for="invoice-search" class="sr-only">Buscar factura o cliente</label>
                    <div class="relative">
                        <svg class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted"
                            fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                        <input id="invoice-search" type="search" wire:model.live.debounce.400ms="invoiceSearch"
                            placeholder="Buscar por número, documento o cliente" class="input pl-9 pr-9">
                        <svg wire:loading wire:target="invoiceSearch"
                            class="absolute right-3 top-1/2 size-4 -translate-y-1/2 animate-spin text-muted"
                            fill="none" viewBox="0 0 24 24" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                        </svg>
                    </div>
                </div>
            </div>

            @if (! $canCreate)
                <div class="p-4 sm:p-6">
                    <div class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
                        <svg class="mt-0.5 size-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                        </svg>
                        <p>Tu rol no permite registrar cobros.</p>
                    </div>
                </div>
            @else
                <div class="space-y-4 p-4 sm:p-6">
                    @error('invoices')
                        <p class="field-error">{{ $message }}</p>
                    @enderror

                    {{-- Resumen del bloque seleccionado --}}
                    @if ($selectedInvoices->isNotEmpty())
                        <div class="rounded-xl border border-brand-200 bg-brand-50/60 p-3 sm:p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-ink">
                                        {{ $selectionBase?->customer?->name }}
                                    </p>
                                    <p class="mt-0.5 text-xs text-muted">
                                        {{ $selectionCount }} {{ $selectionCount === 1 ? 'factura' : 'facturas' }} ·
                                        {{ $selectionCurrency }}
                                    </p>
                                </div>
                                <button type="button" wire:click="changeInvoice"
                                    class="shrink-0 rounded-md text-xs font-medium text-brand-700 transition hover:text-brand-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
                                    Limpiar
                                </button>
                            </div>

                            <div class="mt-3 flex flex-wrap gap-1.5">
                                @foreach ($selectedInvoices as $selectedInvoice)
                                    <span wire:key="selected-chip-{{ $selectedInvoice->id }}"
                                        class="inline-flex items-center gap-1 rounded-full border border-brand-200 bg-white py-0.5 pl-2.5 pr-1 text-xs font-medium text-ink">
                                        {{ $selectedInvoice->number }}
                                        <button type="button"
                                            wire:click="toggleInvoiceSelection('{{ $selectedInvoice->id }}')"
                                            aria-label="Quitar factura {{ $selectedInvoice->number }}"
                                            class="flex size-5 items-center justify-center rounded-full text-brand-700 transition hover:bg-brand-100 hover:text-brand-900">
                                            <svg class="size-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                                            </svg>
                                        </button>
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Posible duplicidad en la selección --}}
                    @if ($hasDuplicateWarning)
                        <div class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800" role="alert">
                            <svg class="mt-0.5 size-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                            </svg>
                            <div class="min-w-0">
                                <p class="font-semibold text-amber-900">Posible duplicidad de cobro</p>
                                <p class="mt-1">
                                    Una o más facturas seleccionadas ya tienen cobros sin conciliar o figuran pagadas en el ERP. Revisa el detalle antes de continuar.
                                </p>
                                <ul class="mt-2 space-y-1">
                                    @foreach ($duplicateWarnings as $warning)
                                        <li wire:key="duplicate-warning-step1-{{ $warning['invoice_id'] }}" class="font-medium text-amber-900">
                                            {{ $warning['invoice_number'] }}
                                            @if (bccomp($warning['pending_total'], '0.000001', 6) > 0)
                                                · {{ $warning['currency'] }} {{ $money($warning['pending_total']) }} pendiente de conciliar
                                            @endif
                                            @if ($warning['erp_reason'])
                                                · {{ $warning['erp_reason'] }}
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    @endif

                    {{-- Lista de facturas: flujo natural en móvil, scroll interno en desktop --}}
                    <div class="space-y-2 sm:max-h-[52dvh] sm:overflow-y-auto sm:overscroll-contain sm:pr-1"
                        role="group" aria-label="Facturas disponibles">
                        @forelse ($invoices as $option)
                            @php
                                $isSelected = in_array($option->id, $selectedInvoiceIds, true);
                                $isBlocked = $selectionBase !== null
                                    && ! $isSelected
                                    && ($option->customer_id !== $selectionBase->customer_id || $option->currency !== $selectionBase->currency);
                                $isOverdue = (bool) $option->due_date?->isPast();
                                $hasPendingCollection = (($visiblePendingAmounts[$option->id] ?? 0) > 0.000001);
                            @endphp

                            <button type="button" wire:key="invoice-option-{{ $option->id }}"
                                wire:click="toggleInvoiceSelection('{{ $option->id }}')"
                                @disabled($isBlocked)
                                aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                                class="grid w-full grid-cols-[auto_minmax(0,1fr)_auto] items-start gap-3 rounded-xl border p-3.5 text-left transition
                                    focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-1
                                    disabled:cursor-not-allowed disabled:opacity-50 sm:items-center sm:p-4
                                    {{ $isSelected
                                        ? 'border-brand-400 bg-brand-50/70 shadow-sm'
                                        : 'border-line bg-surface hover:border-brand-300 hover:bg-brand-50/30' }}">

                                <span class="mt-0.5 flex size-5 items-center justify-center rounded-md border transition sm:mt-0
                                    {{ $isSelected ? 'border-brand-600 bg-brand-600 text-white' : 'border-line bg-white text-transparent' }}">
                                    <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                    </svg>
                                </span>

                                <span class="min-w-0">
                                    <span class="flex items-center gap-2">
                                        <span class="truncate text-sm font-semibold text-ink">{{ $option->customer?->name }}</span>
                                        @if ($isOverdue)
                                            <span class="shrink-0 rounded-full bg-red-50 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-red-700">
                                                Vencida
                                            </span>
                                        @endif
                                        @if ($hasPendingCollection)
                                            <span class="shrink-0 rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-amber-800">
                                                Cobro pendiente
                                            </span>
                                        @endif
                                    </span>
                                    <span class="mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-xs text-muted">
                                        <span class="font-medium text-ink/80">{{ $option->number }}</span>
                                        <span aria-hidden="true">·</span>
                                        <span>{{ $option->customer?->cardcode }}</span>
                                        <span aria-hidden="true">·</span>
                                        <span>Vence {{ $option->due_date?->format('d/m/Y') ?? '—' }}</span>
                                    </span>
                                    @if ($isBlocked)
                                        <span class="mt-1 block text-xs text-muted">Otro cliente o moneda</span>
                                    @endif
                                </span>

                                <span class="text-right">
                                    <span class="block text-sm font-semibold tabular-nums text-ink">{{ $money($option->balance) }}</span>
                                    <span class="mt-0.5 block text-[11px] text-muted">
                                        {{ $option->currency }}<span class="hidden sm:inline"> · Saldo</span>
                                    </span>
                                </span>
                            </button>
                        @empty
                            <div class="empty-state flex flex-col items-center gap-2 py-10 text-center">
                                <svg class="size-8 text-muted" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m5.231 13.481L15 17.25m-4.5-15H5.625c-.621 0-1.125.504-1.125 1.125v16.5c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Zm3.75 11.625a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
                                </svg>
                                <p class="text-sm font-medium text-ink">No hay facturas abiertas con estos criterios.</p>
                                <p class="text-xs text-muted">Prueba con otro número, documento o cliente.</p>
                            </div>
                        @endforelse
                    </div>
                </div>

                {{-- Barra de acción fija en móvil --}}
                <div class="sticky bottom-0 z-10 flex items-center justify-between gap-3 rounded-b-[inherit] border-t border-line bg-surface/95 px-4 py-3 backdrop-blur sm:px-6 sm:py-4">
                    <div class="min-w-0">
                        @if ($selectedInvoices->isNotEmpty())
                            <p class="text-xs text-muted">
                                {{ $selectionCount }} {{ $selectionCount === 1 ? 'factura seleccionada' : 'facturas seleccionadas' }}
                            </p>
                            <p class="truncate text-base font-semibold tabular-nums text-ink">
                                {{ $selectionCurrency }} {{ $money($blockTotal) }}
                            </p>
                        @else
                            <p class="text-sm text-muted">Sin facturas seleccionadas</p>
                        @endif
                    </div>

                    <button type="button" wire:click="openConfirmation" @disabled($selectedInvoices->isEmpty())
                        class="btn btn-dark shrink-0 disabled:cursor-not-allowed disabled:opacity-50">
                        Continuar
                        <svg class="size-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3" />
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
                    <p class="stat-label">{{ $isBlock ? 'Bloque seleccionado' : 'Factura seleccionada' }}</p>
                    <h2 class="mt-1 truncate text-base font-semibold text-ink sm:text-lg">
                        {{ $invoice->customer?->name }}
                    </h2>
                    <p class="mt-0.5 text-sm text-muted">
                        @if ($isBlock)
                            {{ $invoice->customer?->cardcode }} · {{ $selectedInvoices->count() }} facturas
                        @else
                            {{ $invoice->number }} · {{ $invoice->docentry }} · {{ $invoice->customer?->cardcode }}
                        @endif
                    </p>
                </div>

                <button type="button" wire:click="backToSelection"
                    class="shrink-0 rounded-md text-sm font-medium text-brand-700 transition hover:text-brand-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
                    Cambiar
                </button>
            </div>

            <div class="border-t border-line p-4 sm:p-6">
                @if ($isBlock)
                    <ul class="divide-y divide-line text-sm">
                        @foreach ($selectedInvoices as $selectedInvoice)
                            <li wire:key="selected-summary-{{ $selectedInvoice->id }}"
                                class="flex items-start justify-between gap-3 py-2.5 first:pt-0">
                                <div class="min-w-0">
                                    <p class="font-medium text-ink">
                                        {{ $selectedInvoice->number }}
                                        <span class="ml-1 font-mono text-[11px] font-normal text-muted">{{ $selectedInvoice->docentry }}</span>
                                    </p>
                                    <p class="mt-0.5 text-xs text-muted">Vence {{ $selectedInvoice->due_date?->format('d/m/Y') ?? '—' }}</p>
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
                            <dd class="mt-0.5 truncate font-medium text-ink">{{ $invoice->salesRep?->name ?? '—' }}</dd>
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
            <div class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 sm:p-5" role="alert">
                <svg class="mt-0.5 size-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                </svg>
                <div class="min-w-0">
                    <p class="font-semibold text-amber-900">Posible duplicidad de cobro</p>
                    <p class="mt-1">
                        @if ($isBlock)
                            Una o más de estas facturas ya tienen cobros registrados sin conciliar o figuran pagadas en el ERP. Verifica que no sea el mismo pago antes de registrar uno nuevo.
                        @else
                            Esta factura ya tiene cobros registrados sin conciliar o figura pagada en el ERP. Verifica que no sea el mismo pago antes de registrar uno nuevo.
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
                                            <li wire:key="duplicate-warning-event-{{ $warning['invoice_id'] }}-{{ $eventIndex }}">
                                                {{ $event['number_code'] }} · {{ $event['collected_on'] }} · {{ $event['status_label'] }} · {{ $event['currency'] }} {{ $money($event['amount']) }}
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if ($warning['events_total'] > 5)
                                        <p class="mt-0.5 text-xs">y {{ $warning['events_total'] - 5 }} más</p>
                                    @endif
                                @endif

                                @if (bccomp($warning['pending_total'], '0.000001', 6) > 0)
                                    <p class="mt-1">
                                        Cobros sin conciliar: <span class="font-semibold tabular-nums">{{ $warning['currency'] }} {{ $money($warning['pending_total']) }}</span>
                                    </p>
                                @endif

                                <p>
                                    Saldo disponible para nuevos cobros: <span class="font-semibold tabular-nums">{{ $warning['currency'] }} {{ $money($warning['available']) }}</span>
                                </p>
                            </li>
                        @endforeach
                    </ul>

                    @if ($isBlock)
                        <p class="mt-3 font-medium text-amber-900">
                            En un bloque, el cobro no podrá registrarse mientras existan cobros sin conciliar en estas facturas.
                        </p>
                    @endif
                </div>
            </div>
        @endif

        {{-- Formulario --}}
        <section class="card">
            <form wire:submit="save">
                <div class="space-y-6 p-4 sm:p-6">
                    <h2 class="text-base font-semibold text-ink">Datos del cobro</h2>

                    @if (! $isBlock)
                        @error('invoices')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                    @endif

                    {{-- Importe --}}
                    <fieldset>
                        <legend class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted">Importe</legend>

                        <div class="grid gap-4 sm:grid-cols-2">
                            @if ($isBlock)
                                <div>
                                    <label for="collection-block-total" class="label">Total del bloque</label>
                                    <div class="relative">
                                        <input id="collection-block-total" type="text" value="{{ $money($blockTotal) }}"
                                            readonly class="input bg-canvas pr-14 font-semibold tabular-nums">
                                        <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm font-medium text-muted">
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
                                        <input id="collection-amount" type="number" step="0.000001" min="0"
                                            inputmode="decimal" wire:model.live.debounce.500ms="amount" required
                                            class="input pr-16 tabular-nums">
                                        <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm font-medium text-muted">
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

                            @if (! $isBlock || $invoice->currency !== $tenantLocalCurrency)
                                <div>
                                    <label for="collection-local-amount" class="label">
                                        {{ $isBlock ? 'Monto en moneda local del bloque' : 'Monto en moneda local' }}
                                        <span class="font-normal text-muted">(opcional)</span>
                                    </label>
                                    <input id="collection-local-amount" type="number" step="0.000001" min="0"
                                        inputmode="decimal" wire:model="localAmount" class="input tabular-nums">
                                    @error('local_amount')
                                        <p class="field-error">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif
                        </div>

                        @if (! $isBlock && $kind === \App\Enums\CollectionKind::Partial->value && $availableBalance !== null && $remainingBalance !== null)
                            <div class="mt-4 grid gap-2 rounded-xl bg-canvas px-4 py-3 text-sm sm:grid-cols-2" aria-live="polite">
                                <p class="text-muted">
                                    Saldo disponible:
                                    <span class="font-semibold tabular-nums text-ink">{{ $currency }} {{ $money($availableBalance) }}</span>
                                </p>
                                <p class="{{ $amountExceedsAvailable ? 'text-red-700' : 'text-muted' }}">
                                    Saldo restante después de este cobro:
                                    <span class="font-semibold tabular-nums {{ $amountExceedsAvailable ? 'text-red-700' : 'text-ink' }}">{{ $currency }} {{ $money($remainingBalance) }}</span>
                                </p>
                            </div>
                        @endif
                    </fieldset>

                    {{-- Pago --}}
                    <fieldset class="border-t border-line pt-6">
                        <legend class="sr-only">Pago</legend>
                        <p class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted" aria-hidden="true">Pago</p>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label for="collection-method" class="label">Método de pago</label>
                                <select id="collection-method" wire:model="paymentMethod" required class="select">
                                    @foreach (\App\Enums\PaymentMethod::cases() as $method)
                                        <option value="{{ $method->value }}">{{ $method->label() }}</option>
                                    @endforeach
                                </select>
                                @error('payment_method')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="collection-voucher" class="label">Código de voucher</label>
                                <input id="collection-voucher" type="text" maxlength="64" wire:model="voucherCode"
                                    placeholder="Ej. 000123456" aria-describedby="collection-voucher-help" class="input">
                                <p id="collection-voucher-help" class="mt-1 text-xs text-muted">
                                    Obligatorio para depósito/transferencia, cheque u otros.
                                </p>
                                @error('voucherCode')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                                @error('voucher_code')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="collection-date" class="label">Fecha de cobro</label>
                                <input id="collection-date" type="date" max="{{ $today }}" wire:model="collectedOn"
                                    required class="input">
                                @error('collected_on')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="collection-delivered-by" class="label">Entregado por</label>
                                <select id="collection-delivered-by" wire:model="deliveredById" class="select"
                                    @if ($isBlock) aria-describedby="collection-delivered-by-help" @endif>
                                    <option value="">Ninguno</option>
                                    @foreach ($deliverers as $deliverer)
                                        <option value="{{ $deliverer['value'] }}">{{ $deliverer['label'] }}</option>
                                    @endforeach
                                </select>
                                @if ($isBlock)
                                    <p id="collection-delivered-by-help" class="mt-1 text-xs text-muted">Aplica a todo el bloque.</p>
                                @endif
                                @error('delivered_by_user_id')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    </fieldset>

                    {{-- Respaldo --}}
                    <fieldset class="border-t border-line pt-6">
                        <legend class="sr-only">Respaldo</legend>
                        <p class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted" aria-hidden="true">Respaldo</p>

                        <div class="grid gap-4">
                            <div>
                                <label for="collection-proof" class="label">
                                    Comprobante <span class="font-normal text-muted">(opcional)</span>
                                </label>
                                <div class="rounded-xl border border-dashed border-line bg-canvas p-3">
                                    <input id="collection-proof" type="file" wire:model="proof"
                                        accept=".jpg,.jpeg,.png,.webp,.pdf"
                                        class="block w-full text-sm text-muted file:mr-3 file:cursor-pointer file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-700 hover:file:bg-brand-100">
                                    <div class="mt-2 flex items-center justify-between gap-2 text-xs text-muted">
                                        <span>JPG, PNG, WEBP o PDF · máx. 5 MB</span>
                                        <span wire:loading wire:target="proof" class="font-medium text-brand-700">Subiendo…</span>
                                    </div>
                                </div>
                                @error('proof')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="collection-notes" class="label">
                                    Notas <span class="font-normal text-muted">(opcional)</span>
                                </label>
                                <textarea id="collection-notes" rows="3" maxlength="1000" wire:model="notes"
                                    class="input resize-y" placeholder="Información adicional para el equipo de cobranzas"></textarea>
                                @error('notes')
                                    <p class="field-error">{{ $message }}</p>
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
                                    <input id="collection-duplicate-confirmed" type="checkbox" wire:model="duplicateConfirmed"
                                        class="mt-0.5 size-4 shrink-0 rounded border-amber-300 text-amber-700 focus:ring-amber-500">
                                    <span>Entiendo que podría tratarse de un cobro duplicado y aun así quiero registrarlo.</span>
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
                                <span>Confirmo que los datos del cobro son correctos y que adjunté el comprobante cuando correspondía.</span>
                            </label>
                            @error('confirmed')
                                <p class="field-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </div>

                {{-- Acciones: fijas en móvil, estáticas en desktop --}}
                <div class="sticky bottom-0 z-10 flex flex-col-reverse gap-2 rounded-b-[inherit] border-t border-line bg-surface/95 px-4 py-3 backdrop-blur sm:static sm:flex-row sm:items-center sm:justify-between sm:bg-surface sm:px-6 sm:py-4">
                    <button type="button" wire:click="backToSelection" class="btn btn-outline w-full justify-center sm:w-auto">
                        Volver a la selección
                    </button>

                    <button type="submit" wire:loading.attr="disabled" wire:target="save,proof"
                        class="btn btn-dark w-full justify-center disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                        <svg wire:loading wire:target="save" class="size-4 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                        </svg>
                        <span wire:loading.remove wire:target="save">Registrar cobro</span>
                        <span wire:loading wire:target="save">Registrando…</span>
                    </button>
                </div>
            </form>
        </section>
    @endif
</div>
