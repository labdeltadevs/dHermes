<?php

use App\Actions\Collection\CorrectCollectionPaymentMethod;
use App\Actions\Export\RequestExport;
use App\Enums\CollectionStatus;
use App\Enums\ExportType;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\TenantUser;
use App\Models\User;
use App\Queries\CollectionQuery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('Reporte de cobranzas')] class extends Component {
    public string $from = '';

    public string $to = '';

    /** @var list<string> */
    public array $paymentMethod = [];

    /** @var list<string> */
    public array $status = [CollectionStatus::Accepted->value];

    /** @var list<string> */
    public array $sellerId = [];

    /** @var list<string> */
    public array $city = [];

    /** @var list<string> */
    public array $currency = [];

    public string $exportNotice = '';

    public string $proofEventId = '';

    public string $proofUrl = '';

    public bool $proofIsImage = false;

    public function mount(): void
    {
        Gate::authorize('viewAny', CollectionEvent::class);

        $this->from = now()->toDateString();
        $this->to = now()->toDateString();
    }

    public function applyToday(): void
    {
        $this->from = now()->toDateString();
        $this->to = now()->toDateString();
    }

    public function applyYesterday(): void
    {
        $this->from = now()->subDay()->toDateString();
        $this->to = now()->subDay()->toDateString();
    }

    public function clearFilters(): void
    {
        $this->reset(['paymentMethod', 'sellerId', 'city', 'currency']);
        $this->status = [CollectionStatus::Accepted->value];
        $this->applyToday();
    }

    public function requestExport(string $type): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $exportType = ExportType::tryFrom($type);

        abort_if($exportType === null, 404);

        $this->reset('exportNotice');

        $export = app(RequestExport::class)->handle($user, $exportType, $this->filters());

        $this->exportNotice = $export->status->isActive() ? 'Exportación en cola. Te avisaremos por la campanita cuando esté lista.' : 'Ya tienes una exportación con estos filtros en curso.';

        $this->dispatch('exports.requested');
    }

    /**
     * Autoguardado del combobox de método de pago (solo administradores/supervisores).
     */
    public function updatePaymentMethod(string $eventId, string $method): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        if ($method === '') {
            return;
        }

        $event = app(CollectionQuery::class)->for($user)->find($eventId);

        if ($event === null) {
            return;
        }

        try {
            app(CorrectCollectionPaymentMethod::class)->handle($user, $event, $method);

            session()->flash('status', 'Método de pago actualizado.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->addError('payment_method', $exception->errors()['payment_method'][0] ?? 'No se pudo actualizar el método de pago.');
        }
    }

    public function openProof(string $eventId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $event = app(CollectionQuery::class)->for($user)->findOrFail($eventId);

        abort_if($event->proof_path === null, 404);

        $this->proofEventId = $event->id;
        $this->proofUrl = route('collections.proof', $event->id);
        $this->proofIsImage = $event->proofIsImage();
    }

    public function closeProof(): void
    {
        $this->reset(['proofEventId', 'proofUrl', 'proofIsImage']);
    }

    public function render()
    {
        $user = auth()->user();
        $membership = $user->currentMembership();

        abort_if($membership === null, 403);

        $tenantId = $membership->tenant_id;
        $isApprover = $user->hasPermissionInTenant($tenantId, Permission::CollectionsApprove);

        $query = app(CollectionQuery::class);
        $filters = $this->filters();
        $events = $query->filtered($user, $filters)->get();

        $statusGroups = collect(CollectionStatus::cases())
            ->map(
                fn(CollectionStatus $status): array => [
                    'status' => $status,
                    'events' => $events->where('status', $status)->values(),
                    'methods' => collect(PaymentMethod::cases())
                        ->map(
                            fn(PaymentMethod $method): array => [
                                'method' => $method,
                                'events' => $events
                                    ->where('status', $status)
                                    ->where('payment_method', $method)
                                    ->values(),
                            ],
                        )
                        ->filter(fn(array $group): bool => $group['events']->isNotEmpty())
                        ->values(),
                ],
            )
            ->filter(fn(array $group): bool => $group['events']->isNotEmpty())
            ->values();

        $cityByUser = TenantUser::query()
            ->whereIn('user_id', $events->pluck('seller_user_id')->filter()->unique()->values()->all())
            ->pluck('city', 'user_id');

        $cityTotals = $events
            ->groupBy(fn(CollectionEvent $event): string => (string) ($cityByUser->get($event->seller_user_id) ?: 'Sin ciudad'))
            ->map(
                fn($group, string $city): array => [
                    'city' => $city,
                    'count' => $group->count(),
                    'currencies' => $group
                        ->groupBy('currency')
                        ->map(
                            fn($rows, string $currency): array => [
                                'currency' => $currency,
                                'total' => (float) $rows->sum(fn(CollectionEvent $event): float => (float) $event->amount),
                            ],
                        )
                        ->values(),
                ],
            )
            ->sortKeys()
            ->values();

        return $this->view()->with([
            'statusGroups' => $statusGroups,
            'cityByUser' => $cityByUser,
            'cityTotals' => $cityTotals,
            'totalCount' => $events->count(),
            'totalsByCurrency' => $events
                ->groupBy('currency')
                ->map(
                    fn($group, string $currency): array => [
                        'currency' => $currency,
                        'total' => (float) $group->sum(fn(CollectionEvent $event): float => (float) $event->amount),
                        'count' => $group->count(),
                    ],
                )
                ->values(),
            'sellers' => $isApprover
                ? TenantUser::query()
                    ->with('user:id,name')
                    ->whereIn('role', [TenantRole::Seller, TenantRole::Collector])
                    ->where('active', true)
                    ->get()
                    ->map(fn(TenantUser $membership): ?User => $membership->user)
                    ->filter()
                    ->unique('id')
                    ->sortBy('name')
                    ->map(
                        fn(User $seller): array => [
                            'value' => $seller->id,
                            'label' => (string) $seller->name,
                        ],
                    )
                    ->values()
                    ->all()
                : [],
            'cityOptions' => TenantUser::query()
                ->whereNotNull('city')
                ->where('city', '<>', '')
                ->distinct()
                ->orderBy('city')
                ->pluck('city')
                ->map(
                    fn(mixed $city): array => [
                        'value' => (string) $city,
                        'label' => (string) $city,
                    ],
                )
                ->values()
                ->all(),
            'currencies' => $query
                ->for($user)
                ->reorder()
                ->select('currency')
                ->distinct()
                ->orderBy('currency')
                ->pluck('currency')
                ->map(
                    fn(string $currency): array => [
                        'value' => $currency,
                        'label' => $currency,
                    ],
                )
                ->values()
                ->all(),
            'isApprover' => $isApprover,
            'statusOptions' => collect(CollectionStatus::cases())
                ->map(
                    fn(CollectionStatus $status): array => [
                        'value' => $status->value,
                        'label' => $status->label(),
                    ],
                )
                ->values()
                ->all(),
            'paymentMethods' => collect(PaymentMethod::cases())
                ->map(
                    fn(PaymentMethod $method): array => [
                        'value' => $method->value,
                        'label' => $method->label(),
                    ],
                )
                ->values()
                ->all(),
            'exportNotice' => $this->exportNotice,
        ]);
    }

    /**
     * @return array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}
     */
    private function filters(): array
    {
        return [
            'from' => $this->isDate($this->from) ? $this->from : now()->toDateString(),
            'to' => $this->isDate($this->to) ? $this->to : now()->toDateString(),
            'status' => $this->status,
            'payment_method' => $this->paymentMethod,
            'seller_user_id' => $this->sellerId,
            'city' => $this->city,
            'currency' => $this->currency,
        ];
    }

    private function isDate(string $value): bool
    {
        return $value !== '' && Carbon::hasFormat($value, 'Y-m-d');
    }
};
?>

@php
    $money = fn(string|int|float|null $value): string => number_format((float) $value, 2, ',', '.');
    $scrollClasses =
        '[scrollbar-width:thin] [&::-webkit-scrollbar]:h-1.5 [&::-webkit-scrollbar]:w-1.5 [&::-webkit-scrollbar-track]:bg-transparent [&::-webkit-scrollbar-thumb]:rounded-full [&::-webkit-scrollbar-thumb]:bg-black/15 hover:[&::-webkit-scrollbar-thumb]:bg-black/25';
    $darkScrollClasses =
        '[scrollbar-width:thin] [&::-webkit-scrollbar]:h-1.5 [&::-webkit-scrollbar]:w-1.5 [&::-webkit-scrollbar-track]:bg-transparent [&::-webkit-scrollbar-thumb]:rounded-full [&::-webkit-scrollbar-thumb]:bg-white/20 hover:[&::-webkit-scrollbar-thumb]:bg-white/35';
@endphp

<div class="space-y-2 sm:space-y-4">
    {{-- Encabezado --}}
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="min-w-0">
            <x-breadcrumb :items="[
                ['label' => 'Inicio', 'url' => route('dashboard')],
                ['label' => 'Cobranzas', 'url' => route('collections.index')],
                ['label' => 'Reportes'],
            ]" />
            <div class="mt-1 flex flex-wrap items-center gap-2.5">
                <h1 class="page-title">Reporte de cobranzas</h1>
                <span wire:loading.flex
                    class="hidden items-center gap-1.5 rounded-full bg-black/[0.05] px-2.5 py-1 text-xs font-medium text-muted">
                    <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-ink"></span>
                    Actualizando…
                </span>
            </div>
            <p class="page-subtitle">
                Cobros por periodo, agrupados por método de pago, factura relacionada y monto asignado.
            </p>
        </div>

        <div class="flex shrink-0 flex-wrap items-center gap-2">

            <livewire:export-status />

            <button type="button" wire:click="clearFilters" class="btn btn-outline">
                Limpiar filtros
            </button>

            <div class="relative ml-auto sm:ml-0" x-data="{ exportOpen: false }" x-on:click.outside="exportOpen = false"
                x-on:keydown.escape.window="exportOpen = false">
                <button type="button" x-on:click="exportOpen = ! exportOpen" :aria-expanded="exportOpen"
                    aria-haspopup="true" class="btn btn-primary">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"
                        aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round"
                            d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5" />
                    </svg>
                    Exportar
                    <svg class="h-3.5 w-3.5 transition" :class="exportOpen ? 'rotate-180' : ''" fill="none"
                        stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6" />
                    </svg>
                </button>

                <div x-show="exportOpen" x-cloak x-transition.origin.top.right
                    class="absolute right-0 z-40 mt-2 w-[min(16rem,calc(100vw-2rem))] origin-top-right rounded-2xl border border-line bg-surface p-2 shadow-pop">
                    <p class="px-3 pb-1 pt-1.5 text-xs font-medium text-muted">
                        Se generan en segundo plano y te avisamos al terminar
                    </p>

                    <button type="button"
                        wire:click="requestExport('{{ \App\Enums\ExportType::CollectionReportPdf->value }}')"
                        x-on:click="exportOpen = false" wire:loading.attr="disabled" wire:target="requestExport"
                        class="flex w-full items-start gap-2.5 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-ink transition hover:bg-brand-50 hover:text-brand-800 disabled:opacity-60">
                        <svg class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" fill="none" stroke="currentColor"
                            stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                        </svg>
                        <span class="min-w-0">
                            <span class="block">PDF</span>
                            <span class="block text-xs font-normal text-muted">Reporte con arqueo y totales</span>
                        </span>
                    </button>

                    <button type="button"
                        wire:click="requestExport('{{ \App\Enums\ExportType::CollectionReportXlsx->value }}')"
                        x-on:click="exportOpen = false" wire:loading.attr="disabled" wire:target="requestExport"
                        class="mt-1 flex w-full items-start gap-2.5 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-ink transition hover:bg-brand-50 hover:text-brand-800 disabled:opacity-60">
                        <svg class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" fill="none" stroke="currentColor"
                            stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M3.375 5.25h17.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125H3.375A1.125 1.125 0 0 1 2.25 17.625V6.375c0-.621.504-1.125 1.125-1.125Zm4.125 3.375 4.125 5.625m0-5.625-4.125 5.625M17.25 9h-2.25v5.25h2.25" />
                        </svg>
                        <span class="min-w-0">
                            <span class="block">Excel (.xlsx)</span>
                            <span class="block text-xs font-normal text-muted">Detalle plano y resumen</span>
                        </span>
                    </button>

                    <div class="my-1 h-px bg-line"></div>

                    <a href="{{ route('exports.index') }}" x-on:click="exportOpen = false"
                        class="flex w-full items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                        Mis exportaciones
                    </a>
                </div>
            </div>
        </div>
    </section>

    @if ($exportNotice !== '')
        <div x-data="{ shown: true }" x-show="shown"
            class="flex items-start justify-between gap-3 rounded-2xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800">
            <p>{{ $exportNotice }}</p>
            <button type="button" x-on:click="shown = false" aria-label="Cerrar aviso"
                class="shrink-0 text-brand-700 transition hover:text-brand-800">
                Cerrar
            </button>
        </div>
    @endif

    {{-- Panel de filtros --}}
    <section class="rounded-2xl border border-black/[0.07] bg-white shadow-[0_1px_2px_rgb(0_0_0/0.04)]">
        <div
            class="flex flex-wrap items-center justify-between gap-2 rounded-t-[15px] border-b border-black/[0.06] bg-[#FAFAF8] px-4 py-3 sm:px-5">
            <span class="text-xs font-semibold uppercase tracking-[0.08em] text-black/50">
                Filtros del reporte
            </span>

            <div class="flex items-center gap-1.5">
                <span class="hidden text-xs text-muted sm:inline">Atajos:</span>
                <button type="button" wire:click="applyToday"
                    class="rounded-lg border border-black/10 bg-white px-2.5 py-1 text-xs font-medium text-ink transition hover:border-black/20 hover:bg-black/[0.02]">
                    Hoy
                </button>
                <button type="button" wire:click="applyYesterday"
                    class="rounded-lg border border-black/10 bg-white px-2.5 py-1 text-xs font-medium text-ink transition hover:border-black/20 hover:bg-black/[0.02]">
                    Ayer
                </button>
            </div>
        </div>

        <div class="grid gap-3.5 p-4 sm:grid-cols-2 sm:p-5 lg:grid-cols-4">
            <div>
                <label for="report-from" class="label">Desde</label>
                <input id="report-from" type="date" wire:model.live="from" class="input">
            </div>

            <div>
                <label for="report-to" class="label">Hasta</label>
                <input id="report-to" type="date" wire:model.live="to" class="input">
            </div>

            <x-multi-select id="report-method" label="Método de pago" property="paymentMethod" :options="$paymentMethods"
                :selected="$paymentMethod" />

            <x-multi-select id="report-status" label="Estado" property="status" :options="$statusOptions"
                :selected="$status" />

            @if ($isApprover)
                <x-multi-select id="report-seller" label="Vendedor" property="sellerId" :options="$sellers"
                    :selected="$sellerId" />

                <x-multi-select id="report-city" label="Ciudad" property="city" :options="$cityOptions"
                    :selected="$city" />
            @endif

            <x-multi-select id="report-currency" label="Moneda" property="currency" :options="$currencies"
                :selected="$currency" placeholder="Todas" />
        </div>
    </section>

    {{-- Resumen ejecutivo + Totales por ciudad (altura fija con scroll interno) --}}
    <section wire:loading.class="opacity-60 transition-opacity"
        class="grid gap-4 {{ $cityTotals->isNotEmpty() ? 'lg:grid-cols-12' : '' }}">

        {{-- Segmento 1: Resumen general --}}
        <article
            class="flex flex-col overflow-hidden rounded-2xl border border-ink/10 bg-ink text-white shadow-pop {{ $cityTotals->isNotEmpty() ? 'lg:col-span-5 lg:h-[236px]' : '' }}">
            <div class="flex items-start justify-between gap-4 border-b border-white/10 px-5 py-4">
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-[0.12em] text-white/60">
                        Total general recibido
                    </p>
                    <p class="mt-0.5 text-xs text-white/65">
                        Resumen según filtros aplicados
                    </p>
                </div>

                <div class="shrink-0 rounded-xl bg-white/10 px-3 py-1.5 text-right">
                    <p class="text-[10px] font-semibold uppercase tracking-[0.08em] text-white/60">Cobros</p>
                    <p class="text-lg font-semibold leading-tight tabular-nums">
                        {{ number_format($totalCount, 0, ',', '.') }}
                    </p>
                </div>
            </div>

            <div class="flex-1 overflow-y-auto px-5 py-4 {{ $darkScrollClasses }}">
                @if ($totalsByCurrency->isNotEmpty())
                    <div
                        class="grid gap-2.5 {{ $cityTotals->isNotEmpty() ? 'sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2' : 'sm:grid-cols-2 lg:grid-cols-4' }}">
                        @foreach ($totalsByCurrency as $total)
                            <div class="rounded-xl border border-white/10 bg-white/[0.06] px-3.5 py-3">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-[11px] font-semibold uppercase tracking-[0.08em] text-white/65">
                                        {{ $total['currency'] }}
                                    </span>
                                    <span class="text-[11px] tabular-nums text-white/55">
                                        {{ number_format($total['count'], 0, ',', '.') }} cobros
                                    </span>
                                </div>
                                <p class="mt-1 truncate text-xl font-semibold tracking-tight tabular-nums text-white"
                                    title="{{ $total['currency'] }} {{ $money($total['total']) }}">
                                    {{ $money($total['total']) }}
                                </p>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="flex h-full min-h-[96px] items-center justify-center text-sm text-white/55">
                        Sin montos registrados en este periodo.
                    </div>
                @endif
            </div>
        </article>

        {{-- Segmento 2: Totales por ciudad (altura fija con scroll interno) --}}
        @if ($cityTotals->isNotEmpty())
            <article
                class="flex max-h-[280px] flex-col overflow-hidden rounded-2xl border border-black/[0.07] bg-white shadow-[0_1px_2px_rgb(0_0_0/0.04)] lg:col-span-7 lg:h-[236px] lg:max-h-[236px]">
                <div
                    class="flex shrink-0 items-center justify-between gap-2 border-b border-black/[0.06] bg-[#FAFAF8] px-5 py-3.5">
                    <div class="flex items-center gap-2">
                        <h2 class="text-sm font-semibold text-ink">Totales por ciudad</h2>
                        <span class="badge bg-black/[0.05] text-muted">{{ $cityTotals->count() }}</span>
                    </div>
                    <span class="text-[11px] text-black/45">Desliza para ver todas</span>
                </div>

                <div class="flex-1 overflow-y-auto p-4 {{ $scrollClasses }}">
                    <div class="grid gap-2.5 sm:grid-cols-2 xl:grid-cols-3">
                        @foreach ($cityTotals as $total)
                            <div wire:key="city-total-{{ $total['city'] }}"
                                class="rounded-xl border border-black/[0.07] bg-[#FAFAF8]/60 p-3 transition hover:border-black/15 hover:bg-white">
                                <div class="flex items-center justify-between gap-2">
                                    <p class="truncate text-xs font-semibold text-ink" title="{{ $total['city'] }}">
                                        {{ $total['city'] }}
                                    </p>
                                    <span
                                        class="shrink-0 rounded-md bg-black/[0.05] px-1.5 py-0.5 text-[10.5px] font-medium tabular-nums text-muted">
                                        {{ number_format($total['count'], 0, ',', '.') }}
                                    </span>
                                </div>

                                <div class="mt-2 space-y-0.5">
                                    @foreach ($total['currencies'] as $currencyTotal)
                                        <p class="text-sm font-semibold tabular-nums text-ink">
                                            <span
                                                class="text-[11px] font-medium text-muted">{{ $currencyTotal['currency'] }}</span>
                                            {{ $money($currencyTotal['total']) }}
                                        </p>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </article>
        @endif
    </section>

    {{-- Navegación rápida y controles globales de colapso --}}
    @if ($statusGroups->isNotEmpty())
        <div x-data class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            @if ($statusGroups->sum(fn($statusGroup): int => $statusGroup['methods']->count()) > 1)
                <nav aria-label="Métodos de pago"
                    class="flex min-w-0 flex-1 items-center gap-2 overflow-x-auto pb-1 sm:pb-0 {{ $scrollClasses }}">
                    <span class="shrink-0 text-xs font-medium text-muted">Ir a:</span>
                    @foreach ($statusGroups as $navStatusGroup)
                        @foreach ($navStatusGroup['methods'] as $navGroup)
                            @php
                                $navKey = $navStatusGroup['status']->value.'-'.$navGroup['method']->value;
                            @endphp
                            <a href="#report-group-{{ $navKey }}"
                                @click="$dispatch('open-report-group', '{{ $navKey }}')"
                                class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-black/[0.08] bg-white px-3 py-1.5 text-xs font-medium text-ink shadow-[0_1px_2px_rgb(0_0_0/0.03)] transition hover:border-black/20 hover:bg-[#FAFAF8]">
                                <span>{{ $statusGroups->count() > 1 ? $navStatusGroup['status']->label().' · ' : '' }}{{ $navGroup['method']->label() }}</span>
                                <span
                                    class="rounded-full bg-black/[0.06] px-1.5 py-0.5 text-[10.5px] tabular-nums text-muted">
                                    {{ $navGroup['events']->count() }}
                                </span>
                            </a>
                        @endforeach
                    @endforeach
                </nav>
            @else
                <div></div>
            @endif

            <div class="flex shrink-0 items-center gap-1.5">
                <button type="button" @click="$dispatch('toggle-all-report-groups', true)"
                    class="rounded-lg border border-black/[0.08] bg-white px-2.5 py-1.5 text-xs font-medium text-ink transition hover:border-black/20 hover:bg-[#FAFAF8]">
                    Expandir todo
                </button>
                <button type="button" @click="$dispatch('toggle-all-report-groups', false)"
                    class="rounded-lg border border-black/[0.08] bg-white px-2.5 py-1.5 text-xs font-medium text-muted transition hover:border-black/20 hover:bg-[#FAFAF8] hover:text-ink">
                    Colapsar todo
                </button>
            </div>
        </div>
    @endif

    {{-- Segmento 3: segmentos por estado con tablas colapsables por método de pago --}}
    <div wire:loading.class="opacity-60 transition-opacity" class="space-y-4">
        @error('payment_method')
            <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">
                {{ $message }}
            </div>
        @enderror

        @forelse ($statusGroups as $statusGroup)
            @php
                $statusKey = $statusGroup['status']->value;
                $statusCurrencyTotals = $statusGroup['events']->groupBy('currency');
            @endphp

            <section id="report-statusgroup-{{ $statusKey }}" wire:key="report-statusgroup-{{ $statusKey }}"
                class="scroll-mt-4 space-y-3 rounded-2xl border border-black/[0.07] bg-[#FAFAF8]/60 p-3 sm:p-4">
                <header class="flex flex-wrap items-center justify-between gap-2 px-1">
                    <div class="flex items-center gap-2.5">
                        <h2 class="text-sm font-semibold text-ink sm:text-base">
                            {{ $statusGroup['status']->label() }}
                        </h2>
                        <span class="badge bg-black/[0.06] tabular-nums text-muted">
                            {{ number_format($statusGroup['events']->count(), 0, ',', '.') }} cobros
                        </span>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        @foreach ($statusCurrencyTotals as $currencyKey => $currencyEvents)
                            <span
                                class="inline-flex shrink-0 items-center gap-1 rounded-lg border border-black/[0.07] bg-white px-2.5 py-1 text-xs font-semibold tabular-nums text-ink">
                                <span class="text-[10.5px] font-medium text-muted">{{ $currencyKey }}</span>
                                {{ $money($currencyEvents->sum(fn($event): float => (float) $event->amount)) }}
                            </span>
                        @endforeach
                    </div>
                </header>

            @foreach ($statusGroup['methods'] as $group)
            @php
                $groupCurrencyTotals = $group['events']->groupBy('currency');
                $methodKey = $statusKey.'-'.$group['method']->value;
            @endphp

            <section id="report-group-{{ $methodKey }}" wire:key="report-group-{{ $methodKey }}"
                x-data="{ open: true }" @toggle-all-report-groups.window="open = $event.detail"
                @open-report-group.window="if ($event.detail === '{{ $methodKey }}') open = true"
                class="scroll-mt-4 overflow-hidden rounded-2xl border border-black/[0.07] bg-white shadow-[0_1px_3px_rgb(0_0_0/0.04)] transition-shadow hover:shadow-[0_2px_8px_rgb(0_0_0/0.06)]">

                {{-- Cabecera clickable del bloque --}}
                <button type="button" @click="open = !open" :aria-expanded="open"
                    class="flex w-full flex-col gap-3 bg-[#FAFAF8] px-4 py-3.5 text-left transition-colors hover:bg-[#F4F4F1] sm:flex-row sm:items-center sm:justify-between sm:px-5"
                    :class="open ? 'border-b border-black/[0.07]' : 'border-b-0'">
                    <div class="flex items-center gap-2.5">
                        <span class="h-2.5 w-2.5 shrink-0 rounded-full transition-colors"
                            :class="open ? 'bg-ink' : 'bg-black/25'"></span>
                        <h3 class="text-sm font-semibold text-ink sm:text-base">
                            {{ $group['method']->label() }}
                        </h3>
                        <span class="badge bg-black/[0.06] tabular-nums text-muted">
                            {{ number_format($group['events']->count(), 0, ',', '.') }} cobros
                        </span>
                    </div>

                    <div class="flex items-center justify-between gap-3 sm:justify-end">
                        <div class="flex flex-wrap items-center gap-2">
                            @foreach ($groupCurrencyTotals as $currencyKey => $currencyEvents)
                                <span
                                    class="inline-flex shrink-0 items-center gap-1 rounded-lg border border-black/[0.07] bg-white px-2.5 py-1 text-xs font-semibold tabular-nums text-ink">
                                    <span class="text-[10.5px] font-medium text-muted">{{ $currencyKey }}</span>
                                    {{ $money($currencyEvents->sum(fn($event): float => (float) $event->amount)) }}
                                </span>
                            @endforeach
                        </div>

                        {{-- Indicador visual de colapso --}}
                        <span
                            class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg border border-black/[0.07] bg-white text-black/55 transition-colors">
                            <svg class="h-4 w-4 transition-transform duration-300 ease-out"
                                :class="open ? 'rotate-180' : 'rotate-0'" fill="none" stroke="currentColor"
                                stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                            </svg>
                        </span>
                    </div>
                </button>

                {{-- Contenido colapsable animado con CSS Grid --}}
                <div class="grid transition-[grid-template-rows,opacity] duration-300 ease-out"
                    :class="open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'">
                    <div class="min-h-0 overflow-hidden">
                        {{-- Contenedor con altura fija y scroll vertical + horizontal --}}
                        <div class="max-h-[460px] overflow-auto {{ $scrollClasses }}">
                            <table class="w-full min-w-[1260px] border-separate border-spacing-0 text-[13px] leading-5">
                                <thead>
                                    <tr class="text-left">
                                        <th
                                            class="sticky left-0 top-0 z-30 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 pl-5 text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50 md:shadow-[1px_0_0_rgb(0_0_0/0.05)]">
                                            Identificador
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Factura (NumAtCard)
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 text-right text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Monto asignado
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Fecha / hora
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Cliente
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Cobrado por
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Entregado Por
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Método de pago
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Adjunto
                                        </th>
                                        <th
                                            class="sticky top-0 z-20 whitespace-nowrap border-b border-black/[0.07] bg-[#FAFAF8] px-4 py-3 pr-5 text-right text-[10.5px] font-semibold uppercase tracking-[0.06em] text-black/50">
                                            Estado
                                        </th>
                                    </tr>
                                </thead>

                                <tbody>
                                    @foreach ($group['events'] as $event)
                                        @php
                                            $invoiceNumber = $event->blockInvoiceNumbers() ?: '—';
                                            $cardCode =
                                                $event->invoice?->customer?->cardcode ??
                                                ($event->flash_cardcode ?? '—');
                                            $customerName =
                                                $event->invoice?->customer?->name ??
                                                ($event->flash_customer_name ?? '—');
                                            $sellerName = $event->seller?->name ?? '—';
                                            $sellerCity = $cityByUser->get($event->seller_user_id) ?: '—';
                                            $deliveredByName = $event->deliveredBy?->name ?? '—';
                                            $canCorrectMethod = $isApprover
                                                && ! in_array($event->status, [
                                                    \App\Enums\CollectionStatus::Rejected,
                                                    \App\Enums\CollectionStatus::Cancelled,
                                                ], true);
                                        @endphp

                                        <tr wire:key="report-row-{{ $event->id }}"
                                            class="group transition-colors hover:bg-brand-50/40">
                                            {{-- Identificador app + interno (fijo a la izquierda en md+) --}}
                                            <td
                                                class="whitespace-nowrap border-b border-black/[0.05] bg-white px-4 py-3 pl-5 align-middle transition-colors group-hover:bg-brand-50/40 md:sticky md:left-0 md:z-10 md:shadow-[1px_0_0_rgb(0_0_0/0.05)]">
                                                <div class="flex flex-col gap-0.5">
                                                    <code
                                                        class="w-fit rounded-md bg-black/[0.05] px-1.5 py-0.5 font-mono text-[11px] font-semibold text-ink">
                                                        {{ $event->number_code ?? '—' }}
                                                    </code>
                                                    <span class="font-mono text-[10.5px] text-black/40"
                                                        title="ID interno: {{ $event->id }}">
                                                        {{ substr($event->id, 0, 8) }}…
                                                    </span>
                                                </div>
                                            </td>

                                            {{-- Factura --}}
                                            <td
                                                class="whitespace-nowrap border-b border-black/[0.05] px-4 py-3 align-middle font-semibold tabular-nums text-ink">
                                                {{ $invoiceNumber }}
                                            </td>

                                            {{-- Monto --}}
                                            <td
                                                class="whitespace-nowrap border-b border-black/[0.05] px-4 py-3 text-right align-middle tabular-nums">
                                                <span
                                                    class="text-[11px] font-medium text-muted">{{ $event->currency }}</span>
                                                <span
                                                    class="ml-1 font-semibold text-ink">{{ $money($event->amount) }}</span>
                                            </td>

                                            {{-- Fecha / hora --}}
                                            <td
                                                class="whitespace-nowrap border-b border-black/[0.05] px-4 py-3 align-middle tabular-nums text-black/65">
                                                {{ $event->created_at?->format('d/m/Y H:i') ?? '—' }}
                                            </td>

                                            {{-- Cliente + código --}}
                                            <td
                                                class="max-w-[260px] border-b border-black/[0.05] px-4 py-3 align-middle">
                                                <p class="truncate font-medium text-ink" title="{{ $customerName }}">
                                                    {{ $customerName }}
                                                </p>
                                                <p class="mt-0.5 font-mono text-[11px] text-black/45">
                                                    {{ $cardCode }}
                                                </p>
                                            </td>

                                            {{-- Cobrador + ciudad --}}
                                            <td
                                                class="max-w-[200px] border-b border-black/[0.05] px-4 py-3 align-middle">
                                                <p class="truncate text-black/80" title="{{ $sellerName }}">
                                                    {{ $sellerName }}
                                                </p>
                                                <p class="mt-0.5 truncate text-[11px] text-black/45"
                                                    title="{{ $sellerCity }}">
                                                    {{ $sellerCity }}
                                                </p>
                                            </td>

                                            {{-- Entregado por --}}
                                            <td
                                                class="max-w-[180px] border-b border-black/[0.05] px-4 py-3 align-middle">
                                                <p class="truncate text-black/80" title="{{ $deliveredByName }}">
                                                    {{ $deliveredByName }}
                                                </p>
                                            </td>

                                            {{-- Método de pago (ratificable por supervisores) --}}
                                            <td
                                                class="whitespace-nowrap border-b border-black/[0.05] px-4 py-3 align-middle">
                                                @if ($canCorrectMethod)
                                                    <select aria-label="Método de pago"
                                                        wire:change="updatePaymentMethod('{{ $event->id }}', $event.target.value)"
                                                        wire:loading.attr="disabled" wire:target="updatePaymentMethod"
                                                        class="select w-40 text-xs disabled:cursor-not-allowed disabled:opacity-60">
                                                        @foreach (\App\Enums\PaymentMethod::cases() as $methodOption)
                                                            <option value="{{ $methodOption->value }}"
                                                                @selected($methodOption->value === $event->payment_method->value)>
                                                                {{ $methodOption->label() }}
                                                            </option>
                                                        @endforeach
                                                    </select>
                                                @else
                                                    <span class="text-black/80">{{ $event->payment_method->label() }}</span>
                                                @endif
                                            </td>

                                            {{-- Adjunto --}}
                                            <td
                                                class="whitespace-nowrap border-b border-black/[0.05] px-4 py-3 align-middle">
                                                @if ($event->proof_path)
                                                    <button type="button" wire:click="openProof('{{ $event->id }}')"
                                                        title="{{ $event->proof_original_name ?? 'Ver comprobante adjunto' }}"
                                                        class="inline-flex items-center gap-1.5 rounded-lg border border-black/[0.08] bg-white px-2 py-1 text-[11px] font-semibold text-brand-700 transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-800">
                                                        <svg class="size-3.5" fill="none" stroke="currentColor"
                                                            stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                                d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.122 2.122l7.81-7.81a1.5 1.5 0 0 0-2.122-2.122Z" />
                                                        </svg>
                                                        Ver adjunto
                                                    </button>
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>

                                            {{-- Estado --}}
                                            <td
                                                class="whitespace-nowrap border-b border-black/[0.05] px-4 py-3 pr-5 text-right align-middle">
                                                <span class="badge bg-black/[0.05] text-muted">
                                                    {{ $event->status->label() }}
                                                </span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        {{-- Pie anclado del bloque --}}
                        <div
                            class="flex flex-wrap items-center justify-between gap-2 border-t border-black/[0.06] bg-[#FAFAF8]/70 px-4 py-2.5 text-xs text-muted sm:px-5">
                            <span>
                                Mostrando <strong
                                    class="font-semibold text-ink">{{ number_format($group['events']->count(), 0, ',', '.') }}</strong>
                                registros en {{ $group['method']->label() }}
                            </span>

                            <div class="flex flex-wrap items-center gap-3 tabular-nums">
                                @foreach ($groupCurrencyTotals as $currencyKey => $currencyEvents)
                                    <span>
                                        Subtotal {{ $currencyKey }}:
                                        <strong
                                            class="font-semibold text-ink">{{ $money($currencyEvents->sum(fn($event): float => (float) $event->amount)) }}</strong>
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </section>
            @endforeach
            </section>
        @empty
            <div class="empty-state rounded-2xl border border-dashed border-black/10 bg-white px-6 py-12 text-center">
                <p class="text-sm font-semibold text-ink">Sin cobros para este periodo y filtros.</p>
                <p class="mt-1 text-sm text-muted">Prueba ajustando el rango de fechas, el método de pago o el estado.
                </p>
            </div>
        @endforelse
    </div>

    @if ($proofEventId !== '' && $proofUrl !== '')
        <div
            class="fixed inset-0 z-50 flex items-end justify-center bg-ink/40 p-0 backdrop-blur-sm sm:items-center sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="proof-preview-title"
            wire:click.self="closeProof"
            wire:keydown.escape.window="closeProof"
        >
            <section
                class="flex max-h-[92dvh] w-full max-w-3xl flex-col overflow-hidden rounded-t-3xl border border-line bg-surface shadow-pop sm:rounded-3xl">
                <header class="flex items-start justify-between gap-3 border-b border-line px-5 py-4 sm:px-6">
                    <div>
                        <h2 id="proof-preview-title" class="text-lg font-semibold text-ink">Comprobante adjunto</h2>
                        <p class="mt-1 text-sm text-muted">Vista previa del archivo registrado con este cobro.</p>
                    </div>

                    <button type="button" wire:click="closeProof"
                        class="text-sm font-medium text-muted transition hover:text-ink">
                        Cerrar
                    </button>
                </header>

                <div class="overflow-y-auto bg-[#0B0B0C]/[0.03] p-5 sm:p-6">
                    @if ($proofIsImage)
                        <img src="{{ $proofUrl }}" alt="Comprobante adjunto"
                            class="mx-auto max-h-[70dvh] w-auto max-w-full rounded-xl border border-line bg-white object-contain shadow-sm">
                    @else
                        <div class="rounded-xl border border-line bg-surface p-6 text-center">
                            <p class="text-sm font-medium text-ink">Este archivo no se puede previsualizar aquí.</p>
                            <p class="mt-1 text-sm text-muted">Abre el archivo en una pestaña nueva para revisarlo.</p>
                            <a href="{{ $proofUrl }}" target="_blank" rel="noopener"
                                class="mt-4 inline-flex items-center justify-center gap-2 btn btn-dark">
                                Abrir archivo
                            </a>
                        </div>
                    @endif
                </div>
            </section>
        </div>
    @endif
</div>
