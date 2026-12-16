<?php

use App\Actions\Collection\RegisterCollectionBlock;
use App\Actions\Collection\RegisterCollectionWithAlternate;
use App\Actions\Collection\RegisterFlashCollectionWithAlternate;
use App\Enums\CollectionKind;
use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SalesRep;
use App\Models\Tenant;
use App\Models\User;
use App\Queries\PendingCollectionQuery;
use App\Support\Collection\CollectionReportData;
use App\Support\Collection\CollectionReportXlsxGenerator;
use App\Support\Verification\IssueVerificationCode;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;

/**
 * @param  array<string, mixed>  $tenantAttributes
 * @return array<string, mixed>
 */
function alternateScenario(array $tenantAttributes = []): array
{
    $tenant = tenantContext(array_merge(['code' => 'ALT', 'local_currency' => 'BOB'], $tenantAttributes));
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'Santa Cruz');
    $supervisor = memberFor($tenant, TenantRole::Supervisor);

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Alterno',
        'cardcode' => 'C-ALT-01',
    ]);

    $invoice = fn (string $number, float $balance, int $days): Invoice => Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => $number,
        'num_at_card' => $number,
        'currency' => 'BOB',
        'total' => $balance,
        'balance' => $balance,
        'due_date' => now()->addDays($days)->toDateString(),
    ]);

    return [
        'tenant' => $tenant,
        'rep' => $rep,
        'seller' => $seller,
        'supervisor' => $supervisor,
        'customer' => $customer,
        'invoice19991' => $invoice('19991', 700, 1),
        'invoice19992' => $invoice('19992', 400, 2),
        'invoice19993' => $invoice('19993', 400, 3),
    ];
}

/**
 * @return list<string>
 */
function alternateInvoiceIds(array $scenario): array
{
    return [$scenario['invoice19991']->id, $scenario['invoice19992']->id, $scenario['invoice19993']->id];
}

/**
 * @return array<string, mixed>
 */
function alternateSharedData(array $overrides = []): array
{
    return array_merge([
        'currency' => 'BOB',
        'collected_on' => now()->toDateString(),
        'delivered_by_user_id' => null,
        'notes' => null,
        'delivery_notes' => [],
        'expected_total' => 1500,
    ], $overrides);
}

it('splits a single invoice evenly when enabling an alternate collection', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->call('selectInvoice', $scenario['invoice19991']->id)
        ->set('withAlternate', true)
        ->assertSet('withAlternate', true)
        ->assertSet('amount', '350.00')
        ->assertSet('alternateAmount', '350.00');
});

it('registers an alternate pair over a block with FIFO lines', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    [$principal, $alternate] = app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        [$scenario['invoice19993']->id, $scenario['invoice19991']->id, $scenario['invoice19992']->id],
        alternateSharedData(),
        ['amount' => 1200, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 300, 'payment_method' => PaymentMethod::Qr->value],
    );

    expect(CollectionEvent::query()->count())->toBe(2)
        ->and((float) $principal->amount)->toBe(1200.0)
        ->and((float) $alternate->amount)->toBe(300.0)
        ->and($principal->payment_method)->toBe(PaymentMethod::Cash)
        ->and($alternate->payment_method)->toBe(PaymentMethod::Qr)
        ->and($principal->mixed_group_id)->not->toBeNull()
        ->and($alternate->mixed_group_id)->toBe($principal->mixed_group_id)
        ->and($principal->isMixed())->toBeTrue()
        ->and($principal->mixedPosition())->toBe(1)
        ->and($alternate->mixedPosition())->toBe(2)
        ->and($principal->mixedCount())->toBe(2)
        ->and($principal->kind)->toBe(CollectionKind::Partial)
        ->and($alternate->kind)->toBe(CollectionKind::Partial);

    $principalLines = $principal->invoiceLines
        ->mapWithKeys(fn ($line): array => [$line->invoice->displayNumber() => (float) $line->amount])
        ->all();
    $alternateLines = $alternate->invoiceLines
        ->mapWithKeys(fn ($line): array => [$line->invoice->displayNumber() => (float) $line->amount])
        ->all();

    expect($principalLines)->toBe(['19991' => 700.0, '19992' => 400.0, '19993' => 100.0])
        ->and($alternateLines)->toBe(['19993' => 300.0])
        ->and($principal->applicationSummary())->toBe('19991: 700,00 · 19992: 400,00 · 19993: 100,00');

    $pending = app(PendingCollectionQuery::class)->amountsByInvoice(alternateInvoiceIds($scenario), $scenario['tenant']->id);

    expect($pending[$scenario['invoice19991']->id])->toBe(700.0)
        ->and($pending[$scenario['invoice19992']->id])->toBe(400.0)
        ->and($pending[$scenario['invoice19993']->id])->toBe(400.0);
});

it('allows an alternate pair that leaves a small debt', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    [$principal, $alternate] = app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        alternateInvoiceIds($scenario),
        alternateSharedData(),
        ['amount' => 1200, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 290, 'payment_method' => PaymentMethod::Qr->value],
    );

    expect((float) $alternate->amount)->toBe(290.0)
        ->and($alternate->invoiceLines)->toHaveCount(1)
        ->and((float) $alternate->invoiceLines->first()?->amount)->toBe(290.0);

    $pending = app(PendingCollectionQuery::class)->amountsByInvoice(alternateInvoiceIds($scenario), $scenario['tenant']->id);

    expect($pending[$scenario['invoice19993']->id])->toBe(390.0);
});

it('rejects an alternate pair with the same payment method and creates nothing', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        alternateInvoiceIds($scenario),
        alternateSharedData(),
        ['amount' => 1200, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 300, 'payment_method' => PaymentMethod::Cash->value],
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('rejects an alternate pair whose sum exceeds the block total atomically', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        alternateInvoiceIds($scenario),
        alternateSharedData(),
        ['amount' => 1200, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 400, 'payment_method' => PaymentMethod::Qr->value],
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('rejects an alternate pair that repeats the voucher code', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        alternateInvoiceIds($scenario),
        alternateSharedData(),
        ['amount' => 1200, 'payment_method' => PaymentMethod::DepositTransfer->value, 'voucher_code' => 'V-ALT-001'],
        ['amount' => 300, 'payment_method' => PaymentMethod::Check->value, 'voucher_code' => 'V-ALT-001'],
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('registers an alternate pair over a single invoice as two partials', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    [$principal, $alternate] = app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        [$scenario['invoice19991']->id],
        alternateSharedData(['expected_total' => null]),
        ['amount' => 500, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 200, 'payment_method' => PaymentMethod::Qr->value],
    );

    expect($principal->kind)->toBe(CollectionKind::Partial)
        ->and($alternate->kind)->toBe(CollectionKind::Partial)
        ->and($principal->invoiceLines)->toHaveCount(1)
        ->and((float) $principal->invoiceLines->first()?->amount)->toBe(500.0)
        ->and((float) $alternate->invoiceLines->first()?->amount)->toBe(200.0)
        ->and($alternate->mixed_group_id)->toBe($principal->mixed_group_id);
});

it('distributes a partial block FIFO and calculates its kind', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollectionBlock::class)->handle(
        $scenario['seller'],
        alternateInvoiceIds($scenario),
        [
            'currency' => 'BOB',
            'payment_method' => PaymentMethod::Cash->value,
            'collected_on' => now()->toDateString(),
            'kind' => CollectionKind::Full->value,
            'expected_total' => 1500,
            'amount' => 1000,
        ],
    );

    $lines = $event->invoiceLines
        ->mapWithKeys(fn ($line): array => [$line->invoice->displayNumber() => (float) $line->amount])
        ->all();

    expect((float) $event->amount)->toBe(1000.0)
        ->and($event->kind)->toBe(CollectionKind::Partial)
        ->and($lines)->toBe(['19991' => 700.0, '19992' => 300.0]);
});

it('auto-accepts both events of the pair when the tenant is configured', function () {
    $scenario = alternateScenario(['auto_accept_collections' => true]);
    $this->actingAs($scenario['seller']);

    [$principal, $alternate] = app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        alternateInvoiceIds($scenario),
        alternateSharedData(),
        ['amount' => 1200, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 300, 'payment_method' => PaymentMethod::Qr->value],
    );

    expect($principal->status)->toBe(CollectionStatus::Accepted)
        ->and($alternate->status)->toBe(CollectionStatus::Accepted)
        ->and($principal->erp_docnum)->toBeNull()
        ->and($alternate->erp_docnum)->toBeNull();
});

it('registers an alternate pair from the create page over a block', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoice19991']->id)
        ->call('toggleInvoiceSelection', $scenario['invoice19992']->id)
        ->call('toggleInvoiceSelection', $scenario['invoice19993']->id)
        ->call('openConfirmation')
        ->assertSet('showConfirmation', true)
        ->assertSee('Con cobro alterno')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('withAlternate', true)
        ->assertSet('alternatePaymentMethod', PaymentMethod::Qr->value)
        ->set('amount', '1200')
        ->set('alternateAmount', '300')
        ->assertSee('Deuda restante')
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $events = CollectionEvent::query()->orderBy('number')->get();

    expect($events)->toHaveCount(2)
        ->and((float) $events[0]->amount)->toBe(1200.0)
        ->and((float) $events[1]->amount)->toBe(300.0)
        ->and($events[0]->mixed_group_id)->not->toBeNull()
        ->and($events[1]->mixed_group_id)->toBe($events[0]->mixed_group_id);
});

it('rejects an alternate pair over the total from the create page', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create')
        ->call('toggleInvoiceSelection', $scenario['invoice19991']->id)
        ->call('toggleInvoiceSelection', $scenario['invoice19992']->id)
        ->call('toggleInvoiceSelection', $scenario['invoice19993']->id)
        ->call('openConfirmation')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('withAlternate', true)
        ->set('amount', '1200')
        ->set('alternateAmount', '400')
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasErrors('alternateAmount');

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('registers a flash alternate pair from the action', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    [$principal, $alternate] = app(RegisterFlashCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        [
            'flash_invoice_number' => '3001',
            'flash_cardcode' => 'C-ALT-01',
            'flash_customer_name' => 'Cliente Alterno Flash',
            'collected_on' => now()->toDateString(),
            'notes' => null,
            'delivery_note_number' => null,
        ],
        ['amount' => 1200, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 300, 'payment_method' => PaymentMethod::Qr->value],
    );

    expect(CollectionEvent::query()->count())->toBe(2)
        ->and((float) $principal->amount)->toBe(1200.0)
        ->and((float) $alternate->amount)->toBe(300.0)
        ->and($principal->mixed_group_id)->not->toBeNull()
        ->and($alternate->mixed_group_id)->toBe($principal->mixed_group_id)
        ->and($principal->applicationSummary())->toBe('3001: 1.200,00');
});

it('registers a flash alternate pair from the flash page', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->assertOk()
        ->assertSee('Con cobro alterno')
        ->set('amount', '1200')
        ->set('flashInvoiceNumber', '3002')
        ->set('flashCardcode', 'C-ALT-02')
        ->set('flashCustomerName', 'Cliente Flash Alterno')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('withAlternate', true)
        ->assertSet('alternatePaymentMethod', PaymentMethod::Qr->value)
        ->set('alternateAmount', '300')
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $events = CollectionEvent::query()->orderBy('number')->get();

    expect($events)->toHaveCount(2)
        ->and($events[0]->mixed_group_id)->not->toBeNull()
        ->and($events[1]->mixed_group_id)->toBe($events[0]->mixed_group_id);
});

it('reports each line of the application detail and replaces Moneda with Aplicación in the xlsx', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        alternateInvoiceIds($scenario),
        alternateSharedData(),
        ['amount' => 1200, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 300, 'payment_method' => PaymentMethod::Qr->value],
    );

    $events = CollectionEvent::query()->with(['invoice.customer', 'invoiceLines.invoice', 'seller'])->orderBy('number')->get();
    $data = CollectionReportData::fromEvents($events);
    $rows = $data->rowsByCreatedAt();

    expect($rows[0]['application'])->toBe('19991: 700,00 · 19992: 400,00 · 19993: 100,00')
        ->and($rows[1]['application'])->toBe('19993: 300,00');

    $contents = app(CollectionReportXlsxGenerator::class)->generate(
        $events,
        [
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'status' => [],
            'payment_method' => [],
            'seller_user_id' => [],
            'city' => [],
            'currency' => [],
        ],
        [
            'tenantName' => $scenario['tenant']->name,
            'sellerNames' => null,
            'statusLabel' => null,
            'paymentMethodLabel' => null,
            'generatedByName' => $scenario['seller']->name,
            'cityNames' => null,
        ],
    );

    $path = tempnam(sys_get_temp_dir(), 'cobranzas-alt-');
    file_put_contents((string) $path, $contents);

    try {
        $workbook = (new XlsxReader)->load((string) $path);
    } finally {
        unlink((string) $path);
    }

    $sheet = $workbook->getSheetByName('Detalle');

    expect($sheet?->getCell('J6')->getValue())->toBe('Aplicación')
        ->and($sheet?->getCell('J7')->getValue())->toBe('19991: 700,00 · 19992: 400,00 · 19993: 100,00')
        ->and($sheet?->getCell('J8')->getValue())->toBe('19993: 300,00');
});

it('prints the mixed payment position and application lines on the receipt', function () {
    $scenario = alternateScenario();
    $this->actingAs($scenario['seller']);

    [$principal] = app(RegisterCollectionWithAlternate::class)->handle(
        $scenario['seller'],
        alternateInvoiceIds($scenario),
        alternateSharedData(),
        ['amount' => 1200, 'payment_method' => PaymentMethod::Cash->value],
        ['amount' => 300, 'payment_method' => PaymentMethod::Qr->value],
    );

    $code = app(IssueVerificationCode::class)->handle($scenario['seller'], $principal);

    $this->actingAs($scenario['seller'])
        ->get(route('verification.print', $code->code))
        ->assertOk()
        ->assertSee('Total conjunto')
        ->assertSee('APLICACIÓN:')
        ->assertSee('700,00')
        ->assertSee('100,00');
});

it('persists the auto-accept switch from the tenant form', function () {
    $platformAdmin = User::factory()->platformAdmin()->create();
    $tenant = Tenant::factory()->create(['code' => 'AUTOAC', 'auto_accept_collections' => false]);

    $this->actingAs($platformAdmin);

    Livewire::test('pages::admin.tenants')
        ->call('edit', $tenant->id)
        ->assertSee('Aceptar cobros automáticamente')
        ->set('autoAcceptCollections', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($tenant->fresh()->auto_accept_collections)->toBeTrue();
});
