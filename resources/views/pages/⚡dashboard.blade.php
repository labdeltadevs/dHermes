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

        $isSeller = $canOperate && !$canApprove;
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



    @php
        $tenantName = trim((string) ($tenant?->name ?? ''));
        $hasTenant = $tenantName !== '';
        $tenantInitials = $hasTenant ? mb_strtoupper(mb_substr($tenantName, 0, 2)) : '—';
        $quickActionCount = count($quickActions);
        $barDate = now();
    @endphp

    <section aria-label="Empresa y accesos directos"
        class="relative isolate overflow-hidden rounded-2xl border border-black/[0.07]
           bg-white shadow-[0_1px_3px_rgb(0_0_0/0.04)]">
        {{-- Sustrato decorativo --}}
        <div class="pointer-events-none absolute -right-16 -top-16 size-40 rounded-full
               bg-brand-500/[0.06] blur-3xl"
            aria-hidden="true"></div>
        <div class="pointer-events-none absolute -bottom-16 -left-16 size-36 rounded-full
               bg-emerald-400/[0.05] blur-3xl"
            aria-hidden="true"></div>

        <div class="relative flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5 px-3 py-2.5 sm:px-4">

            {{-- Empresa + fecha --}}
            <div class="flex min-w-0 flex-[1_1_13rem] items-center gap-2.5">
                <span @class([
                    'relative flex size-8 shrink-0 items-center justify-center rounded-lg
                                     text-[11px] font-bold tracking-tight ring-1 ring-inset',
                    'bg-brand-50 text-brand-700 ring-brand-600/10' => $hasTenant,
                    'bg-amber-50 text-amber-700 ring-amber-600/15' => !$hasTenant,
                ]) aria-hidden="true">
                    {{ $tenantInitials }}
                    <span @class([
                        'absolute -bottom-0.5 -right-0.5 size-2 rounded-full ring-2 ring-white',
                        'bg-emerald-500' => $hasTenant,
                        'bg-amber-400' => !$hasTenant,
                    ])></span>
                </span>

                <div class="min-w-0">
                    <h2 class="truncate text-[13px] font-semibold leading-tight tracking-tight text-ink sm:text-sm"
                        title="{{ $hasTenant ? $tenantName : 'Sin empresa activa' }}">
                        {{ $hasTenant ? $tenantName : 'Sin empresa activa' }}
                        @if ($hasTenant)
                            <span class="sr-only">(empresa activa)</span>
                        @endif
                    </h2>

                    <div class="mt-0.5 flex min-w-0 items-center gap-1 text-[11px] leading-tight text-muted">
                        <svg class="size-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                            stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0
                               012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25
                               2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18
                               0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5" />
                        </svg>
                        <time datetime="{{ $barDate->toDateString() }}" class="truncate tabular-nums">
                            {{ str($barDate->translatedFormat('l, d M Y'))->ucfirst() }}
                        </time>
                    </div>
                </div>
            </div>

            {{-- Accesos directos --}}
            @if ($quickActionCount > 0)
                <nav aria-label="Accesos directos"
                    class="grid w-full min-w-0 max-w-full grid-cols-2 gap-1.5
                       sm:flex sm:w-auto sm:flex-wrap sm:items-center">
                    @foreach ($quickActions as $action)
                        @php
                            $isPrimary = (bool) ($action['primary'] ?? false);
                        @endphp

                        <a href="{{ $action['route'] }}" wire:navigate wire:key="quick-{{ $action['label'] }}"
                            title="{{ $action['label'] }}" @class([
                                'group inline-flex h-9 min-w-0 max-w-full items-center justify-center
                                                         gap-1.5 rounded-lg border px-2.5 text-xs transition-all duration-150
                                                         active:scale-[0.98] focus-visible:outline-none focus-visible:ring-2
                                                         focus-visible:ring-brand-500 focus-visible:ring-offset-1
                                                         sm:h-8 sm:px-3',
                                'border-brand-800/20 bg-brand-700 font-semibold text-white
                                                         shadow-[0_1px_2px_rgb(0_0_0/0.08)] hover:bg-brand-800' => $isPrimary,
                                'border-black/[0.08] bg-white font-medium text-ink
                                                         shadow-[0_1px_2px_rgb(0_0_0/0.03)] hover:border-black/[0.15]
                                                         hover:bg-[#FAFAF8]' => !$isPrimary,
                                'col-span-2' => $quickActionCount % 2 === 1 && $loop->first,
                            ])>
                            <svg @class([
                                'size-3.5 shrink-0 transition-colors',
                                'text-white/90' => $isPrimary,
                                'text-muted group-hover:text-ink' => !$isPrimary,
                            ]) fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                stroke-width="1.8" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="{{ $action['icon'] }}" />
                            </svg>

                            <span class="truncate">{{ $action['label'] }}</span>

                            @if ($isPrimary)
                                <svg class="hidden size-3 shrink-0 opacity-75 transition-transform duration-150
                                       group-hover:translate-x-0.5 sm:block"
                                    fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"
                                    aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M13.5 4.5L21 12m0 0l-7.5 7.5M21 12H3" />
                                </svg>
                            @endif
                        </a>
                    @endforeach
                </nav>
            @endif

        </div>
    </section>


    <section aria-labelledby="stats-heading" class="grid gap-4 sm:gap-5">

        {{-- ══════════ Encabezado de sección ══════════ --}}
        {{-- <div class="flex flex-col gap-2.5 sm:flex-row sm:items-center sm:justify-between">

            <div class="flex min-w-0 items-center gap-2">
                <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-xl
                       border border-black/[0.06] bg-white text-brand-700
                       shadow-[0_1px_2px_rgb(0_0_0/0.03)]"
                    aria-hidden="true">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25
                           2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121
                           7.5v11.25m-18 0A2.25 2.25 0 005.25
                           21h13.5A2.25 2.25 0 0021 18.75m-18
                           0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25
                           2.25 0 0121 11.25v7.5" />
                    </svg>
                </span>

                <div class="min-w-0">
                    <p class="text-[10px] font-semibold uppercase tracking-[0.12em] text-muted">
                        Resumen de hoy
                    </p>

                    <h2 id="stats-heading" class="mt-0.5 text-base font-semibold tracking-tight text-ink sm:text-lg">
                        {{ $isSuperior ? 'Recaudación total del día' : 'Mis cobros del día' }}
                    </h2>
                </div>
            </div>

            <span
                class="inline-flex w-fit max-w-full items-center gap-1.5 rounded-full
                   border border-black/[0.07] bg-white px-2.5 py-1 text-[11px]
                   font-medium text-muted shadow-[0_1px_2px_rgb(0_0_0/0.03)]">
                <span class="size-1.5 shrink-0 rounded-full {{ $isSuperior ? 'bg-brand-500' : 'bg-emerald-400' }}"
                    aria-hidden="true"></span>

                <span class="truncate">
                    {{ $isSuperior ? 'Vista global · todos los vendedores' : 'Vista personal · solo tus cobros' }}
                </span>
            </span>
        </div> --}}

        {{-- Conserva aquí, sin cambios, el <article> del KPI principal de la propuesta anterior. --}}

        {{-- ══════════ Comparativa diaria + recibos ══════════ --}}
        @php
            $comparisonGrid = 'sm:grid-cols-[minmax(5rem,0.7fr)_minmax(6.5rem,1fr)_minmax(6.5rem,1fr)_4.75rem]';

            $receiptsBar = min(100, max(0, (float) $receiptsPct));

            $receiptsTone = match (true) {
                $receiptsYesterday <= 0 => 'bg-black/[0.04] text-muted ring-black/[0.06]',
                $receiptsDiff > 0 => 'bg-emerald-50 text-emerald-700 ring-emerald-600/15',
                $receiptsDiff < 0 => 'bg-rose-50 text-rose-700 ring-rose-600/15',
                default => 'bg-black/[0.04] text-muted ring-black/[0.06]',
            };

            $submittedCashSessions = $isSuperior
                ? (int) ($cashSummary['counts'][\App\Enums\CashSessionStatus::Submitted->value] ?? 0)
                : 0;
        @endphp

        <article
            class="min-w-0 overflow-hidden rounded-2xl border border-black/[0.07]
               bg-white shadow-[0_1px_3px_rgb(0_0_0/0.04)]">
            {{-- Encabezado --}}
            <header
                class="flex flex-wrap items-center justify-between gap-2
                   border-b border-black/[0.06] bg-[#FAFAF8]/70
                   px-4 py-3 sm:px-5">
                <div class="flex min-w-0 items-center gap-2.5">
                    <span
                        class="flex size-8 shrink-0 items-center justify-center rounded-lg
                           bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-600/10"
                        aria-hidden="true">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.5l4.5-4.5 4 4L21 3.5M16.5 3.5H21V8
                               M3 21h18" />
                        </svg>
                    </span>

                    <div class="min-w-0">
                        <p class="text-[10px] font-semibold uppercase tracking-[0.1em] text-muted">
                            Comparativa diaria
                        </p>
                        <h3 class="mt-0.5 truncate text-[13px] font-semibold text-ink sm:text-sm">
                            Recaudado hoy vs. ayer
                        </h3>
                    </div>
                </div>

                <span
                    class="inline-flex shrink-0 items-center gap-1.5 rounded-lg
                       border border-black/[0.06] bg-white px-2 py-1
                       text-[11px] font-medium tabular-nums text-muted">
                    <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"
                        aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round"
                            d="M12 6v6l4 2m6-2a10 10 0 11-20 0 10 10 0 0120 0z" />
                    </svg>

                    Corte {{ now()->format('H:i') }}
                </span>
            </header>

            <div class="grid min-w-0 gap-4 p-4 sm:p-5 lg:grid-cols-[minmax(0,1fr)_15.5rem] lg:gap-5">

                {{-- Comparativa por moneda --}}
                <div class="min-w-0">

                    {{-- Encabezados de escritorio --}}
                    <div
                        class="mb-1.5 hidden {{ $comparisonGrid }} gap-3 px-3.5
                           text-[10px] font-semibold uppercase tracking-wider text-muted sm:grid">
                        <span>Moneda</span>
                        <span class="text-right">Hoy</span>
                        <span class="text-right">Ayer</span>
                        <span class="text-right">Δ</span>
                    </div>

                    <div class="grid gap-2">
                        @forelse ($currencies as $currency)
                            @php
                                $todayValue = (float) ($todayByCurrency[$currency] ?? 0);
                                $yesterdayValue = (float) ($yesterdayByCurrency[$currency] ?? 0);

                                $delta =
                                    $yesterdayValue > 0
                                        ? (($todayValue - $yesterdayValue) / $yesterdayValue) * 100
                                        : null;

                                $deltaTone = match (true) {
                                    $delta === null => '',
                                    $delta > 0 => 'bg-emerald-50 text-emerald-700 ring-emerald-600/15',
                                    $delta < 0 => 'bg-rose-50 text-rose-700 ring-rose-600/15',
                                    default => 'bg-black/[0.04] text-muted ring-black/[0.06]',
                                };
                            @endphp

                            <div wire:key="cmp-{{ $currency }}"
                                class="grid min-w-0 grid-cols-2 items-center gap-x-3 gap-y-2.5
                                   rounded-xl border border-black/[0.06] bg-[#FAFAF8]/60
                                   p-3 transition-colors hover:border-black/[0.11]
                                   hover:bg-white sm:grid {{ $comparisonGrid }}
                                   sm:gap-3 sm:px-3.5 sm:py-3">
                                {{-- Moneda --}}
                                <div
                                    class="col-start-1 row-start-1 flex min-w-0 items-center gap-2
                                       sm:col-start-1">
                                    <span
                                        class="flex size-7 shrink-0 items-center justify-center
                                           rounded-lg border border-black/[0.06] bg-white
                                           text-muted shadow-[0_1px_1px_rgb(0_0_0/0.03)]"
                                        aria-hidden="true">
                                        <svg class="size-3.5" fill="none" viewBox="0 0 24 24"
                                            stroke="currentColor" stroke-width="1.7">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0115.797
                                               2.101c.727.198 1.453-.342 1.453-1.096V18.75
                                               M3.75 4.5v.75A.75.75 0 013 6h-.75m0 0v-.375
                                               c0-.621.504-1.125 1.125-1.125H20.25M2.25
                                               6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375
                                               c.621 0 1.125.504 1.125 1.125v9.75c0
                                               .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75
                                               0 00-.75.75v.75m0 0H3.75m0 0h-.375a1.125
                                               1.125 0 01-1.125-1.125V15m1.5 1.5v-.75A.75.75
                                               0 003 15h-.75M15 10.5a3 3 0 11-6 0 3 3 0 016 0z" />
                                        </svg>
                                    </span>

                                    <span class="truncate text-xs font-semibold text-ink sm:text-sm">
                                        {{ $currency }}
                                    </span>
                                </div>

                                {{-- Variación --}}
                                <div
                                    class="col-start-2 row-start-1 justify-self-end
                                       sm:col-start-4 sm:row-start-1">
                                    @if ($yesterdayValue > 0 && $delta !== null)
                                        <span
                                            class="inline-flex items-center gap-1 rounded-md px-1.5
                                               py-0.5 text-[11px] font-semibold tabular-nums
                                               ring-1 ring-inset {{ $deltaTone }}"
                                            title="Variación frente a ayer">
                                            @if ($delta > 0)
                                                <svg class="size-3" fill="none" viewBox="0 0 24 24"
                                                    stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18L9 11.25l4.306 4.307a11.95
                                                         11.95 0 015.814-5.519l2.74-1.22m0
                                                         0l-5.94-2.28m5.94 2.28l-2.28 5.941" />
                                                </svg>
                                            @elseif ($delta < 0)
                                                <svg class="size-3" fill="none" viewBox="0 0 24 24"
                                                    stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6L9 12.75l4.286 4.286a11.948
                                                         11.948 0 004.306-6.358l2.75-1.22m0
                                                         0l-5.94 2.28m5.94-2.28l-2.28-5.941" />
                                                </svg>
                                            @else
                                                <svg class="size-3" fill="none" viewBox="0 0 24 24"
                                                    stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                    <path stroke-linecap="round" d="M5 12h14" />
                                                </svg>
                                            @endif

                                            {{ $delta > 0 ? '+' : '' }}{{ number_format($delta, 1, ',', '.') }}%
                                        </span>
                                    @elseif ($todayValue > 0)
                                        <span
                                            class="inline-flex items-center gap-1 rounded-md
                                               bg-brand-50 px-1.5 py-0.5 text-[11px]
                                               font-semibold text-brand-700
                                               ring-1 ring-inset ring-brand-600/15">
                                            <svg class="size-3" fill="none" viewBox="0 0 24 24"
                                                stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5
                                                     4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5
                                                     4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5
                                                     4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5
                                                     4.5 0 00-3.09 3.09z" />
                                            </svg>
                                            Nuevo
                                        </span>
                                    @else
                                        <span class="text-xs text-muted">—</span>
                                    @endif
                                </div>

                                {{-- Hoy --}}
                                <div
                                    class="col-start-1 row-start-2 min-w-0
                                       sm:col-start-2 sm:row-start-1 sm:text-right">
                                    <span
                                        class="block text-[10px] font-medium uppercase tracking-wide text-muted sm:hidden">
                                        Hoy
                                    </span>
                                    <p class="mt-0.5 text-sm font-semibold tabular-nums text-ink
                                           [overflow-wrap:anywhere] sm:mt-0"
                                        title="{{ $currency }} {{ $money($todayValue) }}">
                                        {{ $money($todayValue) }}
                                    </p>
                                </div>

                                {{-- Ayer --}}
                                <div
                                    class="col-start-2 row-start-2 min-w-0 text-right
                                       sm:col-start-3 sm:row-start-1">
                                    <span
                                        class="block text-[10px] font-medium uppercase tracking-wide text-muted sm:hidden">
                                        Ayer
                                    </span>
                                    <p class="mt-0.5 text-sm tabular-nums text-muted
                                           [overflow-wrap:anywhere] sm:mt-0"
                                        title="{{ $currency }} {{ $money($yesterdayValue) }}">
                                        {{ $money($yesterdayValue) }}
                                    </p>
                                </div>
                            </div>

                        @empty
                            <div
                                class="flex flex-col items-center justify-center gap-2 rounded-xl
                                   border border-dashed border-black/[0.10] bg-[#FAFAF8]/50
                                   px-4 py-8 text-center">
                                <span
                                    class="flex size-9 items-center justify-center rounded-full
                                       bg-black/[0.04] text-muted"
                                    aria-hidden="true">
                                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                        stroke-width="1.7">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M3 13.5l4.5-4.5 4 4L21 3.5M3 21h18" />
                                    </svg>
                                </span>

                                <p class="text-sm font-medium text-ink">Sin datos para comparar</p>
                                <p class="text-xs text-muted">
                                    Los importes aparecerán cuando existan cobros registrados.
                                </p>
                            </div>
                        @endforelse
                    </div>
                </div>

                {{-- Recibos generados --}}
                <aside
                    class="relative min-w-0 overflow-hidden rounded-xl border
                       border-emerald-600/10 bg-emerald-50/60 p-4"
                    aria-labelledby="receipts-heading">
                    <div class="pointer-events-none absolute -right-10 -top-10 size-28
                           rounded-full bg-emerald-400/10 blur-2xl"
                        aria-hidden="true"></div>

                    <div class="relative">
                        <div class="flex items-center justify-between gap-2">
                            <h4 id="receipts-heading"
                                class="text-[11px] font-semibold uppercase tracking-[0.08em] text-emerald-800">
                                Recibos generados
                            </h4>

                            <span
                                class="flex size-7 items-center justify-center rounded-lg
                                   bg-white/80 text-emerald-700 ring-1 ring-inset ring-emerald-600/10"
                                aria-hidden="true">
                                <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                    stroke-width="1.8">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M6 2h12v18l-3-2-3 2-3-2-3 2V2Zm3 6h6m-6 4h6" />
                                </svg>
                            </span>
                        </div>

                        <p class="mt-3 text-3xl font-semibold leading-none tracking-tight tabular-nums text-ink">
                            {{ $num($receiptsToday) }}
                        </p>

                        <p class="mt-1.5 text-xs text-muted">
                            Comprobantes emitidos hoy.
                        </p>

                        @if ($receiptsYesterday > 0)
                            <div class="mt-3">
                                <span
                                    class="inline-flex items-center gap-1 rounded-md px-2 py-1
                                       text-[11px] font-medium ring-1 ring-inset {{ $receiptsTone }}">
                                    @if ($receiptsDiff > 0)
                                        <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                            stroke-width="2" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7" />
                                        </svg>
                                        +{{ $num(abs($receiptsDiff)) }} vs. ayer
                                    @elseif ($receiptsDiff < 0)
                                        <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                            stroke-width="2" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                                        </svg>
                                        -{{ $num(abs($receiptsDiff)) }} vs. ayer
                                    @else
                                        <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                            stroke-width="2" aria-hidden="true">
                                            <path stroke-linecap="round" d="M5 12h14" />
                                        </svg>
                                        Sin cambio vs. ayer
                                    @endif
                                </span>
                            </div>
                        @endif

                        <div class="mt-4">
                            <div class="mb-1.5 flex items-center justify-between gap-2 text-[10px] text-muted">
                                <span>Avance vs. ayer</span>
                                <span class="font-medium tabular-nums text-emerald-800">
                                    {{ $receiptsPct }}%
                                </span>
                            </div>

                            <div class="h-1.5 overflow-hidden rounded-full bg-emerald-600/10" role="progressbar"
                                aria-label="Recibos de hoy frente a ayer" aria-valuemin="0" aria-valuemax="100"
                                aria-valuenow="{{ $receiptsBar }}">
                                <div class="h-full rounded-full bg-emerald-500 transition-[width] duration-500"
                                    style="width: {{ $receiptsBar }}%"></div>
                            </div>

                            <p class="mt-1.5 text-[11px] tabular-nums text-muted">
                                Ayer: {{ $num($receiptsYesterday) }}
                            </p>
                        </div>
                    </div>
                </aside>
            </div>
        </article>

        {{-- ══════════ Indicadores operativos ══════════ --}}
        @if ($isSuperior)
            <div class="grid min-w-0 gap-3 sm:grid-cols-2 sm:gap-4">

                {{-- Cobros en revisión --}}
                <article
                    class="flex min-w-0 flex-col overflow-hidden rounded-2xl
                       border border-black/[0.07] bg-white
                       shadow-[0_1px_3px_rgb(0_0_0/0.04)]">
                    <header
                        class="flex items-center gap-2.5 border-b border-black/[0.06]
                           bg-[#FAFAF8]/70 px-4 py-3">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg
                               bg-amber-50 text-amber-700 ring-1 ring-inset ring-amber-600/15"
                            aria-hidden="true">
                            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                stroke-width="1.8">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="M12 6v6l4 2m6-2a10 10 0 11-20 0 10 10 0 0120 0z" />
                            </svg>
                        </span>

                        <div class="min-w-0">
                            <h3 class="truncate text-[13px] font-semibold text-ink sm:text-sm">
                                Cobros en revisión
                            </h3>
                            <p class="mt-0.5 text-[11px] text-muted">Todos los vendedores</p>
                        </div>
                    </header>

                    <div class="flex-1 px-4 py-2">
                        @forelse ($pendingSummary as $row)
                            <div wire:key="pending-{{ $row->currency }}"
                                class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5
                                   py-2.5 {{ !$loop->first ? 'border-t border-black/[0.06]' : '' }}">
                                <div class="flex min-w-0 items-baseline gap-2">
                                    <span
                                        class="shrink-0 rounded-md bg-black/[0.05] px-1.5 py-0.5
                                           text-[10px] font-semibold uppercase tracking-wide text-muted">
                                        {{ $row->currency }}
                                    </span>

                                    <span
                                        class="min-w-0 text-lg font-semibold tracking-tight
                                           tabular-nums text-amber-700 [overflow-wrap:anywhere]">
                                        {{ $money($row->total) }}
                                    </span>
                                </div>

                                <span
                                    class="shrink-0 rounded-md bg-amber-50 px-2 py-0.5
                                       text-[11px] font-medium tabular-nums text-amber-800
                                       ring-1 ring-inset ring-amber-600/15">
                                    {{ (int) $row->pending_count }} por revisar
                                </span>
                            </div>

                        @empty
                            <div class="flex min-h-20 items-center justify-center gap-2 text-center">
                                <svg class="size-4 text-emerald-600" fill="none" viewBox="0 0 24 24"
                                    stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <p class="text-sm text-muted">Sin cobros en revisión</p>
                            </div>
                        @endforelse
                    </div>
                </article>

                {{-- Arqueos pendientes --}}
                <article
                    class="flex min-w-0 flex-col overflow-hidden rounded-2xl
                       border border-black/[0.07] bg-white
                       shadow-[0_1px_3px_rgb(0_0_0/0.04)]">
                    <header
                        class="flex items-center gap-2.5 border-b border-black/[006]
                           bg-[#FAFAF8]/70 px-4 py-3">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg
                               bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-600/10"
                            aria-hidden="true">
                            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                stroke-width="1.7">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0
                                     012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1
                                     0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                        </span>

                        <div class="min-w-0">
                            <h3 class="truncate text-[13px] font-semibold text-ink sm:text-sm">
                                Arqueos por aprobar
                            </h3>
                            <p class="mt-0.5 text-[11px] text-muted">Sesiones enviadas</p>
                        </div>
                    </header>

                    <div class="flex flex-1 flex-col justify-center p-4">
                        <div class="flex items-end justify-between gap-3">
                            <div>
                                <p class="text-3xl font-semibold leading-none tracking-tight tabular-nums text-ink">
                                    {{ $num($submittedCashSessions) }}
                                </p>
                                <p class="mt-2 text-xs leading-relaxed text-muted">
                                    Pendientes de aprobación.
                                </p>
                            </div>

                            <span
                                class="inline-flex size-9 items-center justify-center rounded-full
                                   {{ $submittedCashSessions > 0 ? 'bg-amber-50 text-amber-700' : 'bg-emerald-50 text-emerald-700' }}"
                                aria-hidden="true">
                                @if ($submittedCashSessions > 0)
                                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                        stroke-width="1.8">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M12 6v6l4 2m6-2a10 10 0 11-20 0 10 10 0 0120 0z" />
                                    </svg>
                                @else
                                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                        stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M4.5 12.75l6 6 9-13.5" />
                                    </svg>
                                @endif
                            </span>
                        </div>
                    </div>
                </article>
            </div>
        @endif

        {{-- ══════════ Ranking de vendedores ══════════ --}}
        @if ($isSuperior && $ranking->isNotEmpty())
            <article
                class="min-w-0 overflow-hidden rounded-2xl border border-black/[0.07]
                   bg-white shadow-[0_1px_3px_rgb(0_0_0/0.04)]">
                <header
                    class="flex flex-wrap items-center justify-between gap-2
                       border-b border-black/[0.06] bg-[#FAFAF8]/70
                       px-4 py-3 sm:px-5">
                    <div class="flex min-w-0 items-center gap-2.5">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg
                               bg-amber-50 text-amber-700 ring-1 ring-inset ring-amber-600/15"
                            aria-hidden="true">
                            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                stroke-width="1.7">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 18.75h-9m9 0a3 3 0 013 3h-15a3 3 0
                                     013-3m9 0v-3.375c0-.621-.503-1.125-1.125-1.125h-.871
                                     M7.5 18.75v-3.375c0-.621.504-1.125
                                     1.125-1.125h.872m5.007 0H9.497m5.007
                                     0a7.454 7.454 0 01-.982-3.172M9.497
                                     14.25a7.454 7.454 0 00.981-3.172M5.25
                                     4.236c-.982.143-1.954.317-2.916.52A6.003
                                     6.003 0 007.73 9.728M5.25 4.236V4.5c0
                                     2.108.966 3.99 2.48 5.228M5.25 4.236V2.721
                                     C7.456 2.41 9.71 2.25 12 2.25c2.291 0
                                     4.545.16 6.75.47v1.516M7.73
                                     9.728a6.726 6.726 0 002.748 1.35m8.272-6.842V4.5c0
                                     2.108-.966 3.99-2.48 5.228m2.48-5.492a46.32
                                     46.32 0 012.916.52 6.003 6.003 0 01-5.395
                                     4.972m0 0a6.726 6.726 0 01-2.749 1.35m0
                                     0a6.772 6.772 0 01-3.044 0" />
                            </svg>
                        </span>

                        <div class="min-w-0">
                            <h3 class="truncate text-[13px] font-semibold text-ink sm:text-sm">
                                Ranking de vendedores
                            </h3>
                            <p class="mt-0.5 text-[11px] text-muted">
                                Recaudación aceptada hoy
                            </p>
                        </div>
                    </div>

                    <span
                        class="inline-flex shrink-0 items-center rounded-lg
                           border border-black/[0.06] bg-white px-2 py-1
                           text-[11px] font-medium tabular-nums text-muted">
                        Top {{ $ranking->count() }}
                    </span>
                </header>

                <ol class="divide-y divide-black/[0.06] px-4 sm:px-5">
                    @foreach ($ranking as $index => $row)
                        @php
                            $sellerName = $row->seller?->name ?? '—';

                            $barWidth =
                                $rankingMax > 0
                                    ? min(100, max(0, (int) round(($row->total_amount * 100) / $rankingMax)))
                                    : 0;

                            $rankTone = match ($index) {
                                0 => 'bg-brand-50 text-brand-800 ring-brand-600/15',
                                1 => 'bg-slate-100 text-slate-600 ring-slate-500/10',
                                2 => 'bg-amber-50 text-amber-700 ring-amber-600/15',
                                default => 'bg-transparent text-muted ring-transparent',
                            };
                        @endphp

                        <li wire:key="rank-{{ $row->seller_user_id }}"
                            class="grid grid-cols-[1.5rem_2.5rem_minmax(0,1fr)]
                               items-center gap-x-2.5 py-3.5 sm:gap-x-3">
                            {{-- Posición --}}
                            <span
                                class="inline-flex h-6 min-w-6 items-center justify-center
                                   rounded-md text-[11px] font-semibold tabular-nums
                                   ring-1 ring-inset {{ $rankTone }}">
                                {{ sprintf('%02d', $index + 1) }}
                            </span>

                            {{-- Avatar --}}
                            <span
                                class="flex size-9 items-center justify-center rounded-full
                                   text-[11px] font-bold
                                   {{ $index === 0
                                       ? 'bg-brand-700 text-white shadow-sm'
                                       : 'bg-black/[0.045] text-ink/70 ring-1 ring-inset ring-black/[0.05]' }}"
                                aria-hidden="true">
                                {{ $initials($sellerName) }}
                            </span>

                            {{-- Información --}}
                            <div class="min-w-0">
                                <div class="flex min-w-0 items-baseline justify-between gap-3">
                                    <p class="min-w-0 truncate text-[13px] font-semibold text-ink sm:text-sm">
                                        {{ $sellerName }}
                                    </p>

                                    <p
                                        class="shrink-0 text-[13px] font-semibold tabular-nums
                                           text-emerald-700 sm:text-sm">
                                        {{ $money($row->total_amount) }}
                                    </p>
                                </div>

                                <div class="mt-1.5 flex items-center gap-3">
                                    <div class="h-1.5 min-w-0 flex-1 overflow-hidden rounded-full
                                           bg-black/[0.055]"
                                        role="img"
                                        aria-label="{{ $sellerName }}: {{ $barWidth }}% del máximo">
                                        <div class="h-full rounded-full transition-[width] duration-500
                                               {{ $index === 0 ? 'bg-brand-600' : 'bg-brand-400/75' }}"
                                            style="width: {{ $barWidth }}%"></div>
                                    </div>

                                    <p class="shrink-0 text-[11px] tabular-nums text-muted">
                                        {{ (int) $row->collections_count }}
                                        {{ (int) $row->collections_count === 1 ? 'cobro' : 'cobros' }}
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
