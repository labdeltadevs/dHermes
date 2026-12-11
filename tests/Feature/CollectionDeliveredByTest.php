<?php

use App\Actions\Collection\CorrectCollectionPaymentMethod;
use App\Actions\Collection\RegisterCollection;
use App\Actions\Collection\RegisterFlashCollection;
use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\CashSession;
use App\Models\CashSessionItem;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SalesRep;
use App\Models\TenantUser;
use App\Models\User;
use App\Queries\CollectionQuery;
use App\Support\Collection\CollectionReportExportHeaders;
use App\Support\Collection\CollectionReportPdfGenerator;
use App\Support\Collection\CollectionReportXlsxGenerator;
use App\Support\Collection\DeliveredBy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;

function deliveredByScenario(): array
{
    $tenant = tenantContext(['code' => 'DLV']);
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'Santa Cruz');
    $peer = memberFor($tenant, TenantRole::Collector, city: 'Santa Cruz');
    $otherCity = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'La Paz');
    $supervisor = memberFor($tenant, TenantRole::Supervisor);

    $inactivePeer = User::factory()->create(['active' => false]);
    TenantUser::factory()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $inactivePeer->id,
        'role' => TenantRole::Collector->value,
        'city' => 'Santa Cruz',
        'active' => true,
    ]);

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Entrega',
        'cardcode' => 'C-DLV-01',
    ]);

    $invoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-DLV-1',
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    return compact('tenant', 'rep', 'seller', 'peer', 'otherCity', 'supervisor', 'inactivePeer', 'customer', 'invoice');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function deliveredByPayload(array $overrides = []): array
{
    return array_merge([
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash->value,
        'collected_on' => now()->toDateString(),
        'kind' => 'partial',
        'notes' => null,
        'voucher_code' => null,
        'proof' => null,
    ], $overrides);
}

it('registers a collection with a same-city deliverer', function () {
    $scenario = deliveredByScenario();

    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        deliveredByPayload(['delivered_by_user_id' => $scenario['peer']->id]),
    );

    expect($event->delivered_by_user_id)->toBe($scenario['peer']->id);

    $audit = AuditEvent::query()->where('action', 'collection.created')->latest('id')->first();

    expect($audit?->details['delivered_by_user_id'] ?? null)->toBe($scenario['peer']->id);
});

it('rejects a deliverer from another city', function () {
    $scenario = deliveredByScenario();

    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        deliveredByPayload(['delivered_by_user_id' => $scenario['otherCity']->id]),
    ))->toThrow(ValidationException::class);
});

it('rejects assigning yourself as deliverer', function () {
    $scenario = deliveredByScenario();

    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        deliveredByPayload(['delivered_by_user_id' => $scenario['seller']->id]),
    ))->toThrow(ValidationException::class);
});

it('rejects an inactive deliverer', function () {
    $scenario = deliveredByScenario();

    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        deliveredByPayload(['delivered_by_user_id' => $scenario['inactivePeer']->id]),
    ))->toThrow(ValidationException::class);
});

it('registers a flash collection with a same-city deliverer', function () {
    $scenario = deliveredByScenario();

    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle($scenario['seller'], [
        'amount' => 75,
        'flash_invoice_number' => 'DLV-FLASH-1',
        'flash_cardcode' => 'C-DLV-01',
        'flash_customer_name' => 'Cliente Entrega',
        'payment_method' => PaymentMethod::Qr->value,
        'delivered_by_user_id' => $scenario['peer']->id,
        'collected_on' => now()->toDateString(),
        'notes' => null,
        'voucher_code' => null,
        'proof' => null,
    ]);

    expect($event->delivered_by_user_id)->toBe($scenario['peer']->id);
});

it('rejects a flash deliverer from another city', function () {
    $scenario = deliveredByScenario();

    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterFlashCollection::class)->handle($scenario['seller'], [
        'amount' => 75,
        'flash_invoice_number' => 'DLV-FLASH-2',
        'flash_cardcode' => 'C-DLV-01',
        'flash_customer_name' => 'Cliente Entrega',
        'payment_method' => PaymentMethod::Qr->value,
        'delivered_by_user_id' => $scenario['otherCity']->id,
        'collected_on' => now()->toDateString(),
        'notes' => null,
        'voucher_code' => null,
        'proof' => null,
    ]))->toThrow(ValidationException::class);
});

it('lists only active same-city peers as deliverer candidates', function () {
    $scenario = deliveredByScenario();

    $ids = DeliveredBy::candidatesFor($scenario['seller'])->pluck('user_id')->all();

    expect($ids)->toContain($scenario['peer']->id)
        ->and($ids)->not->toContain($scenario['seller']->id)
        ->and($ids)->not->toContain($scenario['otherCity']->id)
        ->and($ids)->not->toContain($scenario['inactivePeer']->id)
        ->and($ids)->not->toContain($scenario['supervisor']->id);
});

it('lets a supervisor correct the payment method without touching the amount or signature', function () {
    $scenario = deliveredByScenario();

    $event = CollectionEvent::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'delivered_by_user_id' => $scenario['peer']->id,
        'amount' => 250,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Pending,
        'number' => 41,
        'number_code' => 'DLV-000000041',
    ]);

    $payloadBefore = $event->verificationPayload();

    $this->actingAs($scenario['supervisor']);

    $corrected = app(CorrectCollectionPaymentMethod::class)->handle(
        $scenario['supervisor'],
        $event,
        PaymentMethod::Qr,
    );

    expect($corrected->payment_method)->toBe(PaymentMethod::Qr)
        ->and((float) $corrected->amount)->toBe(250.0)
        ->and($corrected->verificationPayload())->toBe($payloadBefore);

    $audit = AuditEvent::query()
        ->where('action', 'collection.payment_method_corrected')
        ->where('entity_id', $event->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->details['previous_payment_method'] ?? null)->toBe('cash')
        ->and($audit?->details['new_payment_method'] ?? null)->toBe('qr');
});

it('syncs the payment method of the linked cash session item', function () {
    $scenario = deliveredByScenario();

    $event = CollectionEvent::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 300,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Pending,
        'number' => 42,
        'number_code' => 'DLV-000000042',
    ]);

    $session = CashSession::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'seller_user_id' => $scenario['seller']->id,
        'currency' => 'BOB',
    ]);

    $item = CashSessionItem::create([
        'tenant_id' => $scenario['tenant']->id,
        'cash_session_id' => $session->id,
        'collection_event_id' => $event->id,
        'payment_method' => PaymentMethod::Cash,
        'amount' => 300,
    ]);

    $this->actingAs($scenario['supervisor']);

    app(CorrectCollectionPaymentMethod::class)->handle($scenario['supervisor'], $event, PaymentMethod::Qr->value);

    expect($item->fresh()->payment_method)->toBe(PaymentMethod::Qr);
});

it('forbids a seller from correcting the payment method', function () {
    $scenario = deliveredByScenario();

    $event = CollectionEvent::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Pending,
        'number' => 43,
        'number_code' => 'DLV-000000043',
    ]);

    $this->actingAs($scenario['seller']);

    expect(fn () => app(CorrectCollectionPaymentMethod::class)->handle(
        $scenario['seller'],
        $event,
        PaymentMethod::Qr,
    ))->toThrow(AuthorizationException::class);

    expect($event->fresh()->payment_method)->toBe(PaymentMethod::Cash);
});

it('does not allow correcting a rejected collection', function () {
    $scenario = deliveredByScenario();

    $event = CollectionEvent::factory()->rejected()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 44,
        'number_code' => 'DLV-000000044',
    ]);

    $this->actingAs($scenario['supervisor']);

    expect(fn () => app(CorrectCollectionPaymentMethod::class)->handle(
        $scenario['supervisor'],
        $event,
        PaymentMethod::Qr,
    ))->toThrow(AuthorizationException::class);
});

it('updates the payment method from the reports combobox autosave', function () {
    $scenario = deliveredByScenario();

    $event = CollectionEvent::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'delivered_by_user_id' => $scenario['peer']->id,
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Accepted,
        'number' => 45,
        'number_code' => 'DLV-000000045',
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertOk()
        ->assertSee($scenario['peer']->name)
        ->call('updatePaymentMethod', $event->id, PaymentMethod::Qr->value)
        ->assertHasNoErrors()
        ->assertSeeHtml('id="report-statusgroup-accepted"')
        ->assertSeeHtml('id="report-group-accepted-qr"')
        ->assertDontSeeHtml('id="report-group-accepted-cash"');

    expect($event->fresh()->payment_method)->toBe(PaymentMethod::Qr);
});

it('accepts a payment method correction to the current method without changes', function () {
    $scenario = deliveredByScenario();

    $event = CollectionEvent::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'delivered_by_user_id' => $scenario['peer']->id,
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Accepted,
        'number' => 47,
        'number_code' => 'DLV-000000047',
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->call('updatePaymentMethod', $event->id, PaymentMethod::Cash->value)
        ->assertHasNoErrors();

    expect($event->fresh()->payment_method)->toBe(PaymentMethod::Cash);
});

it('rejects an invalid payment method correction from the reports combobox', function () {
    $scenario = deliveredByScenario();

    $event = CollectionEvent::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'delivered_by_user_id' => $scenario['peer']->id,
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Accepted,
        'number' => 48,
        'number_code' => 'DLV-000000048',
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->call('updatePaymentMethod', $event->id, 'bitcoin')
        ->assertHasErrors('payment_method');

    expect($event->fresh()->payment_method)->toBe(PaymentMethod::Cash);
});

it('shows the deliverer in the PDF and XLSX exports', function () {
    $scenario = deliveredByScenario();

    $event = CollectionEvent::factory()->accepted()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'delivered_by_user_id' => $scenario['peer']->id,
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 46,
        'number_code' => 'DLV-000000046',
    ]);

    $filters = [
        'from' => now()->toDateString(),
        'to' => now()->toDateString(),
        'status' => [CollectionStatus::Accepted->value],
        'payment_method' => [],
        'seller_user_id' => [],
        'city' => [],
        'currency' => [],
    ];

    $events = app(CollectionQuery::class)->filtered($scenario['supervisor'], $filters)->get();
    $headers = CollectionReportExportHeaders::for($scenario['supervisor'], $filters);

    $html = app(CollectionReportPdfGenerator::class)->generateHtml(
        $events,
        $filters,
        $scenario['tenant']->name,
        null,
        CollectionStatus::Accepted->label(),
        null,
        $scenario['supervisor']->name,
    );

    expect($html)->toContain('Entregado Por')
        ->and($html)->toContain($scenario['peer']->name);

    $bytes = app(CollectionReportXlsxGenerator::class)->generate($events, $filters, $headers);

    $path = tempnam(sys_get_temp_dir(), 'dlv-');
    file_put_contents((string) $path, $bytes);

    try {
        $workbook = (new XlsxReader)->load((string) $path);
    } finally {
        unlink((string) $path);
    }

    $detail = $workbook->getSheetByName('Detalle');

    expect($detail?->getCell('N6')->getValue())->toBe('Entregado Por');

    $values = $detail?->rangeToArray('A7:N10') ?? [];
    $row = collect($values)->first(fn (array $candidate): bool => ($candidate[0] ?? null) === 'DLV-000000046');

    expect($row)->not->toBeNull()
        ->and($row[13] ?? null)->toBe($scenario['peer']->name);

    $workbook->disconnectWorksheets();

    expect($event->fresh()->delivered_by_user_id)->toBe($scenario['peer']->id);
});
