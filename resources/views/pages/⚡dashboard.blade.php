<?php

use App\Enums\CollectionStatus;
use App\Enums\Permission;
use App\Models\HeroSlide;
use App\Models\Tenant;
use App\Models\User;
use App\Queries\CashSessionQuery;
use App\Queries\CollectionQuery;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('Inicio')] class extends Component {
    public function render()
    {
        $user = auth()->user();
        $membership = $user->currentMembership();

        $tenantId = $membership?->tenant_id;
        $canApprove = $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::CollectionsApprove);
        $canOperate = $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::CollectionsCreate);
        $canManageTenant = $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::UsersManage);
        $canViewReports = $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::CollectionsView);
        $canViewCashSessions = $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::CashSessionsView);
        $canApproveCash = $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::CashSessionsApprove);

        $isSeller = $canOperate && ! $canApprove;
        $isSuperior = $canApprove;

        $today = now()->toDateString();

        $collectionSummary = app(CollectionQuery::class)->summaryByCurrency($user, [
            'from' => $today,
            'to' => $today,
        ]);

        $pendingSummary = $isSuperior ? app(CollectionQuery::class)->summaryByCurrency($user, ['status' => CollectionStatus::Pending->value]) : null;

        $cashSummary = $isSuperior ? app(CashSessionQuery::class)->summary($user) : null;

        $ranking = $isSuperior ? app(CollectionQuery::class)->for($user)->whereDate('collected_on', $today)->where('status', CollectionStatus::Accepted)->select('seller_user_id')->selectRaw('count(*) as collections_count')->selectRaw('sum(amount) as total_amount')->groupBy('seller_user_id')->with('seller:id,name')->orderByDesc('total_amount')->limit(5)->get() : collect();

        return $this->view()->with([
            'user' => $user,
            'membership' => $membership,
            'tenant' => $membership === null ? null : Tenant::find($membership->tenant_id),
            'tenantId' => $tenantId,
            'canApprove' => $canApprove,
            'canManageTenant' => $canManageTenant,
            'canCreateFlash' => $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::CollectionsCreateFlash),
            'canViewReports' => $canViewReports,
            'canViewCashSessions' => $canViewCashSessions,
            'canApproveCash' => $canApproveCash,
            'isSeller' => $isSeller,
            'isSuperior' => $isSuperior,
            'today' => $today,
            'collectionSummary' => $collectionSummary,
            'pendingSummary' => $pendingSummary,
            'cashSummary' => $cashSummary,
            'ranking' => $ranking,
            'heroSlides' => HeroSlide::query()
                ->published()
                ->inDisplayOrder()
                ->get(['title', 'body'])
                ->map(
                    fn(HeroSlide $slide): array => [
                        'title' => $slide->title,
                        'body' => $slide->body,
                    ],
                )
                ->all(),
        ]);
    }
};
?>
<div class="space-y-6 sm:space-y-8 lg:space-y-10">

    <h1 class="sr-only">Inicio</h1>

    <x-hero-slides :slides="$heroSlides" :session-key="session()->getId()" />


    {{-- ============================================================================
        Datos derivados
    ============================================================================ --}}
    @php
        $money = fn(string|int|float|null $value): string => number_format((float) $value, 2, ',', '.');
        $num = fn(string|int|float|null $value): string => number_format((float) $value, 0, ',', '.');

        $todayPendingCount = (int) $collectionSummary->sum('pending_count');
        $todayAcceptedCount = (int) $collectionSummary->sum('accepted_count');
        $todayRejectedCount = (int) $collectionSummary->sum('rejected_count');
        $todayCancelledCount = (int) $collectionSummary->sum('cancelled_count');
        $todayTotalCount = (int) $collectionSummary->sum('collections_count');

        $approvalRate = $todayTotalCount > 0 ? (int) round(($todayAcceptedCount * 100) / $todayTotalCount) : null;

        $statusSegments = [
            ['label' => 'Aceptados', 'count' => $todayAcceptedCount, 'color' => 'bg-emerald-400'],
            ['label' => 'En revisión', 'count' => $todayPendingCount, 'color' => 'bg-amber-400'],
            ['label' => 'Rechazados', 'count' => $todayRejectedCount, 'color' => 'bg-rose-400'],
            ['label' => 'Anulados', 'count' => $todayCancelledCount, 'color' => 'bg-white/30'],
        ];

        /* Normaliza filas currency total, para hoy y ayer */
        $byCurrency = static function ($rows, array $keys) {
            return collect($rows)->mapWithKeys(function ($row) use ($keys) {
                $currency = data_get($row, 'currency');

                if ($currency === null || $currency === '') {
                    return [];
                }

                foreach ($keys as $key) {
                    $value = data_get($row, $key);

                    if ($value !== null) {
                        return [(string) $currency => (float) $value];
                    }
                }

                return [(string) $currency => 0.0];
            });
        };

        $valueKeys = ['accepted_total', 'total', 'amount'];

        $todayByCurrency = $byCurrency($collectionSummary, $valueKeys);
        $yesterdayByCurrency = $byCurrency($yesterdaySummary ?? [], $valueKeys);

        $currencies = $todayByCurrency->keys()->merge($yesterdayByCurrency->keys())->unique()->sort()->values();

        $countValue = static function ($value): int {
            if (is_numeric($value)) {
                return (int) $value;
            }

            return (int) collect($value)->sum(function ($row) {
                if (is_numeric($row)) {
                    return (float) $row;
                }

                foreach (['count', 'receipts_count', 'accepted_count', 'collections_count', 'total'] as $key) {
                    $v = data_get($row, $key);

                    if ($v !== null) {
                        return (float) $v;
                    }
                }

                return 0;
            });
        };

        $yesterdayAcceptedCount = (int) collect($yesterdaySummary ?? [])->sum(function ($row) {
            return (int) (data_get($row, 'accepted_count') ?? (data_get($row, 'collections_count') ?? 0));
        });

        $receiptsToday = $countValue($receiptsToday ?? ($receiptsCount ?? $todayAcceptedCount));
        $receiptsYesterday = $countValue($receiptsYesterday ?? $yesterdayAcceptedCount);
        $receiptsDiff = $receiptsToday - $receiptsYesterday;

        $receiptsBase = max($receiptsToday, $receiptsYesterday);
        $receiptsPct = $receiptsBase > 0 ? (int) round(($receiptsToday * 100) / $receiptsBase) : 0;

        $rankingMax = (float) ($ranking->max('total_amount') ?: 0);

        $initials = static fn(?string $name): string => collect(preg_split('/\s+/', trim((string) $name)))
            ->filter()
            ->take(2)
            ->map(fn(string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))
            ->implode('');

        $canCreate = $tenantId !== null && $user->hasPermissionInTenant($tenantId, Permission::CollectionsCreate);

        $quickActions = array_values(
            array_filter([
                $canCreateFlash
                    ? [
                        'label' => 'Cobro flash',
                        'icon' => 'M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z',
                        'route' => route('collections.flash'),
                        'primary' => true,
                    ]
                    : null,
                $canCreate
                    ? [
                        'label' => 'Cobro Regular',
                        'icon' =>
                            'M12 8v8m-4-4h8M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1-1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1Z',
                        'route' => route('collections.create'),
                        'primary' => false,
                    ]
                    : null,
                [
                    'label' => 'Ver cartera',
                    'icon' => 'M4 5h7v6H4V5Zm9 0h7v6h-7V5ZM4 13h7v6H4v-6Zm9 0h7v6h-7v-6Z',
                    'route' => route('portfolio'),
                    'primary' => true,
                ],
                $canViewReports
                    ? [
                        'label' => 'Reportes',
                        'icon' => 'M3 3v18h18M7 15l4-4 3 3 5-6',
                        'route' => route('collections.report'),
                        'primary' => false,
                    ]
                    : null,
                $canManageTenant
                    ? [
                        'label' => 'Gestionar usuarios',
                        'icon' =>
                            'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m7-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm13 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75',
                        'route' => route('admin.users'),
                        'primary' => false,
                    ]
                    : null,
            ]),
        );
    @endphp



    <section aria-label="Empresa y accesos directos"
        class="flex flex-col gap-4 rounded-2xl border border-line bg-surface p-4 shadow-card sm:rounded-3xl sm:px-5 lg:flex-row lg:items-center lg:justify-between">

        {{-- Empresa + fecha --}}
        <div class="flex min-w-0 items-center gap-3">
            <span
                class="relative flex size-9 shrink-0 items-center justify-center rounded-xl border border-brand-200 bg-brand-50 text-xs font-bold text-brand-800">
                {{ $tenant?->name ? mb_strtoupper(mb_substr(trim($tenant->name), 0, 2)) : '—' }}
                <span @class([
                    'absolute -bottom-0.5 -right-0.5 size-2.5 rounded-full ring-2 ring-surface',
                    'bg-emerald-500' => $tenant?->name,
                    'bg-amber-400' => !$tenant?->name,
                ])></span>
            </span>

            <div class="min-w-0">
                <h2 class="truncate text-sm font-semibold tracking-tight">
                    {{ $tenant?->name ?? 'Sin empresa activa' }}
                </h2>
                <time datetime="{{ now()->toDateString() }}" class="block text-xs tabular-nums text-muted">
                    {{ str(now()->translatedFormat('l, d M Y'))->ucfirst() }}
                </time>
            </div>
        </div>

        {{-- Botones --}}
        @if (count($quickActions) > 0)
            <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center lg:shrink-0 lg:justify-end">
                @foreach ($quickActions as $action)
                    <a href="{{ $action['route'] }}" wire:navigate wire:key="quick-{{ $action['label'] }}"
                        @class([
                            'btn group min-w-0 justify-center gap-2 transition-transform active:scale-[0.98]',
                            'btn-primary' => $action['primary'],
                            'btn-outline' => !$action['primary'],
                            'col-span-2 sm:col-span-1' =>
                                count($quickActions) % 2 === 1 && $loop->first,
                        ])>
                        <svg class="size-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="{{ $action['icon'] }}" />
                        </svg>
                        <span class="truncate">{{ $action['label'] }}</span>
                        <svg class="hidden size-3.5 shrink-0 opacity-60 transition-transform duration-200 group-hover:translate-x-0.5 sm:block"
                            fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M5 12h14m-5-5 5 5-5 5" />
                        </svg>
                    </a>
                @endforeach
            </div>
        @endif
    </section>


    {{-- ============================================================================
        Resumen del día
    ============================================================================ --}}
    <section aria-labelledby="stats-heading" class="grid gap-3 sm:gap-4">

        <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end sm:gap-4">
            <div class="min-w-0">
                <p class="eyebrow">Resumen de hoy</p>
                <h2 id="stats-heading" class="mt-1 text-lg font-semibold tracking-tight text-ink sm:text-xl">
                    {{ $isSuperior ? 'Recaudación total del día' : 'Mis cobros del día' }}
                </h2>
            </div>

            <span
                class="inline-grid max-w-full grid-cols-[auto_minmax(0,1fr)] items-center gap-1.5 justify-self-start rounded-full border border-line bg-surface px-2.5 py-1 text-xs font-medium text-muted sm:justify-self-end">
                <span class="size-1.5 rounded-full {{ $isSuperior ? 'bg-brand-500' : 'bg-mint-400' }}"></span>
                <span class="truncate">
                    {{ $isSuperior ? 'Vista global · todos los vendedores' : 'Vista personal · solo tus cobros' }}
                </span>
            </span>
        </div>


        {{-- KPI principal --}}
        <article
            class="relative isolate grid gap-6 overflow-hidden rounded-3xl bg-ink p-5 text-white shadow-card sm:p-7">
            <div class="pointer-events-none absolute -right-20 -top-24 size-64 rounded-full bg-brand-500/25 blur-3xl">
            </div>
            <div class="pointer-events-none absolute -bottom-24 -left-16 size-56 rounded-full bg-mint-400/10 blur-3xl">
            </div>

            {{-- Monto + tasa --}}
            <div class="relative grid gap-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start sm:gap-6">
                <div class="min-w-0">
                    <p class="text-[11px] font-semibold uppercase tracking-widest text-white/50">
                        {{ $isSuperior ? 'Recaudación aceptada hoy' : 'Mis cobros aceptados hoy' }}
                    </p>

                    <div class="mt-2 grid gap-1">
                        @forelse ($collectionSummary as $row)
                            <p wire:key="kpi-{{ $row->currency }}"
                                class="grid grid-cols-[auto_minmax(0,1fr)] items-baseline gap-2">
                                <span class="text-sm font-semibold text-white/50">{{ $row->currency }}</span>
                                <span
                                    class="text-2xl font-semibold tracking-tight tabular-nums [overflow-wrap:anywhere] sm:text-4xl">
                                    {{ $money($row->accepted_total) }}
                                </span>
                            </p>
                        @empty
                            <p class="text-2xl font-semibold text-white/30 sm:text-4xl">—</p>
                        @endforelse
                    </div>

                    <p class="mt-2 text-xs text-white/50">
                        {{ $num($todayTotalCount) }} operaciones registradas
                    </p>
                </div>

                <div
                    class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-3 rounded-2xl bg-white/[0.06] px-4 py-3 ring-1 ring-inset ring-white/10 sm:grid-cols-1 sm:gap-0.5">
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-white/50">Tasa de aprobación</p>
                    <p class="text-2xl font-semibold tabular-nums">
                        {{ $approvalRate !== null ? $approvalRate . '%' : '—' }}
                    </p>
                </div>
            </div>

            {{-- Distribución por estado --}}
            <div class="relative grid gap-4">
                @if ($todayTotalCount > 0)
                    <div class="flex h-1.5 overflow-hidden rounded-full bg-white/10" role="img"
                        aria-label="Distribución de cobros por estado">
                        @foreach ($statusSegments as $segment)
                            @if ($segment['count'] > 0)
                                <div wire:key="seg-{{ $segment['label'] }}" class="{{ $segment['color'] }}"
                                    style="flex: {{ $segment['count'] }} 1 0%"></div>
                            @endif
                        @endforeach
                    </div>
                @endif

                <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    @foreach ($statusSegments as $segment)
                        <div wire:key="legend-{{ $segment['label'] }}"
                            class="min-w-0 rounded-xl bg-white/[0.05] px-3 py-2.5 ring-1 ring-inset ring-white/10">
                            <dt
                                class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-1.5 text-[11px] text-white/60">
                                <span class="size-1.5 rounded-full {{ $segment['color'] }}"></span>
                                <span class="truncate">{{ $segment['label'] }}</span>
                            </dt>
                            <dd class="mt-1 text-lg font-semibold tabular-nums">
                                {{ $num($segment['count']) }}
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </article>


        {{-- ============================================================================
            Comparativa hoy vs. ayer + recibos
        ============================================================================ --}}
        <article class="card grid gap-5 p-4 sm:p-6">

            <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center sm:gap-4">
                <div class="min-w-0">
                    <p class="stat-label">Comparativa diaria</p>
                    <h3 class="mt-1 text-sm font-semibold tracking-tight text-ink sm:text-base">
                        Recaudado hoy vs. ayer
                    </h3>
                </div>

                <span
                    class="inline-grid max-w-full grid-cols-[auto_minmax(0,1fr)] items-center gap-1.5 justify-self-start rounded-full border border-line bg-surface px-2.5 py-1 text-[11px] font-medium text-muted sm:justify-self-end">
                    <span class="size-1.5 rounded-full bg-mint-400"></span>
                    <span class="truncate">Corte {{ now()->format('H:i') }}</span>
                </span>
            </div>

            <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_16rem]">

                {{-- Tabla por moneda --}}
                <div class="grid min-w-0 gap-2">
                    <div
                        class="hidden grid-cols-[minmax(0,1fr)_auto_auto_auto] gap-3 px-3 text-[10px] font-semibold uppercase tracking-wider text-muted sm:grid">
                        <span>Moneda</span>
                        <span class="text-right">Hoy</span>
                        <span class="text-right">Ayer</span>
                        <span class="text-right">Δ</span>
                    </div>

                    @forelse ($currencies as $currency)
                        @php
                            $todayValue = (float) ($todayByCurrency[$currency] ?? 0);
                            $yesterdayValue = (float) ($yesterdayByCurrency[$currency] ?? 0);
                            $delta =
                                $yesterdayValue > 0 ? (($todayValue - $yesterdayValue) / $yesterdayValue) * 100 : null;
                            $positive = $delta === null || $delta >= 0;
                        @endphp

                        <div wire:key="cmp-{{ $currency }}"
                            class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 rounded-xl border border-line bg-surface/60 px-3 py-2.5 sm:grid-cols-[minmax(0,1fr)_auto_auto_auto]">
                            <p class="min-w-0 truncate text-xs font-semibold text-ink sm:text-sm">
                                {{ $currency }}
                            </p>

                            <p
                                class="min-w-0 text-right text-sm font-semibold tabular-nums text-ink [overflow-wrap:anywhere]">
                                <span
                                    class="mr-1 text-[10px] font-medium uppercase text-muted sm:hidden">Hoy</span>{{ $money($todayValue) }}
                            </p>

                            <p
                                class="min-w-0 text-left text-sm tabular-nums text-muted [overflow-wrap:anywhere] sm:text-right">
                                <span
                                    class="mr-1 text-[10px] font-medium uppercase text-muted sm:hidden">Ayer</span>{{ $money($yesterdayValue) }}
                            </p>

                            <div class="justify-self-end">
                                @if ($yesterdayValue > 0)
                                    <span
                                        class="inline-grid place-items-center rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums ring-1 ring-inset {{ $positive ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : 'bg-rose-50 text-rose-700 ring-rose-200' }}">
                                        {{ ($positive ? '+' : '') . number_format($delta, 1, ',', '.') . '%' }}
                                    </span>
                                @elseif ($todayValue > 0)
                                    <span
                                        class="inline-grid place-items-center rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-semibold text-brand-700 ring-1 ring-inset ring-brand-200">
                                        Nuevo
                                    </span>
                                @else
                                    <span class="text-xs text-muted">—</span>
                                @endif
                            </div>
                        </div>
                    @empty
                        <div
                            class="rounded-xl border border-dashed border-line px-3 py-6 text-center text-sm text-muted">
                            Sin datos para comparar todavía.
                        </div>
                    @endforelse
                </div>

                {{-- Recibos generados --}}
                <div
                    class="grid min-w-0 content-start gap-3 rounded-2xl bg-brand-50 p-4 ring-1 ring-inset ring-brand-200">
                    <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-brand-800">
                            Recibos generados
                        </p>

                        <svg class="size-4 text-brand-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M6 2h12v18l-3-2-3 2-3-2-3 2V2Zm3 6h6m-6 4h6" />
                        </svg>
                    </div>

                    <p class="text-3xl font-semibold tracking-tight tabular-nums text-ink sm:text-4xl">
                        {{ $num($receiptsToday) }}
                    </p>

                    <p class="text-xs text-muted">
                        Comprobantes emitidos hoy.

                        @if ($receiptsYesterday > 0)
                            @if ($receiptsDiff === 0)
                                <span class="text-muted">Sin cambio vs. ayer.</span>
                            @else
                                <span class="{{ $receiptsDiff > 0 ? 'text-emerald-700' : 'text-rose-700' }}">
                                    {{ $receiptsDiff > 0 ? '+' : '-' }}{{ $num(abs($receiptsDiff)) }} vs. ayer.
                                </span>
                            @endif
                        @endif
                    </p>

                    <div class="h-1 overflow-hidden rounded-full bg-brand-200" role="img"
                        aria-label="Recibos de hoy frente a ayer">
                        <div class="h-full rounded-full bg-brand-500" style="width: {{ $receiptsPct }}%"></div>
                    </div>

                    <p class="text-[11px] tabular-nums text-muted">
                        Ayer: {{ $num($receiptsYesterday) }}
                    </p>
                </div>
            </div>
        </article>


        @if ($isSuperior)
            <div class="grid gap-3 sm:grid-cols-2">
                <article class="card grid grid-cols-[auto_minmax(0,1fr)] items-start gap-4 p-4 sm:p-5">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-amber-50 text-amber-700 ring-1 ring-inset ring-amber-200">
                        <svg class="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M12 8v4l3 3m6-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                        </svg>
                    </span>

                    <div class="min-w-0">
                        <p class="stat-label">Cobros en revisión (todos)</p>

                        <div class="mt-2 grid gap-1">
                            @forelse ($pendingSummary as $row)
                                <p wire:key="pending-{{ $row->currency }}"
                                    class="grid grid-cols-[auto_minmax(0,1fr)] items-baseline gap-x-1.5 text-lg font-semibold tabular-nums text-amber-700">
                                    <span class="text-xs font-medium text-muted">{{ $row->currency }}</span>
                                    <span class="[overflow-wrap:anywhere]">
                                        {{ $money($row->total) }}
                                        <span
                                            class="text-sm font-normal text-muted">({{ (int) $row->pending_count }})</span>
                                    </span>
                                </p>
                            @empty
                                <p class="text-lg font-semibold text-muted">—</p>
                            @endforelse
                        </div>
                    </div>
                </article>

                <article class="card grid grid-cols-[auto_minmax(0,1fr)] items-start gap-4 p-4 sm:p-5">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-200">
                        <svg class="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M7 11V7a5 5 0 0 1 10 0v4M5 11h14v10H5V11Z" />
                        </svg>
                    </span>

                    <div class="min-w-0">
                        <p class="stat-label">Arqueos pendientes de aprobación</p>
                        <p class="mt-2 text-2xl font-semibold tabular-nums text-ink">
                            {{ $num($cashSummary['counts'][\App\Enums\CashSessionStatus::Submitted->value] ?? 0) }}
                        </p>
                        <p class="mt-1 text-xs text-muted">Sesiones enviadas por los vendedores.</p>
                    </div>
                </article>
            </div>
        @endif


        @if ($isSuperior && $ranking->isNotEmpty())
            <article class="card grid gap-4 p-4 sm:gap-5 sm:p-6">
                <div class="grid gap-0.5 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center sm:gap-4">
                    <h3 class="text-sm font-semibold text-ink">Ranking de vendedores</h3>
                    <span class="text-xs text-muted">Recaudación aceptada hoy · Top {{ $ranking->count() }}</span>
                </div>

                <ol class="grid gap-4 sm:gap-5">
                    @foreach ($ranking as $index => $row)
                        @php
                            $sellerName = $row->seller?->name ?? '—';
                            $barWidth = $rankingMax > 0 ? (int) round(($row->total_amount * 100) / $rankingMax) : 0;
                        @endphp

                        <li wire:key="rank-{{ $row->seller_user_id }}"
                            class="grid grid-cols-[1.25rem_2.25rem_minmax(0,1fr)] items-center gap-x-3 sm:gap-x-4">
                            <span
                                class="text-xs font-semibold tabular-nums {{ $index === 0 ? 'text-brand-700' : 'text-muted' }}">
                                {{ sprintf('%02d', $index + 1) }}
                            </span>

                            <span
                                class="flex size-9 items-center justify-center rounded-full text-[11px] font-bold ring-1 {{ $index === 0 ? 'bg-brand-500 text-white ring-brand-300' : 'bg-brand-50 text-brand-700 ring-brand-200' }}">
                                {{ $initials($sellerName) }}
                            </span>

                            <div class="grid min-w-0 gap-1.5">
                                <div class="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-3">
                                    <p class="truncate text-sm font-semibold text-ink">{{ $sellerName }}</p>
                                    <p class="text-sm font-semibold tabular-nums text-emerald-700">
                                        {{ $money($row->total_amount) }}
                                    </p>
                                </div>

                                <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-3">
                                    <div class="h-1 overflow-hidden rounded-full bg-black/[0.06]">
                                        <div class="h-full rounded-full bg-gradient-to-r from-brand-300 to-brand-500"
                                            style="width: {{ $barWidth }}%"></div>
                                    </div>
                                    <p class="text-[11px] tabular-nums text-muted">
                                        {{ (int) $row->collections_count }} cobros
                                    </p>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </article>
        @endif
    </section>
</div>
