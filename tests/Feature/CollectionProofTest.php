<?php

use App\Actions\Collection\AcceptCollection;
use App\Actions\Collection\CancelCollection;
use App\Actions\Collection\RegisterCollection;
use App\Actions\Collection\RejectCollection;
use App\Enums\CollectionKind;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SalesRep;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function proofScenario(): array
{
    $tenant = tenantContext();
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep);

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
    ]);
    $invoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    return compact('tenant', 'rep', 'seller', 'customer', 'invoice');
}

function proofPayload(array $overrides = []): array
{
    return array_merge([
        'amount' => 200,
        'currency' => 'BOB',
        'local_amount' => 200,
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'kind' => CollectionKind::Partial,
        'notes' => 'Pago parcial',
    ], $overrides);
}

it('requires a voucher code for non cash payments', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::DepositTransfer]),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('accepts a cash collection without a voucher code', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(),
    );

    expect($event->voucher_code)->toBeNull();
});

it('accepts a QR collection without a voucher code', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::Qr]),
    );

    expect($event->payment_method)->toBe(PaymentMethod::Qr)
        ->and($event->voucher_code)->toBeNull();
});

it('rejects a duplicated voucher code inside the same tenant', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-001']),
    );

    expect(fn () => app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-001']),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(1);
});

it('allows the same voucher code in another tenant', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-001']),
    );

    $otherTenant = tenantContext();
    $otherRep = SalesRep::factory()->create(['tenant_id' => $otherTenant->id]);
    $otherSeller = memberFor($otherTenant, TenantRole::Seller, salesRep: $otherRep);
    $otherCustomer = Customer::factory()->create([
        'tenant_id' => $otherTenant->id,
        'sales_rep_id' => $otherRep->id,
    ]);
    $otherInvoice = Invoice::factory()->create([
        'tenant_id' => $otherTenant->id,
        'customer_id' => $otherCustomer->id,
        'sales_rep_id' => $otherRep->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    app(CurrentTenant::class)->set($otherTenant->id);
    $this->actingAs($otherSeller);

    $event = app(RegisterCollection::class)->handle(
        $otherSeller,
        $otherInvoice,
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-001']),
    );

    expect($event->voucher_code)->toBe('V-001')
        ->and($event->tenant_id)->toBe($otherTenant->id);
});

it('stores the proof file on the private disk and keeps its metadata', function () {
    Storage::fake('local');

    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['proof' => UploadedFile::fake()->image('comprobante.jpg')]),
    );

    $event->refresh();

    expect($event->proof_path)->not->toBeNull()
        ->and($event->proof_disk)->toBe('local')
        ->and($event->proof_original_name)->toBe('comprobante.jpg')
        ->and($event->proof_mime_type)->toBe('image/jpeg')
        ->and($event->proof_size)->not->toBeNull();

    Storage::disk('local')->assertExists($event->proof_path);
});

it('rejects a proof file with a forbidden extension', function () {
    Storage::fake('local');

    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $file = UploadedFile::fake()->create('comprobante.exe', 10);

    expect(fn () => app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['proof' => $file]),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('lets the owner download the proof of a collection', function () {
    Storage::fake('local');

    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['proof' => UploadedFile::fake()->image('comprobante.jpg')]),
    );

    $this->get(route('collections.proof', $event->id))->assertOk();
});

it('serves the proof inline so the browser can render it', function () {
    Storage::fake('local');

    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['proof' => UploadedFile::fake()->image('comprobante.jpg')]),
    );

    $response = $this->get(route('collections.proof', $event->id));

    $response->assertOk();
    $response->assertHeader('content-type', 'image/jpeg');
    $response->assertHeader('content-disposition', 'inline; filename=comprobante.jpg');
    $response->assertHeader('cache-control', 'max-age=0, must-revalidate, private');
});

it('denies the download of a proof to a user from another tenant', function () {
    Storage::fake('local');

    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['proof' => UploadedFile::fake()->image('comprobante.jpg')]),
    );

    $otherTenant = tenantContext();
    $otherRep = SalesRep::factory()->create(['tenant_id' => $otherTenant->id]);
    $otherSeller = memberFor($otherTenant, TenantRole::Seller, salesRep: $otherRep);
    app(CurrentTenant::class)->set($otherTenant->id);
    $this->actingAs($otherSeller);

    $this->get(route('collections.proof', $event->id))->assertForbidden();
});

it('returns not found when the collection has no proof attached', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(),
    );

    $this->get(route('collections.proof', $event->id))->assertNotFound();
});

it('detects an image proof from its extension even when the client sent octet-stream', function () {
    $jpg = (new CollectionEvent)->forceFill([
        'proof_path' => 'collection-proofs/tenant/event/foto.jpg',
        'proof_mime_type' => 'application/octet-stream',
    ]);

    $png = (new CollectionEvent)->forceFill([
        'proof_path' => 'collection-proofs/tenant/event/captura.png',
        'proof_mime_type' => 'application/octet-stream',
    ]);

    $pdf = (new CollectionEvent)->forceFill([
        'proof_path' => 'collection-proofs/tenant/event/comprobante.pdf',
        'proof_mime_type' => 'application/octet-stream',
    ]);

    $byMime = (new CollectionEvent)->forceFill([
        'proof_path' => 'collection-proofs/tenant/event/archivo',
        'proof_mime_type' => 'image/webp',
    ]);

    $withoutProof = (new CollectionEvent)->forceFill([
        'proof_path' => null,
        'proof_mime_type' => 'image/jpeg',
    ]);

    expect($jpg->proofIsImage())->toBeTrue()
        ->and($png->proofIsImage())->toBeTrue()
        ->and($pdf->proofIsImage())->toBeFalse()
        ->and($byMime->proofIsImage())->toBeTrue()
        ->and($withoutProof->proofIsImage())->toBeFalse();
});

it('requires the confirmation before registering a collection', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->set('amount', '200')
        ->set('kind', CollectionKind::Partial->value)
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->call('save')
        ->assertHasErrors('confirmed');

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('registers a collection with a voucher and a proof from the form', function () {
    Storage::fake('local');

    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->set('amount', '200')
        ->set('kind', CollectionKind::Partial->value)
        ->set('paymentMethod', PaymentMethod::DepositTransfer->value)
        ->set('collectedOn', now()->toDateString())
        ->set('voucherCode', 'V-777')
        ->set('proof', UploadedFile::fake()->image('comprobante.jpg'))
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $event = CollectionEvent::query()->where('invoice_id', $scenario['invoice']->id)->first();

    expect($event)->not->toBeNull()
        ->and($event->voucher_code)->toBe('V-777')
        ->and($event->proof_path)->not->toBeNull();
});

it('requires a voucher code in the form for non cash payments', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->set('amount', '200')
        ->set('kind', CollectionKind::Partial->value)
        ->set('paymentMethod', PaymentMethod::DepositTransfer->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasErrors('voucherCode');

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('surfaces a duplicated voucher code as a validation error in the form', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-888']),
    );

    $secondInvoice = Invoice::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'customer_id' => $scenario['customer']->id,
        'sales_rep_id' => $scenario['rep']->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    Livewire::test('pages::collection-create', ['invoice' => $secondInvoice->id])
        ->set('amount', '200')
        ->set('kind', CollectionKind::Partial->value)
        ->set('paymentMethod', PaymentMethod::Check->value)
        ->set('collectedOn', now()->toDateString())
        ->set('voucherCode', 'V-888')
        ->set('confirmed', true)
        ->call('save')
        ->assertHasErrors(['voucher_code' => 'unique']);
});

it('allows reusing a voucher code from a cancelled collection', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-REUSE-1']),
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
    $newEvent = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $newInvoice,
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-REUSE-1']),
    );

    expect($newEvent->voucher_code)->toBe('V-REUSE-1')
        ->and(CollectionEvent::query()->where('voucher_code', 'V-REUSE-1')->count())->toBe(2);
});

it('allows reusing a voucher code from a rejected collection', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-REUSE-2']),
    );

    // Reject the collection (requires supervisor)
    $supervisor = memberFor($scenario['tenant'], TenantRole::Supervisor, salesRep: $scenario['rep']);
    $this->actingAs($supervisor);

    app(RejectCollection::class)->handle($supervisor, $event, 'Datos inconsistentes');

    // Create a new invoice to test reuse
    $newInvoice = Invoice::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'customer_id' => $scenario['customer']->id,
        'sales_rep_id' => $scenario['rep']->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    $this->actingAs($scenario['seller']);

    // Should be able to reuse the voucher code
    $newEvent = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $newInvoice,
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-REUSE-2']),
    );

    expect($newEvent->voucher_code)->toBe('V-REUSE-2')
        ->and(CollectionEvent::query()->where('voucher_code', 'V-REUSE-2')->count())->toBe(2);
});

it('still rejects a voucher code from a pending or accepted collection', function () {
    $scenario = proofScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $scenario['invoice'],
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-ACTIVE-1']),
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

    expect(fn () => app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $newInvoice,
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-ACTIVE-1']),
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

    expect(fn () => app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $anotherInvoice,
        proofPayload(['payment_method' => PaymentMethod::Check, 'voucher_code' => 'V-ACTIVE-1']),
    ))->toThrow(ValidationException::class);
});
