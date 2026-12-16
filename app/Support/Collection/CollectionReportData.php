<?php

namespace App\Support\Collection;

use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\CollectionEventInvoice;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptApplication;
use App\Models\TenantUser;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Data canónica del reporte de cobranzas: filas planas, arqueo por método y
 * totales por ciudad. La consumen el PDF y el XLSX para que ambos exporten lo mismo.
 */
final class CollectionReportData
{
    /**
     * @param  Collection<int, array{
     *     id: string,
     *     number: int,
     *     number_code: string,
     *     invoice: string,
     *     application: string,
     *     amount: float,
     *     currency: string,
     *     created_at: string,
     *     created_at_value: DateTimeInterface|null,
     *     cardcode: string,
     *     customer: string,
     *     seller: string,
     *     city: string,
     *     delivered_by: string,
     *     status: string,
     *     status_value: string,
     *     voucher: string,
     *     method: string,
     *     method_label: string
     * }>  $rows
     * @param  Collection<int, array{currency: string, total: float, count: int, methods: array<int, array{label: string, total: float, count: int}>}>  $arqueo
     * @param  Collection<int, array{status: string, label: string, count: int, currencies: array<int, array{currency: string, total: float, count: int, methods: array<int, array{label: string, total: float, count: int}>}>}>  $arqueoByStatus
     * @param  Collection<int, array{city: string, count: int, currencies: array<int, array{currency: string, count: int, total: float}>}>  $cityTotals
     */
    private function __construct(
        public readonly Collection $rows,
        public readonly Collection $arqueo,
        public readonly Collection $arqueoByStatus,
        public readonly Collection $cityTotals,
    ) {}

    /**
     * @param  Collection<int, CollectionEvent>  $events
     */
    public static function fromEvents(Collection $events): self
    {
        $invoiceNumbers = self::invoiceNumbersByEvent($events);
        $applications = self::applicationByEvent($events);

        $cityByUser = TenantUser::query()
            ->whereIn('user_id', $events->pluck('seller_user_id')->filter()->unique()->values()->all())
            ->pluck('city', 'user_id');

        $rows = $events
            ->map(fn (CollectionEvent $event): array => self::row(
                $event,
                $invoiceNumbers[$event->id] ?? '',
                $applications[$event->id] ?? ($invoiceNumbers[$event->id] ?? ''),
                $cityByUser->get($event->seller_user_id),
            ))
            ->values();

        $cityTotals = $rows
            ->groupBy(fn (array $row): string => $row['city'] !== '' ? $row['city'] : 'Sin ciudad')
            ->map(fn ($group, string $city): array => [
                'city' => $city,
                'count' => $group->count(),
                'currencies' => $group->groupBy('currency')
                    ->map(fn ($currencyRows, string $currency): array => [
                        'currency' => $currency,
                        'count' => $currencyRows->count(),
                        'total' => (float) $currencyRows->sum('amount'),
                    ])
                    ->values()
                    ->all(),
            ])
            ->sortKeys()
            ->values();

        $arqueo = self::arqueoByCurrency($rows);

        $arqueoByStatus = collect(CollectionStatus::cases())
            ->map(function (CollectionStatus $status) use ($rows): ?array {
                $statusRows = $rows->where('status_value', $status->value);

                if ($statusRows->isEmpty()) {
                    return null;
                }

                return [
                    'status' => $status->value,
                    'label' => $status->label(),
                    'count' => $statusRows->count(),
                    'currencies' => self::arqueoByCurrency($statusRows)->all(),
                ];
            })
            ->filter()
            ->values();

        return new self($rows, $arqueo, $arqueoByStatus, $cityTotals);
    }

    /**
     * Arqueo de un conjunto de filas: subtotal por moneda y, dentro de cada
     * moneda, monto y cantidad por método de pago. Nunca mezcla monedas.
     *
     * @param  Collection<int, array{id: string, number: int, number_code: string, invoice: string, application: string, amount: float, currency: string, created_at: string, created_at_value: DateTimeInterface|null, cardcode: string, customer: string, seller: string, city: string, delivered_by: string, status: string, status_value: string, voucher: string, method: string, method_label: string}>  $rows
     * @return Collection<int, array{currency: string, total: float, count: int, methods: array<int, array{label: string, total: float, count: int}>}>
     */
    private static function arqueoByCurrency(Collection $rows): Collection
    {
        return $rows
            ->groupBy('currency')
            ->map(fn (Collection $group, string $currency): array => [
                'currency' => $currency,
                'total' => (float) $group->sum('amount'),
                'count' => $group->count(),
                'methods' => collect(PaymentMethod::cases())
                    ->map(function (PaymentMethod $method) use ($group): array {
                        $methodRows = $group->where('method', $method->value);

                        return [
                            'label' => $method->label(),
                            'total' => (float) $methodRows->sum('amount'),
                            'count' => $methodRows->count(),
                        ];
                    })
                    ->values()
                    ->all(),
            ])
            ->values();
    }

    /**
     * Filas en orden cronológico de registro, sin agrupaciones.
     *
     * @return Collection<int, array{
     *     id: string,
     *     number: int,
     *     number_code: string,
     *     invoice: string,
     *     application: string,
     *     amount: float,
     *     currency: string,
     *     created_at: string,
     *     created_at_value: DateTimeInterface|null,
     *     cardcode: string,
     *     customer: string,
     *     seller: string,
     *     city: string,
     *     delivered_by: string,
     *     status: string,
     *     status_value: string,
     *     voucher: string,
     *     method: string,
     *     method_label: string
     * }>
     */
    public function rowsByCreatedAt(): Collection
    {
        return $this->rows
            ->sortBy([
                fn (array $left, array $right): int => ($left['created_at_value']?->getTimestamp() ?? 0) <=> ($right['created_at_value']?->getTimestamp() ?? 0),
                fn (array $left, array $right): int => $left['number'] <=> $right['number'],
            ])
            ->values();
    }

    /**
     * Bloques de entrega por cobrador para la hoja «Arqueo»: un bloque por
     * vendedor («Cobrado por») y estado del cobro (excluyendo «Anulado»), con
     * 5 filas por cada moneda presente (los 5 métodos del enum en orden),
     * mostrando 0.00 cuando no hay monto. Ordenados por vendedor, estado y
     * luego moneda.
     *
     * @return Collection<int, array{
     *     seller: string,
     *     status: string,
     *     status_label: string,
     *     methods: list<array{label: string, method: string, currency: string, total: float, count: int}>
     * }>
     */
    public function deliveryBlocks(): Collection
    {
        $blocks = [];

        foreach ($this->rows->groupBy('seller')->sortKeys() as $seller => $sellerRows) {
            foreach (CollectionStatus::cases() as $status) {
                if ($status === CollectionStatus::Cancelled) {
                    continue;
                }

                $statusRows = $sellerRows->where('status_value', $status->value);

                if ($statusRows->isEmpty()) {
                    continue;
                }

                $currencies = $statusRows
                    ->pluck('currency')
                    ->map(fn (mixed $currency): string => (string) $currency)
                    ->unique()
                    ->sort()
                    ->values();

                $methods = [];

                foreach ($currencies as $currency) {
                    $currencyRows = $statusRows->where('currency', $currency);

                    foreach (PaymentMethod::cases() as $method) {
                        $methodRows = $currencyRows->where('method', $method->value);

                        $methods[] = [
                            'label' => $method->label(),
                            'method' => $method->value,
                            'currency' => $currency,
                            'total' => (float) $methodRows->sum('amount'),
                            'count' => $methodRows->count(),
                        ];
                    }
                }

                $blocks[] = [
                    'seller' => (string) $seller,
                    'status' => $status->value,
                    'status_label' => $status->label(),
                    'methods' => $methods,
                ];
            }
        }

        return collect($blocks);
    }

    /**
     * Huella determinística del contenido exportable. Permite comparar dos
     * archivos generados con los mismos filtros sin abrirlos.
     */
    public function checksum(): string
    {
        $payload = [
            'rows' => $this->rowsByCreatedAt()
                ->map(fn (array $row): array => collect($row)
                    ->except('created_at_value')
                    ->all())
                ->values()
                ->all(),
            'arqueo' => $this->arqueo->all(),
            'arqueoByStatus' => $this->arqueoByStatus->all(),
            'cityTotals' => $this->cityTotals->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * Detalle de aplicación de cada cobro («factura: monto aplicado»), para
     * que tesorería ingrese en el ERP los montos por factura de cada ingreso.
     * Orden de resolución, igual que las facturas: flash, líneas del cobro,
     * aplicaciones del recibo conciliado y, en última instancia, la factura
     * principal por el monto del evento.
     *
     * @param  Collection<int, CollectionEvent>  $events
     * @return array<string, string>
     */
    private static function applicationByEvent(Collection $events): array
    {
        $result = [];

        foreach ($events as $event) {
            $flash = trim((string) ($event->flash_invoice_number ?? ''));

            if ($flash !== '') {
                $result[$event->id] = self::normalizeInvoiceList($flash).': '.self::formatMoney((float) $event->amount);
            }
        }

        $withoutLines = [];

        foreach ($events as $event) {
            if (isset($result[$event->id])) {
                continue;
            }

            if ($event->relationLoaded('invoiceLines')) {
                $lines = $event->invoiceLines;

                if ($lines->isNotEmpty()) {
                    $result[$event->id] = $lines
                        ->map(fn (CollectionEventInvoice $line): string => $line->invoice->displayNumber().': '.self::formatMoney((float) $line->amount))
                        ->filter(fn (string $part): bool => $part !== ': 0,00')
                        ->implode(' · ');
                }

                if (! isset($result[$event->id])) {
                    continue;
                }

                continue;
            }

            $withoutLines[] = $event;
        }

        if ($withoutLines !== []) {
            $lines = CollectionEventInvoice::query()
                ->with('invoice:id,number,num_at_card')
                ->whereIn('collection_event_id', collect($withoutLines)->pluck('id')->all())
                ->orderBy('collection_event_id')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            foreach ($lines->groupBy('collection_event_id') as $eventId => $group) {
                $result[(string) $eventId] = $group
                    ->map(fn (CollectionEventInvoice $line): string => $line->invoice->displayNumber().': '.self::formatMoney((float) $line->amount))
                    ->filter(fn (string $part): bool => $part !== ': 0,00')
                    ->implode(' · ');
            }
        }

        $remaining = $events->filter(fn (CollectionEvent $event): bool => ! isset($result[$event->id]))->values();

        if ($remaining->isNotEmpty()) {
            $docnums = $remaining
                ->pluck('erp_docnum')
                ->filter(fn (mixed $docnum): bool => is_string($docnum) && trim($docnum) !== '')
                ->map(fn (string $docnum): string => trim($docnum))
                ->unique()
                ->values();

            if ($docnums->isNotEmpty()) {
                $receipts = Receipt::query()
                    ->whereIn('number', $docnums->all())
                    ->get(['id', 'number']);

                $applications = ReceiptApplication::query()
                    ->with('invoice:id,number,num_at_card')
                    ->whereIn('receipt_id', $receipts->pluck('id')->all())
                    ->where('invtype', '13')
                    ->get();

                /** @var array<string, list<string>> $partsByReceipt */
                $partsByReceipt = [];

                foreach ($applications as $application) {
                    $invoice = $application->invoice;

                    if (! $invoice instanceof Invoice) {
                        continue;
                    }

                    $partsByReceipt[$application->receipt_id][] = $invoice->displayNumber().': '.self::formatMoney((float) $application->applied_amount);
                }

                /** @var array<string, list<string>> $partsByDocnum */
                $partsByDocnum = [];

                foreach ($receipts as $receipt) {
                    $partsByDocnum[(string) $receipt->number] = $partsByReceipt[$receipt->id] ?? [];
                }

                foreach ($remaining as $event) {
                    $docnum = trim((string) ($event->erp_docnum ?? ''));

                    if ($docnum === '' || ($partsByDocnum[$docnum] ?? []) === []) {
                        continue;
                    }

                    $parts = collect($partsByDocnum[$docnum]);
                    $ownInvoice = $event->invoice_id !== null ? $event->invoice : null;

                    if ($ownInvoice instanceof Invoice) {
                        $ownNumber = $ownInvoice->displayNumber();
                        $alreadyIncluded = $parts->contains(fn (string $part): bool => str_starts_with($part, $ownNumber.':'));

                        if (! $alreadyIncluded) {
                            $parts->prepend($ownNumber.': '.self::formatMoney((float) $event->amount));
                        }
                    }

                    $result[$event->id] = $parts->implode(' · ');
                }
            }
        }

        foreach ($events as $event) {
            if (isset($result[$event->id])) {
                continue;
            }

            $invoice = $event->invoice_id !== null ? $event->invoice : null;

            if ($invoice instanceof Invoice) {
                $result[$event->id] = $invoice->displayNumber().': '.self::formatMoney((float) $event->amount);
            }
        }

        return $result;
    }

    private static function formatMoney(float $value): string
    {
        return number_format($value, 2, ',', '.');
    }

    /**
     * Resuelve la lista de facturas (NumAtCard) de cada cobro:
     * - cobro flash: el texto ingresado por el vendedor (separado por comas);
     * - bloque de varias facturas: todas sus líneas;
     * - cobro conciliado: todas las facturas aplicadas al recibo del ERP;
     * - resto: la factura propia del cobro.
     *
     * @param  Collection<int, CollectionEvent>  $events
     * @return array<string, string>
     */
    private static function invoiceNumbersByEvent(Collection $events): array
    {
        $numbers = [];

        foreach ($events as $event) {
            $flash = trim((string) ($event->flash_invoice_number ?? ''));

            if ($flash !== '') {
                $numbers[$event->id] = self::normalizeInvoiceList($flash);
            }
        }

        foreach (self::blockInvoiceNumbers($events) as $eventId => $blockNumbers) {
            if (! isset($numbers[$eventId])) {
                $numbers[$eventId] = $blockNumbers;
            }
        }

        $docnums = $events
            ->pluck('erp_docnum')
            ->filter(fn (mixed $docnum): bool => is_string($docnum) && trim($docnum) !== '')
            ->map(fn (string $docnum): string => trim($docnum))
            ->unique()
            ->values();

        if ($docnums->isNotEmpty()) {
            $receipts = Receipt::query()
                ->whereIn('number', $docnums->all())
                ->get(['id', 'number']);

            if ($receipts->isNotEmpty()) {
                $applications = ReceiptApplication::query()
                    ->with('invoice:id,number,num_at_card')
                    ->whereIn('receipt_id', $receipts->pluck('id')->all())
                    ->where('invtype', '13')
                    ->get();

                /** @var array<string, list<string>> $numbersByReceipt */
                $numbersByReceipt = [];

                foreach ($applications as $application) {
                    $invoice = $application->invoice;

                    if (! $invoice instanceof Invoice) {
                        continue;
                    }

                    $numbersByReceipt[$application->receipt_id][] = $invoice->displayNumber();
                }

                /** @var array<string, list<string>> $numbersByDocnum */
                $numbersByDocnum = [];

                foreach ($receipts as $receipt) {
                    $numbersByDocnum[(string) $receipt->number] = $numbersByReceipt[$receipt->id] ?? [];
                }

                foreach ($events as $event) {
                    if (isset($numbers[$event->id])) {
                        continue;
                    }

                    $docnum = trim((string) ($event->erp_docnum ?? ''));

                    if ($docnum === '' || ! isset($numbersByDocnum[$docnum])) {
                        continue;
                    }

                    $list = collect($numbersByDocnum[$docnum]);
                    $ownInvoice = $event->getRelation('invoice');

                    if ($ownInvoice instanceof Invoice) {
                        $list->prepend($ownInvoice->displayNumber());
                    }

                    $resolved = $list
                        ->map(fn (string $number): string => trim($number))
                        ->filter(fn (string $number): bool => $number !== '')
                        ->unique()
                        ->values();

                    if ($resolved->isNotEmpty()) {
                        $numbers[$event->id] = $resolved->implode(', ');
                    }
                }
            }
        }

        foreach ($events as $event) {
            if (isset($numbers[$event->id])) {
                continue;
            }

            $invoice = $event->getRelation('invoice');

            if ($invoice instanceof Invoice) {
                $numbers[$event->id] = $invoice->displayNumber();
            }
        }

        return $numbers;
    }

    /**
     * Números de factura de los bloques de varias líneas, indexados por evento.
     *
     * @param  Collection<int, CollectionEvent>  $events
     * @return array<string, string>
     */
    private static function blockInvoiceNumbers(Collection $events): array
    {
        $result = [];
        $withoutLines = [];

        foreach ($events as $event) {
            if ($event->relationLoaded('invoiceLines')) {
                $lines = $event->invoiceLines;

                if ($lines->count() > 1) {
                    $result[$event->id] = $lines
                        ->map(fn (CollectionEventInvoice $line): string => $line->invoice->displayNumber())
                        ->filter(fn (string $number): bool => $number !== '')
                        ->implode(', ');
                }

                continue;
            }

            $withoutLines[] = $event;
        }

        if ($withoutLines === []) {
            return $result;
        }

        $lines = CollectionEventInvoice::query()
            ->with('invoice:id,number,num_at_card')
            ->whereIn('collection_event_id', collect($withoutLines)->pluck('id')->all())
            ->orderBy('collection_event_id')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        foreach ($lines->groupBy('collection_event_id') as $eventId => $group) {
            if ($group->count() > 1) {
                $result[(string) $eventId] = $group
                    ->map(fn (CollectionEventInvoice $line): string => $line->invoice->displayNumber())
                    ->filter(fn (string $number): bool => $number !== '')
                    ->implode(', ');
            }
        }

        return $result;
    }

    private static function normalizeInvoiceList(string $value): string
    {
        return collect(explode(',', $value))
            ->map(fn (string $number): string => trim($number))
            ->filter(fn (string $number): bool => $number !== '')
            ->implode(', ');
    }

    /**
     * @return array{
     *     id: string,
     *     number: int,
     *     number_code: string,
     *     invoice: string,
     *     application: string,
     *     amount: float,
     *     currency: string,
     *     created_at: string,
     *     created_at_value: DateTimeInterface|null,
     *     cardcode: string,
     *     customer: string,
     *     seller: string,
     *     city: string,
     *     delivered_by: string,
     *     status: string,
     *     status_value: string,
     *     voucher: string,
     *     method: string,
     *     method_label: string
     * }
     */
    private static function row(CollectionEvent $event, string $invoiceNumbers, string $application, mixed $city): array
    {
        $invoice = $event->getRelation('invoice');
        $cardcode = (string) ($event->flash_cardcode ?? '');
        $customer = (string) ($event->flash_customer_name ?? '');

        if ($invoice instanceof Invoice) {
            $invoiceCustomer = $invoice->getRelation('customer');

            if ($invoiceCustomer instanceof Customer) {
                $cardcode = (string) $invoiceCustomer->cardcode;
                $customer = (string) $invoiceCustomer->name;
            }
        }

        $createdAt = $event->created_at;

        $deliveredBy = $event->relationLoaded('deliveredBy')
            ? $event->getRelation('deliveredBy')
            : $event->deliveredBy;

        return [
            'id' => (string) $event->id,
            'number' => (int) ($event->number ?? 0),
            'number_code' => (string) ($event->number_code ?? ''),
            'invoice' => $invoiceNumbers,
            'application' => $application,
            'amount' => (float) $event->amount,
            'currency' => (string) $event->currency,
            'created_at' => $createdAt?->format('d/m/Y H:i') ?? '',
            'created_at_value' => $createdAt instanceof DateTimeInterface ? $createdAt : null,
            'cardcode' => $cardcode,
            'customer' => $customer,
            'seller' => (string) $event->seller->name,
            'city' => is_string($city) ? $city : '',
            'delivered_by' => $deliveredBy instanceof User ? (string) $deliveredBy->name : '',
            'status' => $event->status->label(),
            'status_value' => $event->status->value,
            'voucher' => trim((string) ($event->voucher_code ?? '')),
            'method' => $event->payment_method->value,
            'method_label' => $event->payment_method->label(),
        ];
    }
}
