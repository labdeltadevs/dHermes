<?php

use App\Actions\Collection\RegisterCollection;
use App\Actions\Collection\RegisterCollectionBlock;
use App\Enums\CollectionKind;
use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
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

    public bool $embedded = false;

    public function mount(?string $invoice = null, bool $embedded = false): void
    {
        $this->embedded = $embedded;

        $invoiceId = $invoice ?? request()->query('invoice');

        if (is_string($invoiceId) && $invoiceId !== '') {
            $this->selectInvoice($invoiceId);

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
        $this->resetValidation();
    }

    /**
     * Marca o desmarca una factura del bloque (solo en la pantalla completa;
     * el modal embebido mantiene el flujo de una sola factura).
     */
    public function toggleInvoiceSelection(string $invoiceId): void
    {
        if ($this->embedded) {
            $this->selectInvoice($invoiceId);

            return;
        }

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

    public function changeInvoice(): void
    {
        $this->reset(['invoiceId', 'selectedInvoiceIds', 'selectedTotal', 'amount', 'currency', 'paymentMethod', 'deliveredById', 'collectedOn', 'kind', 'localAmount', 'notes', 'voucherCode', 'proof', 'confirmed']);
        $this->resetValidation();
        Gate::authorize('viewAny', Invoice::class);
    }

    private function syncInvoiceSelection(): void
    {
        $this->resetValidation('invoices');

        if ($this->selectedInvoiceIds === []) {
            $this->reset(['invoiceId', 'selectedTotal', 'amount', 'currency', 'kind', 'localAmount']);
            $this->confirmed = false;

            return;
        }

        $invoices = $this->selectedInvoices();

        if ($invoices->isEmpty()) {
            $this->reset(['invoiceId', 'selectedInvoiceIds', 'selectedTotal', 'amount', 'currency', 'kind', 'localAmount']);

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

    public function save(): void
    {
        $paymentMethod = PaymentMethod::from($this->paymentMethod);
        $isBlock = count($this->selectedInvoiceIds) > 1;

        $this->validate(
            [
                'selectedInvoiceIds' => ['required', 'array', 'min:1'],
                'selectedInvoiceIds.*' => ['string', 'uuid'],
                'voucherCode' => ['nullable', 'string', 'max:64', Rule::requiredIf($paymentMethod !== PaymentMethod::Cash && $paymentMethod !== PaymentMethod::Qr)],
                'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
                'confirmed' => ['accepted'],
            ],
            [
                'selectedInvoiceIds.required' => 'Selecciona una factura para registrar el cobro.',
                'selectedInvoiceIds.min' => 'Selecciona una factura para registrar el cobro.',
                'voucherCode.required' => 'El código de voucher es obligatorio para este método de pago.',
                'confirmed.accepted' => 'Debes confirmar la información antes de registrar el cobro.',
            ],
        );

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
        $isBlock = ! $this->embedded && $selectedInvoices->count() > 1;
        $tenantLocalCurrency = Tenant::query()->whereKey($membership->tenant_id)->value('local_currency');

        $invoices =
            $canCreate && ($this->embedded ? $invoice === null : true)
                ? app(SellerPortfolioQuery::class)
                    ->filtered($user, ['search' => $this->invoiceSearch, 'sort' => 'due_asc'])
                    ->limit(20)
                    ->get()
                : collect();

        return $this->view()->with([
            'invoice' => $invoice,
            'selectedInvoices' => $selectedInvoices,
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
@endphp

<div class="space-y-5 sm:space-y-6">
    @if (!$embedded)
        <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <x-breadcrumb :items="[
                    ['label' => 'Inicio', 'url' => route('dashboard')],
                    ['label' => 'Cobranzas', 'url' => route('collections.index')],
                    ['label' => 'Registrar cobro'],
                ]" />
                <h1 class="page-title">Registrar cobro</h1>
                <p class="page-subtitle">Informa un cobro para una factura abierta de tu cartera.</p>
            </div>

            <a href="{{ route('collections.index') }}" wire:navigate class="btn btn-outline">
                Volver a cobranzas
            </a>
        </section>
    @endif

    @if ($embedded ? $invoice === null : true)
        <section class="card p-4 sm:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-ink">@if ($embedded)
                            Selecciona una factura
                        @else
                            Selecciona una o varias facturas
                        @endif
                    </h2>
                    <p class="mt-1 text-sm text-muted">@if ($embedded)
                            Solo se muestran facturas abiertas a las que tienes acceso.
                        @else
                            Marca facturas del mismo cliente y la misma moneda para cobrarlas en un solo bloque.
                        @endif
                    </p>
                </div>

                <div class="w-full sm:max-w-sm">
                    <label for="invoice-search" class="label">Buscar factura o cliente</label>
                    <input id="invoice-search" type="search" wire:model.live.debounce.400ms="invoiceSearch"
                        placeholder="Número, documento, cliente" class="input">
                </div>
            </div>

            @if (!$canCreate)
                <p class="mt-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                    Tu rol no permite registrar cobros.
                </p>
            @else
                @error('invoices')
                    <p class="field-error mt-4">{{ $message }}</p>
                @enderror

                @if (! $embedded && $selectedInvoices->isNotEmpty())
                    <div class="mt-5 flex flex-col gap-3 rounded-xl border border-brand-200 bg-brand-50/60 p-4 sm:flex-row sm:items-start sm:justify-between">
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-ink">
                                Bloque de cobro · {{ $selectedInvoices->count() }} {{ $selectedInvoices->count() === 1 ? 'factura' : 'facturas' }}
                            </p>
                            <p class="mt-0.5 text-sm text-muted">
                                {{ $selectedInvoices->first()?->customer?->name }} ·
                                {{ $invoice?->currency }} {{ $money($blockTotal) }} total
                            </p>
                            <div class="mt-2 flex flex-wrap gap-1.5">
                                @foreach ($selectedInvoices as $selectedInvoice)
                                    <span wire:key="selected-chip-{{ $selectedInvoice->id }}"
                                        class="inline-flex items-center gap-1 rounded-full border border-brand-200 bg-white px-2.5 py-1 text-xs font-medium text-ink">
                                        {{ $selectedInvoice->number }}
                                        <button type="button" wire:click="toggleInvoiceSelection('{{ $selectedInvoice->id }}')"
                                            aria-label="Quitar factura {{ $selectedInvoice->number }}"
                                            class="font-semibold text-brand-700 hover:text-brand-900">×</button>
                                    </span>
                                @endforeach
                            </div>
                        </div>
                        <button type="button" wire:click="changeInvoice"
                            class="shrink-0 text-sm font-medium text-brand-700 transition hover:text-brand-800">
                            Limpiar selección
                        </button>
                    </div>
                @endif

                <div class="mt-5 space-y-3" aria-label="Facturas disponibles">
                    @forelse ($invoices as $option)
                        @php
                            $isSelected = in_array($option->id, $selectedInvoiceIds, true);
                            $selectionBase = $selectedInvoices->first();
                            $isBlocked = ! $embedded
                                && $selectionBase !== null
                                && ! $isSelected
                                && ($option->customer_id !== $selectionBase->customer_id || $option->currency !== $selectionBase->currency);
                        @endphp
                        <button type="button" wire:key="invoice-option-{{ $option->id }}"
                            wire:click="{{ $embedded ? 'selectInvoice' : 'toggleInvoiceSelection' }}('{{ $option->id }}')"
                            @disabled($isBlocked) aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                            class="flex w-full flex-col gap-3 rounded-xl border bg-surface p-4 text-left transition hover:border-brand-300 hover:bg-brand-50/40 disabled:cursor-not-allowed disabled:opacity-45 sm:flex-row sm:items-center sm:justify-between {{ $isSelected ? 'border-brand-400 bg-brand-50/70' : 'border-line' }}">
                            @if (! $embedded)
                                <span
                                    class="flex size-5 shrink-0 items-center justify-center rounded border {{ $isSelected ? 'border-brand-600 bg-brand-600 text-white' : 'border-line bg-white text-transparent' }}">
                                    <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="3"
                                        viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                    </svg>
                                </span>
                            @endif
                            <span class="min-w-0 flex-1">
                                <span
                                    class="block truncate text-sm font-semibold text-ink">{{ $option->customer?->name }}</span>
                                <span class="mt-0.5 block text-xs text-muted">{{ $option->number }} ·
                                    {{ $option->customer?->cardcode }} · Vence
                                    {{ $option->due_date?->format('d/m/Y') }}</span>
                            </span>
                            <span class="shrink-0 text-left sm:text-right">
                                <span class="block text-sm font-semibold text-ink">{{ $option->currency }}
                                    {{ $money($option->balance) }}</span>
                                <span class="mt-0.5 block text-xs text-muted">Saldo pendiente</span>
                            </span>
                        </button>
                    @empty
                        <div class="empty-state">
                            <p class="text-sm font-medium text-ink">No hay facturas abiertas con estos criterios.</p>
                        </div>
                    @endforelse
                </div>
            @endif
        </section>
    @endif

    @if ($invoice !== null)
        <section class="card p-4 sm:p-6">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <p class="stat-label">@if ($isBlock)
                            Bloque seleccionado
                        @else
                            Factura seleccionada
                        @endif
                    </p>
                    <h2 class="mt-1 text-lg font-semibold text-ink">@if ($isBlock)
                            {{ $selectedInvoices->count() }} facturas · {{ $invoice->customer?->name }}
                        @else
                            {{ $invoice->number }} · {{ $invoice->customer?->name }}
                        @endif
                    </h2>
                    <p class="mt-1 text-sm text-muted">@if ($isBlock)
                            {{ $invoice->customer?->cardcode }} · Cobro total del bloque
                        @else
                            {{ $invoice->docentry }} · {{ $invoice->customer?->cardcode }}
                        @endif
                    </p>
                </div>

                <button type="button" wire:click="changeInvoice"
                    class="text-sm font-medium text-brand-700 transition hover:text-brand-800">
                    @if ($isBlock)
                        Cambiar selección
                    @else
                        Cambiar factura
                    @endif
                </button>
            </div>

            @if ($isBlock)
                <div class="mt-5 space-y-2 rounded-xl bg-canvas p-4 text-sm">
                    @foreach ($selectedInvoices as $selectedInvoice)
                        <div wire:key="selected-summary-{{ $selectedInvoice->id }}"
                            class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-semibold text-ink">{{ $selectedInvoice->number }}
                                    <span class="font-mono text-[11px] font-normal text-black/40">{{ $selectedInvoice->docentry }}</span>
                                </p>
                                <p class="mt-0.5 text-xs text-muted">Vence {{ $selectedInvoice->due_date?->format('d/m/Y') ?? '—' }}</p>
                            </div>
                            <p class="font-semibold tabular-nums text-ink">{{ $selectedInvoice->currency }}
                                {{ $money($selectedInvoice->balance) }}</p>
                        </div>
                    @endforeach
                    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3">
                        <p class="font-medium text-muted">Total del bloque</p>
                        <p class="font-semibold tabular-nums text-ink">{{ $invoice->currency }} {{ $money($blockTotal) }}</p>
                    </div>
                </div>
            @endif

            @if (! $isBlock)
            <dl class="mt-5 grid grid-cols-2 gap-3 rounded-xl bg-canvas p-4 text-sm">
                <div>
                    <dt class="text-xs font-medium text-muted">Cliente</dt>
                    <dd class="mt-0.5 font-semibold text-ink">{{ $invoice->customer?->name }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium text-muted">Vendedor</dt>
                    <dd class="mt-0.5 font-semibold text-ink">{{ $invoice->salesRep?->name ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium text-muted">Moneda</dt>
                    <dd class="mt-0.5 font-semibold text-ink">{{ $invoice->currency }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium text-muted">Saldo pendiente</dt>
                    <dd class="mt-0.5 font-semibold text-ink">{{ $invoice->currency }} {{ $money($invoice->balance) }}
                    </dd>
                </div>
            </dl>
            @endif
        </section>

        <section class="card p-4 sm:p-6">
            <h2 class="text-base font-semibold text-ink">Datos del cobro</h2>

            <form wire:submit="save" class="mt-5 space-y-5">
                <div class="grid gap-5 sm:grid-cols-2">
                    @if ($isBlock)
                        <div>
                            <label for="collection-block-total" class="label">Total del bloque</label>
                            <input id="collection-block-total" type="text"
                                value="{{ $money($blockTotal) }}" readonly class="input">
                            @error('invoices')
                                <p class="field-error">{{ $message }}</p>
                            @enderror
                        </div>
                    @else
                        <div>
                            <label for="collection-amount" class="label">Monto</label>
                            <input id="collection-amount" type="number" step="0.000001" min="0" inputmode="decimal"
                                wire:model="amount" required class="input">
                            @error('amount')
                                <p class="field-error">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    <div>
                        <label for="collection-currency" class="label">Moneda</label>
                        <input id="collection-currency" type="text" wire:model="currency" readonly class="input">
                        @error('currency')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                    </div>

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
                        <label for="collection-delivered-by" class="label">@if ($isBlock)
                                Entregado Por (todo el bloque)
                            @else
                                Entregado Por
                            @endif
                        </label>
                        <select id="collection-delivered-by" wire:model="deliveredById" class="select">
                            <option value="">Ninguno</option>
                            @foreach ($deliverers as $deliverer)
                                <option value="{{ $deliverer['value'] }}">{{ $deliverer['label'] }}</option>
                            @endforeach
                        </select>
                        @error('delivered_by_user_id')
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

                    @if (! $isBlock)
                        <div>
                            <label for="collection-kind" class="label">Tipo de cobro</label>
                            <select id="collection-kind" wire:model="kind" required class="select">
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
                            <label for="collection-local-amount" class="label">@if ($isBlock)
                                    Monto en moneda local del bloque (opcional)
                                @else
                                    Monto en moneda local (opcional)
                                @endif
                            </label>
                            <input id="collection-local-amount" type="number" step="0.000001" min="0"
                                inputmode="decimal" wire:model="localAmount" class="input">
                            @error('local_amount')
                                <p class="field-error">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    <div>
                        <label for="collection-voucher" class="label">Código de voucher</label>
                        <input id="collection-voucher" type="text" maxlength="64" wire:model="voucherCode"
                            placeholder="Opcional. Obligatorio para depósito-transferencia, cheque u otros" class="input">
                        @error('voucherCode')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                        @error('voucher_code')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="collection-proof" class="label">Comprobante (opcional)</label>
                        <input id="collection-proof" type="file" wire:model="proof"
                            accept=".jpg,.jpeg,.png,.webp,.pdf" class="input">
                        <p class="mt-1 text-xs text-muted">Formatos jpg, png, webp o pdf. Máximo 5 MB.</p>
                        @error('proof')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="sm:col-span-2">
                        <label for="collection-notes" class="label">Notas (opcional)</label>
                        <textarea id="collection-notes" rows="4" maxlength="1000" wire:model="notes" class="input"></textarea>
                        @error('notes')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="rounded-xl border border-line bg-canvas p-4">
                    <label for="collection-confirmed" class="flex items-start gap-3 text-sm text-ink">
                        <input id="collection-confirmed" type="checkbox" wire:model="confirmed"
                            class="mt-0.5 h-4 w-4 rounded border-line text-brand-700 focus:ring-brand-500">
                        <span>
                            Confirmo que los datos del cobro son correctos y que adjunté el comprobante cuando
                            correspondia.
                        </span>
                    </label>
                    @error('confirmed')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <button type="submit" wire:loading.attr="disabled" class="btn btn-dark w-full sm:w-auto">
                    Registrar cobro
                </button>
            </form>
        </section>
    @endif
</div>
