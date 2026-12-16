<?php

use App\Actions\Collection\AcceptCollection;
use App\Actions\Collection\CancelCollection;
use App\Actions\Collection\RegisterCollectionErpDocnum;
use App\Actions\Collection\RejectCollection;
use App\Enums\CollectionStatus;
use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\TenantUser;
use App\Models\User;
use App\Queries\CollectionQuery;
use App\Support\Verification\IssueVerificationCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Cobranzas')] class extends Component {
    use WithPagination;

    public string $search = '';

    public string $status = '';

    public string $sellerId = '';

    public string $currency = '';

    public string $from = '';

    public string $to = '';

    public string $pendingActionEventId = '';

    public string $erpDocnum = '';

    public bool $fundsReceived = false;

    public string $rejectionReason = '';

    public string $cancelEventId = '';

    public string $cancelReason = '';

    public string $feedback = '';

    public string $proofEventId = '';

    public string $proofUrl = '';

    public bool $proofIsImage = false;

    public function mount(): void
    {
        Gate::authorize('viewAny', CollectionEvent::class);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'sellerId', 'currency', 'from', 'to'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'status', 'sellerId', 'currency', 'from', 'to']);
        $this->resetPage();
    }

    public function openActionPanel(string $eventId): void
    {
        $user = auth()->user();
        $event = app(CollectionQuery::class)->for($user)->find($eventId);

        abort_if($event === null, 404);

        $isPending = $event->status === CollectionStatus::Pending;
        $isAwaitingDocnum = $event->status === CollectionStatus::Accepted && $event->erp_docnum === null;

        if (!$isPending && !$isAwaitingDocnum) {
            $this->addError('status', 'Esta cobranza ya no requiere revisión.');

            return;
        }

        Gate::authorize('accept', $event);

        $this->pendingActionEventId = $event->id;
        $this->erpDocnum = '';
        $this->fundsReceived = false;
        $this->rejectionReason = '';
        $this->resetValidation();
    }

    public function closeActionPanel(): void
    {
        $this->reset(['pendingActionEventId', 'erpDocnum', 'fundsReceived', 'rejectionReason']);
        $this->resetValidation();
    }

    public function acceptEvent(): void
    {
        $this->validate(['pendingActionEventId' => ['required', 'string']]);

        $user = auth()->user();
        $event = app(CollectionQuery::class)->for($user)->findOrFail($this->pendingActionEventId);

        $this->validate(
            [
                'erpDocnum' => ['required', 'string', 'max:32', 'regex:/^\d+$/', Rule::unique('collection_events', 'erp_docnum')->where(fn($query) => $query->where('tenant_id', $event->tenant_id))->ignore($event->id)],
                'fundsReceived' => ['accepted'],
            ],
            [
                'erpDocnum.required' => 'El DocNum del ERP es obligatorio.',
                'erpDocnum.regex' => 'El DocNum del ERP debe ser numérico.',
                'erpDocnum.unique' => 'El DocNum del ERP ya fue registrado en esta empresa.',
                'fundsReceived.accepted' => 'Debes confirmar la recepción del efectivo o comprobante.',
            ],
        );

        app(AcceptCollection::class)->handle($user, $event, $this->erpDocnum, $this->fundsReceived);

        $this->feedback = 'Cobranza aceptada.';
        $this->closeActionPanel();
        $this->resetPage();
    }

    public function registerDocnum(): void
    {
        $this->validate(['pendingActionEventId' => ['required', 'string']]);

        $user = auth()->user();
        $event = app(CollectionQuery::class)->for($user)->findOrFail($this->pendingActionEventId);

        app(RegisterCollectionErpDocnum::class)->handle($user, $event, $this->erpDocnum);

        $this->feedback = 'DocNum del ERP registrado.';
        $this->closeActionPanel();
        $this->resetPage();
    }

    public function rejectEvent(): void
    {
        $this->validate(
            [
                'pendingActionEventId' => ['required', 'string'],
                'rejectionReason' => ['required', 'string', 'max:1000'],
            ],
            [
                'rejectionReason.required' => 'El motivo del rechazo es obligatorio.',
            ],
        );

        $user = auth()->user();
        $event = app(CollectionQuery::class)->for($user)->findOrFail($this->pendingActionEventId);

        app(RejectCollection::class)->handle($user, $event, $this->rejectionReason);

        $this->feedback = 'Cobranza rechazada.';
        $this->closeActionPanel();
        $this->resetPage();
    }

    public function openCancelPanel(string $eventId): void
    {
        $user = auth()->user();
        $event = app(CollectionQuery::class)->for($user)->find($eventId);

        abort_if($event === null, 404);

        Gate::authorize('cancel', $event);

        $this->cancelEventId = $event->id;
        $this->cancelReason = '';
        $this->resetValidation();
    }

    public function closeCancelPanel(): void
    {
        $this->reset(['cancelEventId', 'cancelReason']);
        $this->resetValidation();
    }

    public function cancelEvent(): void
    {
        $this->validate(
            [
                'cancelEventId' => ['required', 'string'],
                'cancelReason' => ['required', 'string', 'max:1000'],
            ],
            [
                'cancelReason.required' => 'El motivo de la anulación es obligatorio.',
            ],
        );

        $user = auth()->user();
        $event = app(CollectionQuery::class)->for($user)->findOrFail($this->cancelEventId);

        app(CancelCollection::class)->handle($user, $event, $this->cancelReason);

        $this->feedback = 'Cobranza anulada.';
        $this->closeCancelPanel();
        $this->resetPage();
    }

    public function issueComprobante(string $eventId): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $event = app(CollectionQuery::class)->for($user)->findOrFail($eventId);

        $code = app(IssueVerificationCode::class)->handle($user, $event);

        $this->redirect(route('verification.print', $code->code));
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
        $canCreate = $user->hasPermissionInTenant($tenantId, Permission::CollectionsCreate);
        $canCreateFlash = $user->hasPermissionInTenant($tenantId, Permission::CollectionsCreateFlash);
        $query = app(CollectionQuery::class);
        $filters = $this->filters();
        $actionEvent = $this->pendingActionEventId !== '' ? $query->for($user)->find($this->pendingActionEventId) : null;
        $cancelEvent = $this->cancelEventId !== '' ? $query->for($user)->find($this->cancelEventId) : null;
        $actionMode = $actionEvent?->status === CollectionStatus::Pending ? 'review' : 'docnum';

        return $this->view()->with([
            'events' => $query->filtered($user, $filters)->paginate(25)->onEachSide(1)->withQueryString(),
            'summary' => $query->summaryByCurrency($user, $filters),
            'isApprover' => $isApprover,
            'canCreate' => $canCreate,
            'canCreateFlash' => $canCreateFlash,
            'actionEvent' => $actionEvent,
            'actionMode' => $actionMode,
            'cancelEvent' => $cancelEvent,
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
                    ->values()
                : collect(),
            'currencies' => $query->for($user)->reorder()->select('currency')->distinct()->orderBy('currency')->pluck('currency'),
        ]);
    }

    /**
     * @return array{search: string, status: string, seller_user_id: string, currency: string, from: string, to: string}
     */
    private function filters(): array
    {
        return [
            'search' => $this->search,
            'status' => $this->status,
            'seller_user_id' => $this->sellerId,
            'currency' => $this->currency,
            'from' => $this->isDate($this->from) ? $this->from : '',
            'to' => $this->isDate($this->to) ? $this->to : '',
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
    $statusLabels = [
        'pending' => 'En revisión',
        'accepted' => 'Aceptado',
        'rejected' => 'Rechazado',
        'cancelled' => 'Anulado',
    ];
    $statusClasses = [
        'pending' => 'bg-amber-100 text-amber-800',
        'accepted' => 'bg-emerald-100 text-emerald-700',
        'rejected' => 'bg-rose-100 text-rose-700',
        'cancelled' => 'bg-neutral-200 text-neutral-700',
    ];
    $paymentLabels = collect(\App\Enums\PaymentMethod::cases())
        ->mapWithKeys(fn(\App\Enums\PaymentMethod $method): array => [$method->value => $method->label()])
        ->all();
    $kindLabels = [
        'full' => 'Total',
        'partial' => 'Parcial',
    ];
    $hasFilters =
        $search !== '' || $status !== '' || $sellerId !== '' || $currency !== '' || $from !== '' || $to !== '';
@endphp

<div class="space-y-5 sm:space-y-6">
    @php
        $hasCreateActions = $canCreateFlash || $canCreate;
        $bothCreateActions = $canCreateFlash && $canCreate;
    @endphp

    <section aria-labelledby="collections-page-heading"
        class="relative isolate overflow-hidden rounded-2xl border border-black/[0.07]
           bg-white px-3 py-2.5 shadow-[0_1px_3px_rgb(0_0_0/0.04)] sm:px-4 sm:py-3">
        {{-- Sustrato decorativo --}}
        <div class="pointer-events-none absolute -right-16 -top-16 size-44 rounded-full
               bg-brand-500/[0.06] blur-3xl"
            aria-hidden="true"></div>
        <div class="pointer-events-none absolute -bottom-16 -left-16 size-36 rounded-full
               bg-emerald-400/[0.05] blur-3xl"
            aria-hidden="true"></div>

        <div
            class="relative grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2.5 gap-y-2.5
               md:flex md:flex-wrap md:items-center md:gap-2">
            {{-- ══════════ Identidad del módulo ══════════ --}}
            <div class="flex min-w-0 items-center gap-2.5 md:mr-auto">
                <span
                    class="flex size-8 shrink-0 items-center justify-center rounded-lg
                       bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-600/10"
                    aria-hidden="true">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0115.797 2.101c.727.198
                           1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0
                           013 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25
                           M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375
                           c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125
                           1.125h-.375m1.5-1.5H21a.75.75 0 00-.75.75v.75m0 0H3.75m0
                           0h-.375a1.125 1.125 0 01-1.125-1.125V15m1.5 1.5v-.75A.75.75
                           0 003 15h-.75M15 10.5a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                </span>

                <div class="min-w-0">
                    <p class="truncate text-[10px] font-semibold uppercase leading-none tracking-[0.12em] text-muted">
                        Cartera y cobranzas
                    </p>
                    <h1 id="collections-page-heading"
                        class="mt-1 truncate text-[15px] font-semibold leading-tight tracking-tight text-ink sm:text-base">
                        Cobranzas
                    </h1>
                </div>
            </div>

            {{-- ══════════ Utilidades (Limpiar filtros + Reportes) ══════════ --}}
            <div class="flex shrink-0 items-center gap-1.5">
                @if ($hasFilters)
                    <button type="button" wire:click="clearFilters" wire:loading.attr="disabled"
                        wire:target="clearFilters" title="Limpiar filtros activos" aria-label="Limpiar filtros"
                        class="inline-flex h-8 items-center justify-center gap-1.5 rounded-lg
                           border border-rose-200/80 bg-rose-50/60 px-2 text-xs font-medium
                           text-rose-700 transition-all hover:border-rose-300 hover:bg-rose-50
                           active:scale-[0.98] focus-visible:outline-none focus-visible:ring-2
                           focus-visible:ring-brand-500 disabled:opacity-50 sm:px-2.5">
                        <svg wire:loading.remove wire:target="clearFilters" class="size-3.5 shrink-0" fill="none"
                            viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>

                        <svg wire:loading wire:target="clearFilters" class="size-3.5 shrink-0 animate-spin"
                            fill="none" viewBox="0 0 24 24" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="9" stroke="currentColor"
                                stroke-width="2.5" />
                            <path class="opacity-80" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                d="M12 3a9 9 0 019 9" />
                        </svg>

                        <span class="hidden sm:inline">Limpiar filtros</span>
                    </button>
                @endif

                <a href="{{ route('collections.report') }}" wire:navigate
                    class="group inline-flex h-8 items-center justify-center gap-1.5 rounded-lg
                       border border-black/[0.08] bg-white px-2.5 text-xs font-medium text-ink
                       shadow-[0_1px_2px_rgb(0_0_0/0.03)] transition-all
                       hover:border-black/[0.15] hover:bg-[#FAFAF8] active:scale-[0.98]
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 sm:px-3">
                    <svg class="size-3.5 shrink-0 text-muted transition-colors group-hover:text-brand-700"
                        fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 3v18h18M7 15l4-4 3 3 5-6" />
                    </svg>
                    <span>Reportes</span>
                </a>
            </div>

            {{-- ══════════ Acciones de registro (Flash + Regular) ══════════ --}}
            @if ($hasCreateActions)
                <span class="hidden h-5 w-px bg-black/[0.08] md:block" aria-hidden="true"></span>

                <div @class([
                    'col-span-2 grid gap-1.5 md:flex md:items-center md:gap-1.5',
                    'grid-cols-2' => $bothCreateActions,
                    'grid-cols-1' => !$bothCreateActions,
                ])>
                    @if ($canCreate)
                        <a href="{{ route('collections.create') }}" wire:navigate
                            class="inline-flex h-9 min-w-0 items-center justify-center gap-1.5
                               rounded-lg border border-brand-800/20 bg-brand-700 px-3 text-xs
                               font-semibold text-white shadow-[0_1px_2px_rgb(0_0_0/0.08)]
                               transition-all hover:bg-brand-800 active:scale-[0.98]
                               focus-visible:outline-none focus-visible:ring-2
                               focus-visible:ring-brand-500 focus-visible:ring-offset-1 md:h-8">
                            <svg class="size-3.5 shrink-0 text-white/90" fill="none" stroke="currentColor"
                                stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                            <span class="truncate">Cobro Regular</span>
                        </a>
                    @endif
                    @if ($canCreateFlash)
                        <a href="{{ route('collections.flash') }}" wire:navigate
                            class="group inline-flex h-9 min-w-0 items-center justify-center gap-1.5
                               rounded-lg border border-amber-500/25 bg-amber-50/50 px-3 text-xs
                               font-semibold text-ink shadow-[0_1px_2px_rgb(0_0_0/0.02)]
                               transition-all hover:border-amber-500/40 hover:bg-amber-50
                               active:scale-[0.98] focus-visible:outline-none focus-visible:ring-2
                               focus-visible:ring-brand-500 md:h-8">
                            <svg class="size-3.5 shrink-0 text-amber-600 transition-transform duration-150 group-hover:scale-110"
                                fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z" />
                            </svg>
                            <span class="truncate">Cobro Flash</span>
                        </a>
                    @endif
                </div>
            @endif
        </div>
    </section>

    @if ($feedback !== '')
        <div class="flex items-start justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"
            role="status">
            <span>{{ $feedback }}</span>

            <button type="button" wire:click="$set('feedback', '')"
                class="font-medium text-emerald-700 transition hover:text-emerald-900">
                Cerrar
            </button>
        </div>
    @endif

    @php
        // ── Resumen por estado ──
        $statusStats = [
            [
                'key' => 'pending',
                'label' => 'En revisión',
                'count' => (int) $summary->sum('pending_count'),
                'bar' => 'bg-amber-400',
                'box' => 'bg-amber-50 text-amber-700 ring-amber-600/15',
                'value' => 'text-amber-700',
                'icon' => 'M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z',
            ],
            [
                'key' => 'accepted',
                'label' => 'Aceptados',
                'count' => (int) $summary->sum('accepted_count'),
                'bar' => 'bg-emerald-500',
                'box' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/15',
                'value' => 'text-emerald-700',
                'icon' => 'M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
            ],
            [
                'key' => 'rejected',
                'label' => 'Rechazados',
                'count' => (int) $summary->sum('rejected_count'),
                'bar' => 'bg-rose-500',
                'box' => 'bg-rose-50 text-rose-700 ring-rose-600/15',
                'value' => 'text-rose-700',
                'icon' => 'M9.75 9.75l4.5 4.5m0-4.5l-4.5 4.5M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
            ],
            [
                'key' => 'cancelled',
                'label' => 'Anulados',
                'count' => (int) $summary->sum('cancelled_count'),
                'bar' => 'bg-neutral-400',
                'box' => 'bg-black/[0.04] text-neutral-600 ring-black/[0.06]',
                'value' => 'text-neutral-600',
                'icon' =>
                    'M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636',
            ],
        ];

        $statusTotal = array_sum(array_column($statusStats, 'count'));

        // ── Clases compartidas de los filtros ──
        $fLabel = 'mb-1 block text-[11px] font-medium text-muted';
        $fControl = 'h-10 w-full min-w-0 rounded-lg text-base md:h-9 md:text-[13px]';
        $fTargets = 'search,status,sellerId,currency,from,to';
    @endphp

    {{-- ══════════ Resumen por estado + total aceptado ══════════ --}}
    <section aria-labelledby="collections-summary-heading"
        class="min-w-0 overflow-hidden rounded-2xl border border-black/[0.07]
           bg-white shadow-[0_1px_3px_rgb(0_0_0/0.04)]">
        <header
            class="flex items-center justify-between gap-2 border-b border-black/[0.06]
               bg-[#FAFAF8]/70 px-3 py-2.5 sm:px-4">
            <div class="flex min-w-0 items-center gap-2.5">
                <span
                    class="flex size-8 shrink-0 items-center justify-center rounded-lg
                       bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-600/10"
                    aria-hidden="true">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7">
                        <path stroke-linecap="round" stroke-linejoin="round"
                            d="M10.5 6a7.5 7.5 0 107.5 7.5h-7.5V6z" />
                        <path stroke-linecap="round" stroke-linejoin="round"
                            d="M13.5 10.5H21A7.5 7.5 0 0013.5 3v7.5z" />
                    </svg>
                </span>

                <h2 id="collections-summary-heading"
                    class="min-w-0 truncate text-[13px] font-semibold text-ink sm:text-sm">
                    Resumen por estado
                </h2>
            </div>

            <span
                class="inline-flex shrink-0 items-center gap-1 rounded-lg border border-black/[0.06]
                   bg-white px-2 py-1 text-[11px] font-medium text-muted">
                <span class="font-semibold tabular-nums text-ink">
                    {{ number_format($statusTotal, 0, ',', '.') }}
                </span>
                {{ $statusTotal === 1 ? 'cobro' : 'cobros' }}
            </span>
        </header>

        <div class="grid min-w-0 gap-3 p-3 sm:p-4 lg:grid-cols-[minmax(0,1fr)_15.5rem]">

            {{-- Distribución + estados --}}
            <div class="min-w-0 space-y-2.5">

                @if ($statusTotal > 0)
                    <div class="flex h-1.5 overflow-hidden rounded-full bg-black/[0.06]
                           ring-1 ring-inset ring-black/[0.04]"
                        role="img" aria-label="Distribución de cobros por estado">
                        @foreach ($statusStats as $stat)
                            @if ($stat['count'] > 0)
                                <div wire:key="summary-seg-{{ $stat['key'] }}"
                                    class="{{ $stat['bar'] }} transition-[flex] duration-300 ease-out"
                                    style="flex: {{ $stat['count'] }} 1 0%"></div>
                            @endif
                        @endforeach
                    </div>
                @endif

                <dl class="grid grid-cols-2 gap-1.5 sm:grid-cols-4">
                    @foreach ($statusStats as $stat)
                        @php
                            $statPct = $statusTotal > 0 ? (int) round(($stat['count'] / $statusTotal) * 100) : 0;
                            $statActive = ($status ?? '') === $stat['key'];
                        @endphp

                        <div wire:key="summary-stat-{{ $stat['key'] }}" @class([
                            'min-w-0 rounded-lg border p-2.5 transition-colors',
                            'border-black/[0.06] bg-[#FAFAF8]/50 hover:border-black/[0.10] hover:bg-white' => !$statActive,
                            'border-brand-500/40 bg-brand-50/40 ring-1 ring-brand-500/20' => $statActive,
                        ])>
                            <dt class="flex items-center gap-1.5 text-[11px] font-medium text-muted">
                                <span
                                    class="inline-flex size-5 shrink-0 items-center justify-center
                                       rounded-md ring-1 ring-inset {{ $stat['box'] }}"
                                    aria-hidden="true">
                                    <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                        stroke-width="2.2">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="{{ $stat['icon'] }}" />
                                    </svg>
                                </span>

                                <span class="truncate">{{ $stat['label'] }}</span>

                                @if ($statActive)
                                    <span class="sr-only">(filtro activo)</span>
                                @endif
                            </dt>

                            <dd class="mt-1.5 flex items-baseline justify-between gap-1.5">
                                <span class="text-lg font-semibold leading-none tabular-nums {{ $stat['value'] }}">
                                    {{ number_format($stat['count'], 0, ',', '.') }}
                                </span>

                                <span class="text-[10px] tabular-nums text-muted">
                                    {{ $statPct }}%
                                </span>
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </div>

            {{-- Total aceptado --}}
            <aside aria-labelledby="collections-accepted-heading"
                class="min-w-0 rounded-xl border border-emerald-600/10 bg-emerald-50/60 px-3 py-2.5">
                <div class="flex items-center justify-between gap-2">
                    <h3 id="collections-accepted-heading"
                        class="text-[11px] font-semibold uppercase tracking-[0.08em] text-emerald-800">
                        Total aceptado
                    </h3>

                    <span
                        class="flex size-6 shrink-0 items-center justify-center rounded-md
                           bg-white/80 text-emerald-700 ring-1 ring-inset ring-emerald-600/10"
                        aria-hidden="true">
                        <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                            stroke-width="1.7">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0115.797 2.101c.727.198
                               1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0
                               013 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25
                               M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375
                               c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125
                               1.125h-.375m1.5-1.5H21a.75.75 0 00-.75.75v.75m0 0H3.75m0
                               0h-.375a1.125 1.125 0 01-1.125-1.125V15m1.5 1.5v-.75A.75.75
                               0 003 15h-.75M15 10.5a3 3 0 11-6 0 3 3 0 016 0z" />
                        </svg>
                    </span>
                </div>

                <div class="mt-1.5 divide-y divide-emerald-600/10">
                    @forelse ($summary as $row)
                        <div wire:key="summary-{{ $row->currency }}"
                            class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-0.5 py-1.5">
                            <span
                                class="shrink-0 rounded-md bg-white/80 px-1.5 py-0.5 text-[10px]
                                   font-semibold uppercase tracking-wide text-emerald-800
                                   ring-1 ring-inset ring-emerald-600/10">
                                {{ $row->currency }}
                            </span>

                            <span
                                class="ml-auto min-w-0 text-right text-base font-semibold tracking-tight
                                   tabular-nums text-ink [overflow-wrap:anywhere]"
                                title="{{ $row->currency }} {{ $money($row->accepted_total) }}">
                                {{ $money($row->accepted_total) }}
                            </span>
                        </div>
                    @empty
                        <p class="py-2 text-xs text-muted">Sin montos aceptados.</p>
                    @endforelse
                </div>
            </aside>
        </div>
    </section>

    {{-- ══════════ Filtros ══════════ --}}
    <section aria-labelledby="collections-filters-heading"
        class="min-w-0 overflow-hidden rounded-2xl border border-black/[0.07]
           bg-white shadow-[0_1px_3px_rgb(0_0_0/0.04)]">
        <header
            class="flex items-center justify-between gap-2 border-b border-black/[0.06]
               bg-[#FAFAF8]/70 px-3 py-2 sm:px-4">
            <div class="flex min-w-0 items-center gap-2.5">
                <span
                    class="flex size-8 shrink-0 items-center justify-center rounded-lg
                       bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-600/10"
                    aria-hidden="true">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                        stroke-width="1.7">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 7h9m4 0h3M4 17h3m4 0h9" />
                        <circle cx="15" cy="7" r="2" />
                        <circle cx="9" cy="17" r="2" />
                    </svg>
                </span>

                <h2 id="collections-filters-heading" class="text-[13px] font-semibold text-ink sm:text-sm">
                    Filtros
                </h2>

                @if ($hasFilters)
                    <span
                        class="inline-flex items-center gap-1.5 rounded-md bg-brand-50 px-1.5 py-0.5
                           text-[10px] font-semibold text-brand-800 ring-1 ring-inset ring-brand-600/15">
                        <span class="size-1.5 rounded-full bg-brand-500" aria-hidden="true"></span>
                        Activos
                    </span>
                @endif
            </div>

            <span wire:loading.delay wire:target="{{ $fTargets }}" role="status"
                class="shrink-0 text-[11px] font-medium text-muted">
                <span class="inline-flex items-center gap-1.5">
                    <svg class="size-3 motion-safe:animate-spin" fill="none" viewBox="0 0 24 24"
                        aria-hidden="true">
                        <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3"
                            class="opacity-20" />
                        <path d="M12 3a9 9 0 019 9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
                    </svg>
                    Actualizando…
                </span>
            </span>
        </header>

        <div class="grid grid-cols-2 gap-2.5 p-3 sm:p-4 md:flex md:flex-wrap md:items-end">

            {{-- Buscar --}}
            <div class="col-span-2 min-w-0 md:flex-[2_1_14rem]">
                <label for="collections-search" class="{{ $fLabel }}">Buscar</label>

                <div class="relative">
                    <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-muted"
                        aria-hidden="true">
                        <svg wire:loading.remove wire:target="search" class="size-4" fill="none"
                            viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                        </svg>

                        <svg wire:loading wire:target="search" class="size-4 motion-safe:animate-spin" fill="none"
                            viewBox="0 0 24 24">
                            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2.5"
                                class="opacity-20" />
                            <path d="M12 3a9 9 0 019 9" stroke="currentColor" stroke-width="2.5"
                                stroke-linecap="round" />
                        </svg>
                    </span>

                    <input id="collections-search" type="search" wire:model.live.debounce.400ms="search"
                        placeholder="Factura, cliente, DocNum" autocomplete="off"
                        class="input {{ $fControl }} pl-9">
                </div>
            </div>

            {{-- Estado --}}
            <div class="min-w-0 md:flex-[1_1_8rem]">
                <label for="collections-status" class="{{ $fLabel }}">Estado</label>
                <select id="collections-status" wire:model.live="status" class="select {{ $fControl }}">
                    <option value="">Todos</option>
                    <option value="pending">En revisión</option>
                    <option value="accepted">Aceptado</option>
                    <option value="rejected">Rechazado</option>
                    <option value="cancelled">Anulado</option>
                </select>
            </div>

            {{-- Vendedor --}}
            @if ($sellers->isNotEmpty())
                <div class="min-w-0 md:flex-[1_1_8rem]">
                    <label for="collections-seller" class="{{ $fLabel }}">Vendedor</label>
                    <select id="collections-seller" wire:model.live="sellerId" class="select {{ $fControl }}">
                        <option value="">Todos</option>
                        @foreach ($sellers as $seller)
                            <option wire:key="seller-option-{{ $seller->id }}" value="{{ $seller->id }}">
                                {{ $seller->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
            @endif

            {{-- Moneda (ocupa la fila completa en móvil si hay vendedor, para no dejar huecos) --}}
            <div @class([
                'min-w-0 md:flex-[1_1_8rem]',
                'col-span-2' => $sellers->isNotEmpty(),
            ])>
                <label for="collections-currency" class="{{ $fLabel }}">Moneda</label>
                <select id="collections-currency" wire:model.live="currency" class="select {{ $fControl }}">
                    <option value="">Todas</option>
                    @foreach ($currencies as $currencyOption)
                        <option wire:key="currency-option-{{ $currencyOption }}" value="{{ $currencyOption }}">
                            {{ $currencyOption }}
                        </option>
                    @endforeach
                </select>
            </div>

            {{-- Periodo --}}
            <div
                class="col-span-2 grid min-w-0
                   grid-cols-[repeat(auto-fit,minmax(min(100%,8.5rem),1fr))]
                   gap-2.5 md:flex-[2_1_18rem]">
                <div class="min-w-0">
                    <label for="collections-from" class="{{ $fLabel }}">Desde</label>
                    <input id="collections-from" type="date" wire:model.live="from"
                        class="input {{ $fControl }} tabular-nums">
                </div>

                <div class="min-w-0">
                    <label for="collections-to" class="{{ $fLabel }}">Hasta</label>
                    <input id="collections-to" type="date" wire:model.live="to"
                        class="input {{ $fControl }} tabular-nums">
                </div>
            </div>
        </div>
    </section>

    @if ($errors->has('status'))
        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
            {{ $errors->first('status') }}
        </div>
    @endif

    @if ($cancelEvent instanceof CollectionEvent)
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-ink/40 p-0 backdrop-blur-sm sm:items-center sm:p-4"
            role="dialog" aria-modal="true" aria-labelledby="cancel-panel-title" wire:click.self="closeCancelPanel"
            wire:keydown.escape.window="closeCancelPanel">
            <section id="cancel-panel"
                class="flex max-h-[92dvh] w-full max-w-xl flex-col overflow-hidden rounded-t-3xl border border-rose-200 bg-surface shadow-pop sm:rounded-3xl">
                <header class="flex items-start justify-between gap-3 border-b border-line px-5 py-4 sm:px-6">
                    <div>
                        <h2 id="cancel-panel-title" class="text-lg font-semibold text-ink">Anular cobranza</h2>
                        <p class="mt-1 text-sm text-muted">
                            La anulación deja el cobro fuera del flujo y queda registrada en la auditoría.
                        </p>
                    </div>

                    <button type="button" wire:click="closeCancelPanel"
                        class="text-sm font-medium text-muted transition hover:text-ink">
                        Cerrar
                    </button>
                </header>

                <div class="overflow-y-auto p-5 sm:p-6">
                    <dl class="grid gap-3 rounded-xl border border-line bg-surface p-4 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="text-xs font-medium text-muted">N° de cobranza</dt>
                            <dd class="mt-0.5 font-mono text-xs font-semibold text-ink">
                                {{ $cancelEvent->number_code ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">
                                {{ $cancelEvent->isBlock() ? 'Facturas' : 'Factura' }}</dt>
                            <dd class="mt-0.5 break-words font-semibold text-ink">
                                {{ $cancelEvent->blockInvoiceNumbers() ?: '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Cliente</dt>
                            <dd class="mt-0.5 font-semibold text-ink">
                                {{ $cancelEvent->invoice?->customer?->name ?? ($cancelEvent->flash_customer_name ?? '—') }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Monto</dt>
                            <dd class="mt-0.5 font-semibold text-ink">{{ $cancelEvent->currency }}
                                {{ $money($cancelEvent->amount) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Fecha de cobro</dt>
                            <dd class="mt-0.5 font-semibold text-ink">
                                {{ $cancelEvent->collected_on?->format('d/m/Y') ?? '—' }}</dd>
                        </div>
                    </dl>

                    <div class="mt-4">
                        <label for="cancel-reason" class="label">Motivo de la anulación</label>
                        <textarea id="cancel-reason" wire:model="cancelReason" rows="3"
                            placeholder="Explica por qué se anula el cobro" class="input"></textarea>

                        @error('cancelReason')
                            <p class="field-error">{{ $message }}</p>
                        @enderror

                        @unless ($isApprover)
                            <p class="mt-2 text-xs text-muted">Solo puedes anular cobros registrados el día de hoy.</p>
                        @endunless
                    </div>

                    <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button type="button" wire:click="closeCancelPanel" class="btn btn-outline">
                            Cancelar
                        </button>

                        <button type="button" wire:click="cancelEvent" wire:loading.attr="disabled"
                            class="btn btn-danger-soft">
                            Anular cobranza
                        </button>
                    </div>
                </div>
            </section>
        </div>
    @endif

    @if ($actionEvent instanceof CollectionEvent)
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-ink/40 p-0 backdrop-blur-sm sm:items-center sm:p-4"
            role="dialog" aria-modal="true" aria-labelledby="action-panel-title" wire:click.self="closeActionPanel"
            wire:keydown.escape.window="closeActionPanel">
            <section id="action-panel"
                class="flex max-h-[92dvh] w-full max-w-3xl flex-col overflow-hidden rounded-t-3xl border border-sky-200 bg-surface shadow-pop sm:rounded-3xl">
                <header class="flex items-start justify-between gap-3 border-b border-line px-5 py-4 sm:px-6">
                    <div>
                        <h2 id="action-panel-title" class="text-lg font-semibold text-ink">
                            {{ $actionMode === 'docnum' ? 'Registrar DocNum' : 'Revisar cobranza' }}</h2>
                        <p class="mt-1 text-sm text-muted">
                            @if ($actionMode === 'docnum')
                                Este cobro fue aceptado automáticamente. Cuando lo registres en el ERP, ingresa el
                                DocNum para conciliarlo.
                            @else
                                Verifica los datos y confirma la entrega física. Registra el cobro en el ERP y luego
                                ingresa el
                                DocNum para aceptarlo.
                            @endif
                        </p>
                    </div>

                    <button type="button" wire:click="closeActionPanel"
                        class="text-sm font-medium text-muted transition hover:text-ink">
                        Cerrar
                    </button>
                </header>

                <div class="overflow-y-auto p-5 sm:p-6">
                    <dl
                        class="grid gap-3 rounded-xl border border-line bg-surface p-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        <div class="sm:col-span-2 lg:col-span-3">
                            <dt class="text-xs font-medium text-muted">N° de cobranza</dt>
                            <dd class="mt-1 flex items-center gap-2" x-data="{ copied: false }">
                                <code
                                    class="rounded-lg border border-line bg-canvas px-3 py-1.5 font-mono text-base font-semibold tracking-tight text-ink">{{ $actionEvent->number_code ?? '—' }}</code>
                                @if ($actionEvent->number_code)
                                    <button type="button"
                                        x-on:click="navigator.clipboard.writeText('{{ $actionEvent->number_code }}'); copied = true; setTimeout(() => copied = false, 1500)"
                                        class="inline-flex items-center gap-1 rounded-lg border border-line px-2.5 py-1.5 text-xs font-semibold text-muted transition hover:bg-black/[0.03] hover:text-ink">
                                        <svg class="size-3.5" fill="none" stroke="currentColor"
                                            stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                d="M15.75 17.25v3.375c0 .621-.504 1.125-1.125 1.125h-9.75a1.125 1.125 0 0 1-1.125-1.125V7.875c0-.621.504-1.125 1.125-1.125H6.75a9.06 9.06 0 0 1 1.5.124m7.5 10.376h3.375c.621 0 1.125-.504 1.125-1.125V11.25c0-4.46-3.243-8.161-7.5-8.876a9.06 9.06 0 0 0-1.5-.124H9.375c-.621 0-1.125.504-1.125 1.125v3.5m7.5 10.375H9.375a1.125 1.125 0 0 1-1.125-1.125v-9.25m12 6.625v-1.875a3.375 3.375 0 0 0-3.375-3.375h-1.5a1.125 1.125 0 0 1-1.125-1.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H9.75" />
                                        </svg>
                                        <span x-show="!copied">Copiar</span>
                                        <span x-show="copied" x-cloak>Copiado</span>
                                    </button>
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">
                                {{ $actionEvent->isBlock() ? 'Facturas' : 'Factura' }}</dt>
                            <dd class="mt-0.5 break-words font-semibold text-ink">
                                {{ $actionEvent->blockInvoiceNumbers() ?: '—' }}</dd>
                            <dd class="font-mono text-[11px] text-black/40">
                                {{ $actionEvent->isBlock() ? $actionEvent->blockInvoiceCount() . ' facturas del bloque' : $actionEvent->invoice?->docentry ?? ($actionEvent->isFlash() ? 'Cobro flash' : '—') }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Cliente</dt>
                            <dd class="mt-0.5 font-semibold text-ink">
                                {{ $actionEvent->invoice?->customer?->name ?? ($actionEvent->flash_customer_name ?? '—') }}
                            </dd>
                            <dd class="font-mono text-[11px] text-black/40">
                                {{ $actionEvent->invoice?->customer?->cardcode ?? ($actionEvent->flash_cardcode ?? '—') }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Vendedor</dt>
                            <dd class="mt-0.5 font-semibold text-ink">{{ $actionEvent->seller?->name ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Monto</dt>
                            <dd class="mt-0.5 font-semibold text-ink">{{ $actionEvent->currency }}
                                {{ $money($actionEvent->amount) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Fecha de cobro</dt>
                            <dd class="mt-0.5 font-semibold text-ink">
                                {{ $actionEvent->collected_on?->format('d/m/Y') ?? '—' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Método</dt>
                            <dd class="mt-0.5 font-semibold text-ink">
                                {{ $paymentLabels[$actionEvent->payment_method->value] ?? $actionEvent->payment_method->value }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Tipo</dt>
                            <dd class="mt-0.5 font-semibold text-ink">
                                {{ $kindLabels[$actionEvent->kind->value] ?? $actionEvent->kind->value }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted">Voucher</dt>
                            <dd class="mt-0.5 font-semibold text-ink">{{ $actionEvent->voucher_code ?? '—' }}</dd>
                        </div>
                        <div class="sm:col-span-2 lg:col-span-1">
                            <dt class="text-xs font-medium text-muted">Comprobante adjunto</dt>
                            <dd class="mt-0.5">
                                @if ($actionEvent->proof_path)
                                    <button type="button" wire:click="openProof('{{ $actionEvent->id }}')"
                                        class="font-semibold text-brand-700 hover:text-brand-800">
                                        Ver comprobante
                                    </button>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </dd>
                        </div>
                        @if ($actionEvent->notes)
                            <div class="sm:col-span-2 lg:col-span-3">
                                <dt class="text-xs font-medium text-muted">Notas</dt>
                                <dd class="mt-0.5 text-ink">{{ $actionEvent->notes }}</dd>
                            </div>
                        @endif
                    </dl>

                    @if ($actionMode === 'docnum')
                        <div class="mt-5 rounded-xl border border-sky-200 bg-sky-50/60 p-4">
                            <h3 class="text-sm font-semibold text-ink">Registrar DocNum del ERP</h3>
                            <p class="mt-1 text-xs text-muted">
                                Ingresa el DocNum con el que quedó registrado este cobro en SAP. No cambia el estado del
                                cobro.
                            </p>

                            <div class="mt-3">
                                <label for="erp-docnum" class="label">DocNum ERP</label>
                                <input id="erp-docnum" type="text" inputmode="numeric" wire:model="erpDocnum"
                                    placeholder="Ej. 100341331" class="input" autocomplete="off">

                                @error('erpDocnum')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror

                                @error('status')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <button type="button" wire:click="registerDocnum" wire:loading.attr="disabled"
                                class="mt-4 inline-flex w-full items-center justify-center gap-2 btn btn-dark">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"
                                    viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                                </svg>
                                Registrar DocNum
                            </button>
                        </div>
                    @else
                        <div class="mt-5 grid gap-4 lg:grid-cols-2">
                            <div class="rounded-xl border border-emerald-200 bg-emerald-50/60 p-4">
                                <h3 class="text-sm font-semibold text-ink">Aceptar cobro</h3>
                                <p class="mt-1 text-xs text-muted">
                                    Ingresa el DocNum que se registró en el ERP para este cobro.
                                </p>

                                <div class="mt-3">
                                    <label for="erp-docnum" class="label">DocNum ERP</label>
                                    <input id="erp-docnum" type="text" inputmode="numeric" wire:model="erpDocnum"
                                        placeholder="Ej. 100341331" class="input" autocomplete="off">

                                    @error('erpDocnum')
                                        <p class="field-error">{{ $message }}</p>
                                    @enderror
                                </div>

                                <label for="funds-received" class="mt-4 flex items-start gap-2 text-sm text-ink">
                                    <input id="funds-received" type="checkbox" wire:model="fundsReceived"
                                        class="mt-0.5 size-4 rounded border-line text-emerald-600 focus:ring-emerald-500">
                                    <span>Confirmo que recibí el efectivo o el comprobante de depósito del
                                        vendedor.</span>
                                </label>

                                @error('fundsReceived')
                                    <p class="field-error">{{ $message }}</p>
                                @enderror

                                <button type="button" wire:click="acceptEvent" wire:loading.attr="disabled"
                                    class="mt-4 inline-flex w-full items-center justify-center gap-2 btn btn-dark">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                                    </svg>
                                    Aceptar cobro
                                </button>
                            </div>

                            <div class="rounded-xl border border-rose-200 bg-rose-50/60 p-4">
                                <h3 class="text-sm font-semibold text-ink">Rechazar cobro</h3>
                                <p class="mt-1 text-xs text-muted">
                                    Indica por qué la información del cobro no es válida.
                                </p>

                                <div class="mt-3">
                                    <label for="rejection-reason" class="label">Motivo del rechazo</label>
                                    <textarea id="rejection-reason" wire:model="rejectionReason" rows="3"
                                        placeholder="Explica por qué se rechaza el cobro" class="input"></textarea>

                                    @error('rejectionReason')
                                        <p class="field-error">{{ $message }}</p>
                                    @enderror
                                </div>

                                <button type="button" wire:click="rejectEvent" wire:loading.attr="disabled"
                                    class="mt-4 inline-flex w-full items-center justify-center gap-2 btn btn-danger-soft">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                    Rechazar cobro
                                </button>
                            </div>
                        </div>
                    @endif
                </div>
            </section>
        </div>
    @endif

    @if ($proofEventId !== '' && $proofUrl !== '')
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-ink/40 p-0 backdrop-blur-sm sm:items-center sm:p-4"
            role="dialog" aria-modal="true" aria-labelledby="proof-preview-title" wire:click.self="closeProof"
            wire:keydown.escape.window="closeProof">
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

    <section
        class="hidden overflow-hidden rounded-2xl border border-black/[0.07] bg-white shadow-[0_1px_2px_rgb(0_0_0/0.05)] md:block">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[1240px] border-collapse text-[13.5px] leading-5">
                <thead class="sticky top-0 z-10">
                    <tr class="border-b border-black/[0.07] bg-[#FAFAF8] text-left">
                        <th
                            class="whitespace-nowrap px-4 py-3 pl-5 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Factura</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            N°</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Cliente</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Vendedor</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Fecha</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Método</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Voucher</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Comprobante</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-right text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Monto</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Estado</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Doc. ERP</th>
                        <th
                            class="whitespace-nowrap px-4 py-3 pr-5 text-right text-[11px] font-semibold uppercase tracking-[0.06em] text-black/45">
                            Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-black/[0.06]">
                    @forelse ($events as $event)
                        @php
                            $canCancel = auth()->user()->can('cancel', $event);
                            $showReview = $isApprover && $event->status === CollectionStatus::Pending;
                            $showDocnum =
                                $isApprover &&
                                $event->status === CollectionStatus::Accepted &&
                                $event->erp_docnum === null;
                            $invoiceNumber = $event->blockInvoiceSummary();
                            $invoiceReference = $event->isBlock()
                                ? $event->blockInvoiceCount() . ' facturas'
                                : $event->invoice?->docentry ?? ($event->isFlash() ? 'Cobro flash' : null);
                            $customerName = $event->invoice?->customer?->name ?? $event->flash_customer_name;
                            $customerCardcode = $event->invoice?->customer?->cardcode ?? $event->flash_cardcode;
                            $initial = mb_strtoupper(mb_substr($customerName ?? '—', 0, 1));
                        @endphp
                        <tr wire:key="collection-{{ $event->id }}"
                            class="group transition-colors hover:bg-brand-50/50">
                            {{-- Factura --}}
                            <td class="whitespace-nowrap px-4 py-3.5 pl-5 align-middle">
                                <p class="font-semibold tabular-nums text-ink">{{ $invoiceNumber ?? '—' }}
                                </p>
                                <p class="mt-0.5 font-mono text-[11px] tabular-nums text-black/40">
                                    {{ $invoiceReference ?? '—' }}</p>
                            </td>

                            {{-- N° de cobranza --}}
                            <td class="whitespace-nowrap px-4 py-3.5 align-middle">
                                @if ($event->number_code)
                                    <code
                                        class="rounded-md bg-black/[0.05] px-1.5 py-0.5 font-mono text-[11px] font-medium text-ink">{{ $event->number_code }}</code>
                                @else
                                    <span class="text-black/30">—</span>
                                @endif
                            </td>

                            {{-- Cliente --}}
                            <td class="px-4 py-3.5 align-middle">
                                <div class="flex max-w-[220px] items-center gap-2.5">
                                    <span
                                        class="flex size-8 shrink-0 items-center justify-center rounded-full bg-ink text-[11px] font-bold text-white">{{ $initial }}</span>
                                    <div class="min-w-0">
                                        <p class="truncate font-medium text-ink" title="{{ $customerName }}">
                                            {{ $customerName ?? '—' }}</p>
                                        <p class="mt-0.5 truncate font-mono text-[11px] text-black/40">
                                            {{ $customerCardcode ?? '' }}</p>
                                    </div>
                                </div>
                            </td>

                            {{-- Vendedor / Fecha / Metodo --}}
                            <td class="max-w-[140px] truncate px-4 py-3.5 align-middle text-black/60">
                                {{ $event->seller?->name ?? '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3.5 align-middle tabular-nums text-black/60">
                                {{ $event->collected_on?->format('d/m/Y') ?? '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3.5 align-middle text-black/60">
                                {{ $paymentLabels[$event->payment_method->value] ?? $event->payment_method->value }}
                            </td>

                            {{-- Voucher --}}
                            <td class="whitespace-nowrap px-4 py-3.5 align-middle">
                                @if ($event->voucher_code)
                                    <code
                                        class="rounded-md bg-black/[0.05] px-1.5 py-0.5 font-mono text-xs font-medium text-ink">{{ $event->voucher_code }}</code>
                                @else
                                    <span class="text-black/30">—</span>
                                @endif
                            </td>

                            {{-- Comprobante --}}
                            <td class="whitespace-nowrap px-4 py-3.5 align-middle">
                                @if ($event->proof_path)
                                    <button type="button" wire:click="openProof('{{ $event->id }}')"
                                        class="inline-flex items-center gap-1 text-[13px] font-medium text-brand-700 underline decoration-brand-200 underline-offset-2 hover:text-brand-800 hover:decoration-brand-500">
                                        <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="2"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                d="M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244" />
                                        </svg>
                                        Ver
                                    </button>
                                @else
                                    <span class="text-black/30">—</span>
                                @endif
                            </td>

                            {{-- Monto --}}
                            <td class="whitespace-nowrap px-4 py-3.5 align-middle text-right">
                                <p class="font-semibold tabular-nums tracking-tight text-ink">{{ $event->currency }}
                                    {{ $money($event->amount) }}</p>
                                <p class="mt-0.5 text-[11px] text-black/40">
                                    {{ $kindLabels[$event->kind->value] ?? $event->kind->value }}</p>
                            </td>

                            {{-- Estado --}}
                            <td class="whitespace-nowrap px-4 py-3.5 align-middle">
                                <span
                                    class="badge {{ $statusClasses[$event->status->value] ?? 'bg-black/[0.04] text-muted' }} inline-flex items-center gap-1.5"
                                    @if ($event->status === CollectionStatus::Rejected && $event->rejection_reason) title="{{ $event->rejection_reason }}" @endif>
                                    <span class="size-1.5 rounded-full bg-current"></span>
                                    {{ $statusLabels[$event->status->value] ?? $event->status->value }}
                                </span>
                            </td>

                            {{-- Doc. ERP --}}
                            <td
                                class="whitespace-nowrap px-4 py-3.5 align-middle font-mono text-xs tabular-nums text-black/60">
                                {{ $event->erp_docnum ?? '—' }}</td>

                            {{-- Acciones --}}
                            <td class="whitespace-nowrap px-4 py-3.5 pr-5 align-middle">
                                <div class="flex items-center justify-end gap-1">
                                    @if ($showReview)
                                        <button type="button" wire:click="openActionPanel('{{ $event->id }}')"
                                            title="Revisar"
                                            class="inline-flex h-8 items-center gap-1.5 rounded-lg bg-ink px-3 text-xs font-semibold text-white transition hover:bg-black/80">
                                            <svg class="size-3.5" fill="none" stroke="currentColor"
                                                stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                            </svg>
                                            Revisar
                                        </button>
                                    @endif

                                    @if ($showDocnum)
                                        <button type="button" wire:click="openActionPanel('{{ $event->id }}')"
                                            title="Registrar DocNum"
                                            class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-sky-300 bg-sky-50 px-3 text-xs font-semibold text-sky-800 transition hover:bg-sky-100">
                                            <svg class="size-3.5" fill="none" stroke="currentColor"
                                                stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    d="M12 4.5v15m7.5-7.5h-15" />
                                            </svg>
                                            DocNum
                                        </button>
                                    @endif

                                    <button type="button" wire:click="issueComprobante('{{ $event->id }}')"
                                        title="Emitir comprobante"
                                        class="inline-flex size-8 items-center justify-center rounded-lg text-sky-700 transition hover:bg-sky-50">
                                        <svg class="size-4" fill="none" stroke="currentColor" stroke-width="1.8"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0 1 10.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0 .229 2.523a1.125 1.125 0 0 1-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0 0 21 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 0 0-1.913-.247M16.5 1.5H9a2.25 2.25 0 0 0-2.25 2.25V15m0 3v2.25A2.25 2.25 0 0 0 9 22.5h6a2.25 2.25 0 0 0 2.25-2.25V15m0-3H9" />
                                        </svg>
                                    </button>

                                    @if ($canCancel)
                                        <button type="button" wire:click="openCancelPanel('{{ $event->id }}')"
                                            title="Anular"
                                            class="inline-flex size-8 items-center justify-center rounded-lg text-black/40 transition hover:bg-rose-50 hover:text-rose-700">
                                            <svg class="size-4" fill="none" stroke="currentColor"
                                                stroke-width="1.8" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                            </svg>
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="12" class="px-6 py-14 text-center">
                                <div class="mx-auto flex max-w-sm flex-col items-center">
                                    <span
                                        class="flex size-11 items-center justify-center rounded-full bg-black/[0.04]">
                                        <svg class="size-5 text-black/40" fill="none" stroke="currentColor"
                                            stroke-width="1.8" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                d="M20.25 7.5l-.625 10.632a2.25 2.25 0 0 1-2.247 2.118H6.622a2.25 2.25 0 0 1-2.247-2.118L3.75 7.5m6 4.125 2.25 2.25m0 0 2.25 2.25M12 13.875l2.25-2.25M12 13.875l-2.25 2.25M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z" />
                                        </svg>
                                    </span>
                                    <p class="mt-3 text-sm font-semibold text-ink">Sin cobranzas con estos filtros</p>
                                    <p class="mt-1 text-[13px] text-black/50">Prueba ajustando fechas, vendedor o
                                        estado.</p>
                                    @if ($hasFilters)
                                        <button type="button" wire:click="clearFilters"
                                            class="mt-3 inline-flex h-9 items-center rounded-lg border border-black/10 bg-white px-3.5 text-[13px] font-semibold text-ink transition hover:bg-black/[0.03]">
                                            Limpiar filtros
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="space-y-3 md:hidden" aria-label="Cobranzas registradas">
        @forelse ($events as $event)
            <article wire:key="collection-card-{{ $event->id }}" class="card p-4">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold text-ink">
                            {{ $event->invoice?->customer?->name ?? ($event->flash_customer_name ?? '—') }}</p>
                        <p class="mt-0.5 text-xs text-muted">{{ $event->blockInvoiceSummary() }} ·
                            {{ $event->invoice?->customer?->cardcode ?? ($event->flash_cardcode ?? '') }}</p>
                        <p class="mt-0.5 font-mono text-[11px] text-black/40">{{ $event->number_code ?? '—' }}</p>
                    </div>
                    <div class="shrink-0 text-right">
                        <p class="text-sm font-semibold text-ink">{{ $event->currency }}
                            {{ $money($event->amount) }}
                        </p>
                        <span
                            class="badge mt-1 {{ $statusClasses[$event->status->value] ?? 'bg-black/[0.04] text-muted' }}">
                            {{ $statusLabels[$event->status->value] ?? $event->status->value }}
                        </span>
                    </div>
                </div>

                <dl class="mt-3 grid grid-cols-2 gap-2 rounded-xl bg-canvas p-3 text-xs">
                    <div>
                        <dt class="font-medium text-muted">Vendedor</dt>
                        <dd class="mt-0.5 truncate font-semibold text-ink">{{ $event->seller?->name ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-muted">Fecha</dt>
                        <dd class="mt-0.5 font-semibold text-ink">{{ $event->collected_on?->format('d/m/Y') }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-muted">Método</dt>
                        <dd class="mt-0.5 font-semibold text-ink">
                            {{ $paymentLabels[$event->payment_method->value] ?? $event->payment_method->value }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-muted">Voucher</dt>
                        <dd class="mt-0.5 font-semibold text-ink">{{ $event->voucher_code ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-muted">Tipo</dt>
                        <dd class="mt-0.5 font-semibold text-ink">
                            {{ $kindLabels[$event->kind->value] ?? $event->kind->value }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-muted">Doc. ERP</dt>
                        <dd class="mt-0.5 font-semibold text-ink">{{ $event->erp_docnum ?? '—' }}</dd>
                    </div>
                    @if ($event->status === CollectionStatus::Rejected)
                        <div class="col-span-2">
                            <dt class="font-medium text-muted">Motivo del rechazo</dt>
                            <dd class="mt-0.5 font-semibold text-ink">
                                {{ $event->rejection_reason ?? 'Sin motivo registrado' }}</dd>
                        </div>
                    @endif
                    @if ($event->proof_path)
                        <div class="col-span-2">
                            <dt class="font-medium text-muted">Comprobante adjunto</dt>
                            <dd class="mt-0.5">
                                <button type="button" wire:click="openProof('{{ $event->id }}')"
                                    class="font-semibold text-brand-700 hover:text-brand-800">
                                    Ver comprobante
                                </button>
                            </dd>
                        </div>
                    @endif
                </dl>

                <div class="mt-3 flex flex-wrap gap-2">
                    @if ($isApprover && $event->status === CollectionStatus::Pending)
                        <button type="button" wire:click="openActionPanel('{{ $event->id }}')"
                            class="inline-flex items-center justify-center gap-1.5 flex-1 min-w-[120px] btn btn-soft">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"
                                viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            Revisar
                        </button>
                    @endif

                    @if ($isApprover && $event->status === CollectionStatus::Accepted && $event->erp_docnum === null)
                        <button type="button" wire:click="openActionPanel('{{ $event->id }}')"
                            class="inline-flex items-center justify-center gap-1.5 flex-1 min-w-[120px] btn btn-outline">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"
                                viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                            Registrar DocNum
                        </button>
                    @endif

                    @if (auth()->user()->can('cancel', $event))
                        <button type="button" wire:click="openCancelPanel('{{ $event->id }}')"
                            class="inline-flex items-center justify-center gap-1.5 flex-1 min-w-[120px] btn btn-danger-soft">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"
                                viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                            Anular
                        </button>
                    @endif

                    <button type="button" wire:click="issueComprobante('{{ $event->id }}')"
                        class="inline-flex items-center justify-center gap-1.5 flex-1 min-w-[120px] btn btn-soft">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"
                            viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                        </svg>
                        Emitir comprobante
                    </button>
                </div>
            </article>
        @empty
            <div class="empty-state">
                <p class="text-sm font-medium text-ink">Sin cobranzas con estos filtros.</p>
                @if ($hasFilters)
                    <button type="button" wire:click="clearFilters"
                        class="mt-2 text-sm font-semibold text-brand-700 hover:text-brand-800">
                        Limpiar filtros
                    </button>
                @endif
            </div>
        @endforelse
    </section>

    @if ($events->hasPages())
        <section class="card p-3">
            {{ $events->links('components.pagination') }}
        </section>
    @endif
</div>
