<?php

use App\Actions\Cash\AddCashSessionItem;
use App\Actions\Collection\AcceptCollection;
use App\Actions\Collection\CancelCollection;
use App\Actions\Collection\RegisterCollection;
use App\Actions\Collection\RegisterCollectionBatch;
use App\Actions\Collection\RegisterCollectionBlock;
use App\Actions\Collection\RejectCollection;
use App\Enums\CollectionKind;
use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\CashSession;
use App\Models\CollectionEvent;
use App\Models\CollectionEventInvoice;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SalesRep;
use App\Queries\CollectionQuery;
use App\Support\Collection\CollectionReportData;
use App\Support\Verification\IssueVerificationCode;
use App\Support\Verification\VerificationResult;
use App\Support\Verification\VerifyCode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function collectionBlockScenario(): array
{
    $tenant = tenantContext(['code' => 'BLQ', 'local_currency' => 'BOB']);
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'Santa Cruz');
    $peer = memberFor($tenant, TenantRole::Collector, city: 'Santa Cruz');
    $supervisor = memberFor($tenant, TenantRole::Supervisor);

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Bloque',
        'cardcode' => 'C-BLQ-01',
    ]);
    $otherCustomer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Ajeno',
        'cardcode' => 'C-BLQ-02',
    ]);

    $invoiceA = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-BLOQ-A',
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
        'due_date' => now()->addDays(2)->toDateString(),
    ]);
    $invoiceB = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-BLOQ-B',
        'currency' => 'BOB',
        'total' => 500,
        'balance' => 500,
        'due_date' => now()->addDays(9)->toDateString(),
    ]);
    $invoiceOtherCustomer = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $otherCustomer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-BLOQ-C',
        'currency' => 'BOB',
        'total' => 700,
        'balance' => 700,
    ]);
    $invoiceUsd = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-BLOQ-USD',
        'currency' => 'USD',
        'total' => 300,
        'balance' => 300,
    ]);

    return compact('tenant', 'rep', 'seller', 'peer', 'supervisor', 'customer', 'otherCustomer', 'invoiceA', 'invoiceB', 'invoiceOtherCustomer', 'invoiceUsd');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function collectionBlockPayload(array $overrides = []): array
{
    return array_merge([
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash->value,
        'delivered_by_user_id' => null,
        'collected_on' => now()->toDateString(),
        'kind' => CollectionKind::Full->value,
        'expected_total' => 1500,
        'notes' => null,
        'voucher_code' => null,
        'proof' => null,
    ], $overrides);
}

it('registers one block event with one line per invoice', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceB']->id, $scenario['invoiceA']->id],
        collectionBlockPayload([
            'delivered_by_user_id' => $scenario['peer']->id,
            'expected_total' => '1500.000000',
        ]),
    );

    expect(CollectionEvent::query()->count())->toBe(1)
        ->and((float) $event->amount)->toBe(1500.0)
        ->and($event->invoice_id)->toBe($scenario['invoiceA']->id)
        ->and($event->kind)->toBe(CollectionKind::Full)
        ->and($event->delivered_by_user_id)->toBe($scenario['peer']->id)
        ->and((float) $event->local_amount)->toBe(1500.0)
        ->and($event->verification_version)->toBe(2)
        ->and($event->invoiceLines)->toHaveCount(2);

    $amounts = $event->invoiceLines->mapWithKeys(fn (CollectionEventInvoice $line): array => [
        $line->invoice_id => (float) $line->amount,
    ])->all();

    expect($amounts)->toBe([
        $scenario['invoiceA']->id => 1000.0,
        $scenario['invoiceB']->id => 500.0,
    ]);

    $audit = AuditEvent::query()->where('action', 'collection.created')->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->details['invoice_count'] ?? null)->toBe(2)
        ->and($audit?->details['invoice_ids'] ?? [])->toContain($scenario['invoiceA']->id)
        ->and($audit?->details['invoice_ids'] ?? [])->toContain($scenario['invoiceB']->id);
});

it('rejects a block that mixes customers', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceOtherCustomer']->id],
        collectionBlockPayload(['expected_total' => 1700]),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('rejects a block that mixes currencies', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceUsd']->id],
        collectionBlockPayload(['expected_total' => 1300]),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('rejects a block when the expected total no longer matches the balances', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceB']->id],
        collectionBlockPayload(['expected_total' => 1499]),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('rejects a block when one invoice already has a pending collection', function () {
    $scenario = collectionBlockScenario();

    CollectionEvent::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoiceB']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 100,
        'currency' => 'BOB',
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Pending,
        'kind' => CollectionKind::Partial,
        'number' => 91,
        'number_code' => 'BLQ-000000091',
    ]);

    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceB']->id],
        collectionBlockPayload(),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(1);
});

it('keeps the single-invoice partial flow through RegisterCollection and writes its line', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoiceA'],
        [
            'amount' => '200.25',
            'currency' => 'BOB',
            'local_amount' => '200.25',
            'payment_method' => PaymentMethod::Cash->value,
            'collected_on' => now()->toDateString(),
            'kind' => CollectionKind::Partial->value,
            'notes' => null,
            'voucher_code' => null,
            'proof' => null,
        ],
    );

    expect($event->kind)->toBe(CollectionKind::Partial)
        ->and($event->invoiceLines)->toHaveCount(1)
        ->and($event->invoiceLines->first()?->invoice_id)->toBe($scenario['invoiceA']->id)
        ->and((float) $event->invoiceLines->first()?->amount)->toBe(200.25);
});

it('does not reject block monetary values with 3 decimal places', function (string $field) {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $payload = collectionBlockPayload([
        'amount' => '200.25',
        'local_amount' => '200.25',
    ]);
    $payload[$field] = '200.251';

    $threw = false;
    try {
        app(RegisterCollectionBlock::class)->handle(
            $scenario['seller'],
            [$scenario['invoiceA']->id, $scenario['invoiceB']->id],
            $payload,
        );
    } catch (ValidationException $e) {
        $threw = true;
    }
    expect($threw)->toBeFalse();
})->with([
    'amount',
    'local_amount',
]);

it('registers a block from the create page with several selected invoices', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceB']->id)
        ->assertSet('selectedInvoiceIds', [$scenario['invoiceA']->id, $scenario['invoiceB']->id])
        ->assertSee('1.500,00')
        ->assertDontSee('Confirmo que los datos del cobro son correctos')
        ->call('openConfirmation')
        ->assertSet('showConfirmation', true)
        ->assertSee('Total del bloque')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('deliveredById', $scenario['peer']->id)
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $event = CollectionEvent::query()->first();

    expect($event)->not->toBeNull()
        ->and((float) $event?->amount)->toBe(1500.0)
        ->and($event?->invoiceLines)->toHaveCount(2)
        ->and($event?->delivered_by_user_id)->toBe($scenario['peer']->id);
});

it('registers a block from the create page form', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->assertSee('Selecciona una o varias facturas')
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceB']->id)
        ->assertSet('selectedInvoiceIds', [$scenario['invoiceA']->id, $scenario['invoiceB']->id])
        ->assertSet('showConfirmation', false)
        ->assertSee('2 facturas seleccionadas')
        ->assertSee('1.500,00')
        ->assertSee('Continuar')
        ->assertDontSee('Confirmo que los datos del cobro son correctos')
        ->call('openConfirmation')
        ->assertSet('showConfirmation', true)
        ->assertSee('Total del bloque')
        ->assertSee('Volver a la selección')
        ->call('backToSelection')
        ->assertSet('showConfirmation', false)
        ->assertSet('selectedInvoiceIds', [$scenario['invoiceA']->id, $scenario['invoiceB']->id])
        ->assertDontSee('Confirmo que los datos del cobro son correctos')
        ->call('openConfirmation')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $event = CollectionEvent::query()->first();

    expect($event)->not->toBeNull()
        ->and((float) $event?->amount)->toBe(1500.0)
        ->and($event?->invoiceLines)->toHaveCount(2);
});

it('does not open the confirmation step without selected invoices', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('openConfirmation')
        ->assertSet('showConfirmation', false)
        ->assertHasErrors('invoices')
        ->assertDontSee('Confirmo que los datos del cobro son correctos');
});

it('allows selecting invoices from several customers in the create form', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->assertSet('selectedInvoiceIds', [$scenario['invoiceA']->id, $scenario['invoiceOtherCustomer']->id])
        ->assertHasNoErrors()
        ->assertSee('2 clientes · 2 facturas')
        ->assertSee('1.700,00');
});

it('allows selecting invoices from several customers in the create page', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->assertSet('selectedInvoiceIds', [$scenario['invoiceA']->id, $scenario['invoiceOtherCustomer']->id])
        ->assertHasNoErrors();
});

it('does not allow selecting an invoice in another currency', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceUsd']->id)
        ->assertSet('selectedInvoiceIds', [$scenario['invoiceA']->id])
        ->assertHasErrors('invoices')
        ->assertSee('Otra moneda');
});

it('registers one collection per customer through the batch action', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $events = app(RegisterCollectionBatch::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceOtherCustomer']->id, $scenario['invoiceB']->id, $scenario['invoiceA']->id],
        [
            $scenario['customer']->id => [
                'payment_method' => PaymentMethod::DepositTransfer->value,
                'voucher_code' => 'V-BATCH-001',
                'local_amount' => null,
                'proof' => null,
                'expected_total' => 1500,
            ],
            $scenario['otherCustomer']->id => [
                'payment_method' => PaymentMethod::DepositTransfer->value,
                'voucher_code' => 'V-BATCH-001',
                'local_amount' => 700,
                'proof' => null,
                'expected_total' => 700,
            ],
        ],
        [
            'currency' => 'BOB',
            'delivered_by_user_id' => $scenario['peer']->id,
            'collected_on' => now()->toDateString(),
            'notes' => 'Pago de dos clientes',
        ],
    );

    expect(CollectionEvent::query()->count())->toBe(2)
        ->and($events)->toHaveCount(2)
        ->and(collect($events)->pluck('voucher_code')->unique()->values()->all())->toBe(['V-BATCH-001'])
        ->and(collect($events)->pluck('voucher_item')->sort()->values()->all())->toBe([1, 2]);

    $customerEvent = collect($events)->firstWhere('invoice_id', $scenario['invoiceA']->id);
    $otherEvent = collect($events)->firstWhere('invoice_id', $scenario['invoiceOtherCustomer']->id);

    expect($customerEvent)->not->toBeNull()
        ->and((float) $customerEvent?->amount)->toBe(1500.0)
        ->and($customerEvent?->invoiceLines)->toHaveCount(2)
        ->and($customerEvent?->delivered_by_user_id)->toBe($scenario['peer']->id)
        ->and($customerEvent?->notes)->toBe('Pago de dos clientes');

    expect($otherEvent)->not->toBeNull()
        ->and((float) $otherEvent?->amount)->toBe(700.0)
        ->and($otherEvent?->invoiceLines)->toHaveCount(1)
        ->and($otherEvent?->voucher_code)->toBe('V-BATCH-001')
        ->and((float) $otherEvent?->local_amount)->toBe(700.0);
});

it('rolls back every customer collection and deletes stored proofs when a later group fails', function () {
    Storage::fake('local');

    $scenario = collectionBlockScenario();

    $scenario['invoiceOtherCustomer']->update([
        'due_date' => now()->addDays(30)->toDateString(),
    ]);

    CollectionEvent::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoiceOtherCustomer']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 100,
        'currency' => 'BOB',
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Pending,
        'kind' => CollectionKind::Partial,
        'number' => 92,
        'number_code' => 'BLQ-000000092',
    ]);

    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionBatch::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceB']->id, $scenario['invoiceOtherCustomer']->id],
        [
            $scenario['customer']->id => [
                'payment_method' => PaymentMethod::Cash->value,
                'voucher_code' => null,
                'local_amount' => null,
                'proof' => UploadedFile::fake()->image('comprobante.jpg'),
                'expected_total' => 1500,
            ],
            $scenario['otherCustomer']->id => [
                'payment_method' => PaymentMethod::Cash->value,
                'voucher_code' => null,
                'local_amount' => null,
                'proof' => null,
                'expected_total' => 700,
            ],
        ],
        [
            'currency' => 'BOB',
            'delivered_by_user_id' => null,
            'collected_on' => now()->toDateString(),
            'notes' => null,
        ],
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('shares one voucher across the customers of the same batch', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $events = app(RegisterCollectionBatch::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceOtherCustomer']->id],
        [
            $scenario['customer']->id => [
                'payment_method' => PaymentMethod::Check->value,
                'voucher_code' => 'V-DUP-001',
                'expected_total' => 1000,
            ],
            $scenario['otherCustomer']->id => [
                'payment_method' => PaymentMethod::Check->value,
                'voucher_code' => 'V-DUP-001',
                'expected_total' => 700,
            ],
        ],
        [
            'currency' => 'BOB',
            'delivered_by_user_id' => null,
            'collected_on' => now()->toDateString(),
            'notes' => null,
        ],
    );

    expect($events)->toHaveCount(2)
        ->and(CollectionEvent::query()->count())->toBe(2)
        ->and(collect($events)->pluck('voucher_code')->unique()->values()->all())->toBe(['V-DUP-001'])
        ->and(collect($events)->pluck('voucher_item')->sort()->values()->all())->toBe([1, 2]);
});

it('rejects a batch whose voucher already belongs to another operation', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceB']->id],
        collectionBlockPayload([
            'payment_method' => PaymentMethod::Check->value,
            'voucher_code' => 'V-DUP-002',
            'amount' => 500,
            'expected_total' => null,
        ]),
    );

    expect(fn () => app(RegisterCollectionBatch::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceOtherCustomer']->id],
        [
            $scenario['customer']->id => [
                'payment_method' => PaymentMethod::Check->value,
                'voucher_code' => 'V-DUP-002',
                'expected_total' => 1000,
            ],
            $scenario['otherCustomer']->id => [
                'payment_method' => PaymentMethod::Check->value,
                'voucher_code' => 'V-DUP-002',
                'expected_total' => 700,
            ],
        ],
        [
            'currency' => 'BOB',
            'delivered_by_user_id' => null,
            'collected_on' => now()->toDateString(),
            'notes' => null,
        ],
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(1);
});

it('rejects a batch without a payment for every customer or mixing currencies', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionBatch::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceOtherCustomer']->id],
        [
            $scenario['customer']->id => [
                'payment_method' => PaymentMethod::Cash->value,
                'expected_total' => 1000,
            ],
        ],
        [
            'currency' => 'BOB',
            'delivered_by_user_id' => null,
            'collected_on' => now()->toDateString(),
            'notes' => null,
        ],
    ))->toThrow(ValidationException::class);

    expect(fn () => app(RegisterCollectionBatch::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceUsd']->id],
        [
            $scenario['customer']->id => [
                'payment_method' => PaymentMethod::Cash->value,
                'expected_total' => 1300,
            ],
        ],
        [
            'currency' => 'BOB',
            'delivered_by_user_id' => null,
            'collected_on' => now()->toDateString(),
            'notes' => null,
        ],
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('registers one collection per customer from the create page', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceB']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->assertSet('selectedInvoiceIds', [
            $scenario['invoiceA']->id,
            $scenario['invoiceB']->id,
            $scenario['invoiceOtherCustomer']->id,
        ])
        ->assertSee('2 clientes · 3 facturas')
        ->assertSee('2.200,00')
        ->call('openConfirmation')
        ->assertSet('showConfirmation', true)
        ->assertSee('Datos de los cobros')
        ->assertSee('Pago por cliente')
        ->assertSee('Total general')
        ->assertSee('Registrar 2 cobros')
        ->set('sharedPaymentMethod', PaymentMethod::DepositTransfer->value)
        ->assertSet('payments.'.$scenario['customer']->id.'.payment_method', PaymentMethod::DepositTransfer->value)
        ->assertSet('payments.'.$scenario['otherCustomer']->id.'.payment_method', PaymentMethod::DepositTransfer->value)
        ->set('payments.'.$scenario['otherCustomer']->id.'.local_amount', '700')
        ->set('sharedVoucherCode', 'V-UI-002')
        ->assertSet('payments.'.$scenario['customer']->id.'.voucher_code', 'V-UI-002')
        ->assertSet('payments.'.$scenario['otherCustomer']->id.'.voucher_code', 'V-UI-002')
        ->set('collectedOn', now()->toDateString())
        ->set('deliveredById', $scenario['peer']->id)
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $events = CollectionEvent::query()->get();

    expect($events)->toHaveCount(2)
        ->and($events->pluck('amount')->map(fn ($amount): float => (float) $amount)->sort()->values()->all())
        ->toBe([700.0, 1500.0])
        ->and($events->pluck('payment_method')->unique()->values()->all())->toBe([PaymentMethod::DepositTransfer])
        ->and($events->pluck('voucher_code')->unique()->values()->all())->toBe(['V-UI-002'])
        ->and($events->pluck('voucher_item')->sort()->values()->all())->toBe([1, 2]);

    $otherEvent = $events->firstWhere('invoice_id', $scenario['invoiceOtherCustomer']->id);

    expect($otherEvent?->voucher_code)->toBe('V-UI-002')
        ->and((float) $otherEvent?->local_amount)->toBe(700.0);
});

it('copies the shared voucher to every customer payment while typing', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->call('openConfirmation')
        ->set('payments.'.$scenario['customer']->id.'.payment_method', PaymentMethod::Check->value)
        ->set('payments.'.$scenario['otherCustomer']->id.'.payment_method', PaymentMethod::Check->value)
        ->assertSet('sharedVoucherCode', '')
        ->set('sharedVoucherCode', '1120101023')
        ->assertSet('payments.'.$scenario['customer']->id.'.voucher_code', '1120101023')
        ->assertSet('payments.'.$scenario['otherCustomer']->id.'.voucher_code', '1120101023')
        ->assertSee('Id. Transferencia / Voucher')
        ->assertSee('Se copia en todos los clientes');
});

it('copies the shared payment method to every customer payment while typing', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->call('openConfirmation')
        ->set('payments.'.$scenario['otherCustomer']->id.'.payment_method', PaymentMethod::Cash->value)
        ->set('sharedPaymentMethod', PaymentMethod::Check->value)
        ->assertSet('payments.'.$scenario['customer']->id.'.payment_method', PaymentMethod::Check->value)
        ->assertSet('payments.'.$scenario['otherCustomer']->id.'.payment_method', PaymentMethod::Check->value)
        ->assertSee('Se aplica a todos los clientes');
});

it('seeds the shared payment data when moving from one customer to several', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->set('paymentMethod', PaymentMethod::Check->value)
        ->set('voucherCode', 'V-SEED-001')
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->assertSet('sharedPaymentMethod', PaymentMethod::Check->value)
        ->assertSet('sharedVoucherCode', 'V-SEED-001')
        ->assertSet('payments.'.$scenario['customer']->id.'.payment_method', PaymentMethod::Check->value)
        ->assertSet('payments.'.$scenario['otherCustomer']->id.'.payment_method', PaymentMethod::Check->value)
        ->assertSet('payments.'.$scenario['customer']->id.'.voucher_code', 'V-SEED-001')
        ->assertSet('payments.'.$scenario['otherCustomer']->id.'.voucher_code', 'V-SEED-001');
});

it('gives a customer added later the shared method and voucher', function () {
    $scenario = collectionBlockScenario();
    $thirdCustomer = Customer::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'sales_rep_id' => $scenario['rep']->id,
        'name' => 'Cliente Tardío',
        'cardcode' => 'C-BLQ-03',
    ]);
    $thirdInvoice = Invoice::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'customer_id' => $thirdCustomer->id,
        'sales_rep_id' => $scenario['rep']->id,
        'number' => 'FAC-BLOQ-D',
        'currency' => 'BOB',
        'total' => 300,
        'balance' => 300,
    ]);

    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->set('sharedPaymentMethod', PaymentMethod::Check->value)
        ->set('sharedVoucherCode', 'V-LATE-001')
        ->call('toggleInvoiceSelection', $thirdInvoice->id)
        ->assertSet('payments.'.$thirdCustomer->id.'.payment_method', PaymentMethod::Check->value)
        ->assertSet('payments.'.$thirdCustomer->id.'.voucher_code', 'V-LATE-001');
});

it('keeps the remaining customer payment when going back to a single customer', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->set('sharedPaymentMethod', PaymentMethod::Check->value)
        ->set('sharedVoucherCode', 'V-BACK-001')
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->assertSet('paymentMethod', PaymentMethod::Check->value)
        ->assertSet('voucherCode', 'V-BACK-001')
        ->assertSet('sharedPaymentMethod', '')
        ->assertSet('sharedVoucherCode', '');
});

it('shows the transfer voucher field only for methods that require it', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('openConfirmation')
        ->assertDontSee('Id. Transferencia / Voucher')
        ->set('paymentMethod', PaymentMethod::DepositTransfer->value)
        ->assertSee('Id. Transferencia / Voucher')
        ->set('paymentMethod', PaymentMethod::Qr->value)
        ->assertDontSee('Id. Transferencia / Voucher')
        ->set('paymentMethod', PaymentMethod::Other->value)
        ->assertSee('Id. Transferencia / Voucher');
});

it('loads the invoice list in batches of twenty', function () {
    $tenant = tenantContext(['code' => 'PAG', 'local_currency' => 'BOB']);
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'Santa Cruz');

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Paginado',
        'cardcode' => 'C-PAG-01',
    ]);

    foreach (range(1, 25) as $index) {
        Invoice::factory()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'sales_rep_id' => $rep->id,
            'number' => 'FAC-PAG-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT),
            'currency' => 'BOB',
            'total' => 100 + $index,
            'balance' => 100 + $index,
            'due_date' => now()->addDays($index)->toDateString(),
        ]);
    }

    $this->actingAs($seller);

    Livewire::test('pages::collection-create')
        ->assertSee('Mostrando 20 de 25 facturas')
        ->assertSee('FAC-PAG-001')
        ->assertDontSee('FAC-PAG-025')
        ->call('showMoreInvoices')
        ->assertSet('invoiceLimit', 40)
        ->assertSee('FAC-PAG-025')
        ->assertDontSee('Mostrando 20 de 25 facturas');

    Livewire::test('pages::collection-create')
        ->call('showMoreInvoices')
        ->assertSet('invoiceLimit', 40)
        ->set('invoiceSearch', 'FAC-PAG-025')
        ->assertSet('invoiceLimit', 20)
        ->assertSee('FAC-PAG-025')
        ->assertDontSee('FAC-PAG-001');
});

it('finds a block by any of its invoices and reports all invoice numbers', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceB']->id],
        collectionBlockPayload(),
    );

    $this->actingAs($scenario['supervisor']);

    $found = app(CollectionQuery::class)
        ->filtered($scenario['supervisor'], ['search' => $scenario['invoiceB']->number])
        ->get();

    expect($found->pluck('id')->all())->toBe([$event->id]);

    $rows = CollectionReportData::fromEvents($found)->rows;

    expect($rows)->toHaveCount(1)
        ->and($rows->first()['invoice'] ?? '')->toContain($scenario['invoiceA']->number)
        ->and($rows->first()['invoice'] ?? '')->toContain($scenario['invoiceB']->number);
});

it('signs the block composition in verification version 2', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceB']->id],
        collectionBlockPayload(),
    );

    $code = app(IssueVerificationCode::class)->handle($scenario['seller'], $event);

    expect(app(VerifyCode::class)->handle($code->code))->toBe(VerificationResult::Valid);

    $event->invoiceLines->firstWhere('invoice_id', $scenario['invoiceB']->id)
        ?->update(['amount' => 501]);

    expect(app(VerifyCode::class)->handle($code->code))->toBe(VerificationResult::Tampered);
});

it('adds a block to a cash session as a single item with the total amount', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id, $scenario['invoiceB']->id],
        collectionBlockPayload(),
    );

    $session = CashSession::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'seller_user_id' => $scenario['seller']->id,
        'currency' => 'BOB',
    ]);

    $item = app(AddCashSessionItem::class)->handle($scenario['seller'], $session, [
        'collection_event_id' => $event->id,
        'payment_method' => PaymentMethod::Cash->value,
        'amount' => (float) $event->amount,
        'reference' => null,
    ]);

    expect($item->collection_event_id)->toBe($event->id)
        ->and((float) $item->amount)->toBe(1500.0)
        ->and((float) $session->fresh()->expected_amount)->toBe(1500.0);
});

it('allows reusing a voucher code from a cancelled block collection', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id],
        collectionBlockPayload(['payment_method' => PaymentMethod::Check->value, 'voucher_code' => 'BLOCK-REUSE-1', 'amount' => 1000]),
    );

    // Cancel the collection
    app(CancelCollection::class)->handle($scenario['seller'], $event, 'Registrado por error');

    // Create a new invoice to test reuse
    $newInvoice = Invoice::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'customer_id' => $scenario['customer']->id,
        'sales_rep_id' => $scenario['rep']->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    // Should be able to reuse the voucher code
    $newEvent = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$newInvoice->id],
        collectionBlockPayload(['payment_method' => PaymentMethod::Check->value, 'voucher_code' => 'BLOCK-REUSE-1', 'amount' => 1000]),
    );

    expect($newEvent->voucher_code)->toBe('BLOCK-REUSE-1')
        ->and(CollectionEvent::query()->where('voucher_code', 'BLOCK-REUSE-1')->count())->toBe(2);
});

it('allows reusing a voucher code from a rejected block collection', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id],
        collectionBlockPayload(['payment_method' => PaymentMethod::Check->value, 'voucher_code' => 'BLOCK-REUSE-2', 'amount' => 1000]),
    );

    // Reject the collection (requires supervisor)
    $supervisor = memberFor($scenario['tenant'], TenantRole::Supervisor, salesRep: $scenario['rep']);
    $this->actingAs($supervisor);

    app(RejectCollection::class)->handle($supervisor, $event, 'Datos inconsistentes');

    $this->actingAs($scenario['seller']);

    // Create a new invoice to test reuse
    $newInvoice = Invoice::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'customer_id' => $scenario['customer']->id,
        'sales_rep_id' => $scenario['rep']->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    // Should be able to reuse the voucher code
    $newEvent = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$newInvoice->id],
        collectionBlockPayload(['payment_method' => PaymentMethod::Check->value, 'voucher_code' => 'BLOCK-REUSE-2', 'amount' => 1000]),
    );

    expect($newEvent->voucher_code)->toBe('BLOCK-REUSE-2')
        ->and(CollectionEvent::query()->where('voucher_code', 'BLOCK-REUSE-2')->count())->toBe(2);
});

it('still rejects a voucher code from a pending or accepted block collection', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$scenario['invoiceA']->id],
        collectionBlockPayload(['payment_method' => PaymentMethod::Check->value, 'voucher_code' => 'BLOCK-ACTIVE-1', 'amount' => 1000]),
    );

    // Create a new invoice to test rejection
    $newInvoice = Invoice::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'customer_id' => $scenario['customer']->id,
        'sales_rep_id' => $scenario['rep']->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    expect(fn () => app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$newInvoice->id],
        collectionBlockPayload(['payment_method' => PaymentMethod::Check->value, 'voucher_code' => 'BLOCK-ACTIVE-1']),
    ))->toThrow(ValidationException::class);

    // Also test with accepted collection
    $supervisor = memberFor($scenario['tenant'], TenantRole::Supervisor, salesRep: $scenario['rep']);
    $this->actingAs($supervisor);

    app(AcceptCollection::class)->handle($supervisor, $event, '123456789', true);

    $this->actingAs($scenario['seller']);

    $anotherInvoice = Invoice::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'customer_id' => $scenario['customer']->id,
        'sales_rep_id' => $scenario['rep']->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    expect(fn () => app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        [$anotherInvoice->id],
        collectionBlockPayload(['payment_method' => PaymentMethod::Check->value, 'voucher_code' => 'BLOCK-ACTIVE-1']),
    ))->toThrow(ValidationException::class);
});
