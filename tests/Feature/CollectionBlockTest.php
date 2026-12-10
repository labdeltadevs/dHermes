<?php

use App\Actions\Cash\AddCashSessionItem;
use App\Actions\Collection\RegisterCollection;
use App\Actions\Collection\RegisterCollectionBlock;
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
        collectionBlockPayload(['delivered_by_user_id' => $scenario['peer']->id]),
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
            'amount' => 200,
            'currency' => 'BOB',
            'local_amount' => 200,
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
        ->and((float) $event->invoiceLines->first()?->amount)->toBe(200.0);
});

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

it('registers a block from the embedded form used by the create modal', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['embedded' => true])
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
        ->assertDispatched('collection-created')
        ->assertNoRedirect();

    $event = CollectionEvent::query()->first();

    expect($event)->not->toBeNull()
        ->and((float) $event?->amount)->toBe(1500.0)
        ->and($event?->invoiceLines)->toHaveCount(2);
});

it('does not open the confirmation step without selected invoices', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['embedded' => true])
        ->assertOk()
        ->call('openConfirmation')
        ->assertSet('showConfirmation', false)
        ->assertHasErrors('invoices')
        ->assertDontSee('Confirmo que los datos del cobro son correctos');
});

it('does not allow selecting another customer invoice in the embedded form', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['embedded' => true])
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->assertSet('selectedInvoiceIds', [$scenario['invoiceA']->id])
        ->assertHasErrors('invoices');
});

it('does not allow selecting an invoice from another customer in the create page', function () {
    $scenario = collectionBlockScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoiceA']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceOtherCustomer']->id)
        ->assertSet('selectedInvoiceIds', [$scenario['invoiceA']->id])
        ->assertHasErrors('invoices');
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
