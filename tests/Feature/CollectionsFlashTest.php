<?php

use App\Actions\Collection\AcceptCollection;
use App\Actions\Collection\CancelCollection;
use App\Actions\Collection\RegisterFlashCollection;
use App\Actions\Collection\RejectCollection;
use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Invoice;
use App\Support\Verification\IssueVerificationCode;
use App\Support\Verification\VerificationResult;
use App\Support\Verification\VerifyCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function flashScenario(array $tenantAttributes = []): array
{
    $tenant = tenantContext($tenantAttributes);
    $seller = memberFor($tenant, TenantRole::Seller);
    $supervisor = memberFor($tenant, TenantRole::Supervisor);

    return compact('tenant', 'seller', 'supervisor');
}

/**
 * @return array<string, mixed>
 */
function flashPayload(array $overrides = []): array
{
    return array_merge([
        'amount' => 150.50,
        'flash_invoice_number' => '1001',
        'flash_cardcode' => 'CLI-001',
        'flash_customer_name' => 'Cliente Flotante',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'notes' => 'Pago realizado en el momento',
    ], $overrides);
}

it('registers a pending flash collection without an invoice', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle($scenario['seller'], flashPayload());

    expect($event->status)->toBe(CollectionStatus::Pending)
        ->and($event->invoice_id)->toBeNull()
        ->and($event->isFlash())->toBeTrue()
        ->and($event->tenant_id)->toBe($scenario['tenant']->id)
        ->and($event->seller_user_id)->toBe($scenario['seller']->id)
        ->and((float) $event->amount)->toBe(150.5)
        ->and($event->currency)->toBe($scenario['tenant']->local_currency)
        ->and($event->flash_invoice_number)->toBe('1001')
        ->and($event->flash_cardcode)->toBe('CLI001')
        ->and($event->flash_customer_name)->toBe('Cliente Flotante')
        ->and(Invoice::query()->count())->toBe(0);

    $audit = AuditEvent::query()->where('action', 'collection.created')->firstOrFail();

    expect($audit->details['flash'])->toBeTrue()
        ->and($audit->details['flash_invoice_number'])->toBe('1001')
        ->and($audit->details['currency'])->toBe($scenario['tenant']->local_currency);
});

it('accepts a long list of invoices in a single flash collection', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $list = collect(range(1, 20))
        ->map(fn (int $index): string => str_pad((string) $index, 4, '0', STR_PAD_LEFT))
        ->implode(',');

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['flash_invoice_number' => $list]),
    );

    expect($event->flash_invoice_number)->toBe($list)
        ->and(strlen($list))->toBeGreaterThan(32);
});

it('accepts a flash invoice number longer than the previous 255 character limit', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $number = collect(range(1, 100))
        ->map(fn (int $index): string => str_pad((string) $index, 4, '0', STR_PAD_LEFT))
        ->implode(',');

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['flash_invoice_number' => $number]),
    );

    expect($event->flash_invoice_number)->toBe($number)
        ->and(strlen($number))->toBeGreaterThan(255);
});

it('rejects a flash invoice number over 1000 characters', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['flash_invoice_number' => str_repeat('1', 1001)]),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('ignores a currency supplied by the user and uses the tenant currency', function () {
    $scenario = flashScenario(['local_currency' => 'USD']);
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['currency' => 'BOB']),
    );

    expect($event->currency)->toBe('USD');
});

it('rejects flash collections from roles without the flash permission', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['supervisor']);

    expect(fn () => app(RegisterFlashCollection::class)->handle($scenario['supervisor'], flashPayload()))
        ->toThrow(AuthorizationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('requires a voucher for non-cash flash collections and keeps it unique per tenant', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => null]),
    ))->toThrow(ValidationException::class);

    app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'TRX-1']),
    );

    expect(fn () => app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'TRX-1']),
    ))->toThrow(ValidationException::class);
});

it('lets QR flash collections omit the voucher', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $withoutVoucher = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::Qr, 'voucher_code' => null]),
    );

    expect($withoutVoucher->payment_method)->toBe(PaymentMethod::Qr)
        ->and($withoutVoucher->voucher_code)->toBeNull();

    $withVoucher = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::Qr, 'voucher_code' => 'QR-001']),
    );

    expect($withVoucher->voucher_code)->toBe('QR-001');
});

it('offers the configured payment methods on the flash page', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->assertOk()
        ->assertSee('Efectivo')
        ->assertSee('QR')
        ->assertSee('Depósito-Transferencia')
        ->assertSee('Cheque')
        ->assertSee('Otros');
});

it('disables the flash submit button while saving', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->assertSee('type="submit" wire:loading.attr="disabled" wire:target="save"', false);
});

it('rejects flash collections dated in the future', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['collected_on' => now()->addDay()->toDateString()]),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('accepts a flash collection with an ERP DocNum and keeps it floating', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle($scenario['seller'], flashPayload());

    $this->actingAs($scenario['supervisor']);
    $accepted = app(AcceptCollection::class)->handle($scenario['supervisor'], $event, '100341331', true);

    expect($accepted->status)->toBe(CollectionStatus::Accepted)
        ->and($accepted->erp_docnum)->toBe('100341331')
        ->and($accepted->invoice_id)->toBeNull()
        ->and($accepted->isFlash())->toBeTrue();
});

it('issues a valid QR verification code for an accepted flash collection', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle($scenario['seller'], flashPayload());

    $this->actingAs($scenario['supervisor']);
    $accepted = app(AcceptCollection::class)->handle($scenario['supervisor'], $event, '100341331', true);

    $this->actingAs($scenario['seller']);
    $code = app(IssueVerificationCode::class)->handle($scenario['seller'], $accepted);

    expect($accepted->verificationPayload()['invoice_id'])->toBeNull()
        ->and(app(VerifyCode::class)->handle($code->code))->toBe(VerificationResult::Valid);
});

it('registers a flash collection from the page', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->assertOk()
        ->assertSee($scenario['tenant']->local_currency)
        ->set('amount', '99.90')
        ->set('flashInvoiceNumber', '2002')
        ->set('flashCardcode', 'CLI-002')
        ->set('flashCustomerName', 'Cliente Nuevo')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $event = CollectionEvent::query()->where('flash_invoice_number', '2002')->first();

    expect($event)->not->toBeNull()
        ->and($event->invoice_id)->toBeNull()
        ->and($event->flash_customer_name)->toBe('Cliente Nuevo');
});

it('validates the confirmation checkbox on the flash page', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->set('amount', '10')
        ->set('flashInvoiceNumber', '3003')
        ->set('flashCardcode', 'CLI-003')
        ->set('flashCustomerName', 'Cliente Sin Confirmar')
        ->set('collectedOn', now()->toDateString())
        ->call('save')
        ->assertHasErrors('confirmed');

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('forbids roles without the permission from opening the flash page', function () {
    $scenario = flashScenario();

    $this->actingAs($scenario['supervisor']);

    $this->withoutVite()
        ->get(route('collections.flash'))
        ->assertForbidden();

    $this->actingAs($scenario['seller']);

    $this->withoutVite()
        ->get(route('collections.flash'))
        ->assertOk();
});

it('stores the customer code normalized even when typed with spaces, symbols or lowercase', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['flash_cardcode' => ' cli-001/x ']),
    );

    expect($event->flash_cardcode)->toBe('CLI001X');
});

it('stores multiple customer codes normalized, deduplicated and separated by comma', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['flash_cardcode' => ' cli-001, CLI-002 ,cli001, --- / --- ']),
    );

    expect($event->flash_cardcode)->toBe('CLI001,CLI002');
});

it('adds and removes multiple customer codes from the flash page', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Customer::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'cardcode' => 'C-1001',
        'name' => 'Cliente Uno',
    ]);

    Customer::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'cardcode' => 'C-1002',
        'name' => 'Cliente Dos',
    ]);

    Livewire::test('pages::collection-flash')
        ->set('flashCardcode', 'C100')
        ->call('selectMatch', 'C-1001')
        ->assertSet('selectedCustomers', [
            ['cardcode' => 'C1001', 'name' => 'Cliente Uno'],
        ])
        ->assertSet('flashCustomerName', 'Cliente Uno')
        ->set('flashCardcode', 'C100')
        ->call('selectMatch', 'C-1002')
        ->assertSet('selectedCustomers', [
            ['cardcode' => 'C1001', 'name' => 'Cliente Uno'],
            ['cardcode' => 'C1002', 'name' => 'Cliente Dos'],
        ])
        ->assertSet('flashCustomerName', 'Cliente Uno, Cliente Dos')
        ->call('removeSelected', 'C1001')
        ->assertSet('selectedCustomers', [
            ['cardcode' => 'C1002', 'name' => 'Cliente Dos'],
        ])
        ->assertSet('flashCustomerName', 'Cliente Dos');
});

it('adds a typed customer code that is not in the portfolio', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->set('flashCardcode', ' cli 900 ')
        ->call('addTypedCode')
        ->assertSet('selectedCustomers', [
            ['cardcode' => 'CLI900', 'name' => ''],
        ])
        ->assertSet('flashCardcode', '');
});

it('saves multiple selected customer codes with their concatenated names', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Customer::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'cardcode' => 'C-2001',
        'name' => 'Cliente Uno',
    ]);

    Customer::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'cardcode' => 'C-2002',
        'name' => 'Cliente Dos',
    ]);

    Livewire::test('pages::collection-flash')
        ->set('flashCardcode', 'C200')
        ->call('selectMatch', 'C-2001')
        ->set('flashCardcode', 'C200')
        ->call('selectMatch', 'C-2002')
        ->set('amount', '25')
        ->set('flashInvoiceNumber', '5005')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors();

    $event = CollectionEvent::query()->where('flash_invoice_number', '5005')->firstOrFail();

    expect($event->flash_cardcode)->toBe('C2001,C2002')
        ->and($event->flash_customer_name)->toBe('Cliente Uno, Cliente Dos');
});

it('rejects a customer code without alphanumeric characters', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['flash_cardcode' => '--- / ---']),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('autocompletes the customer name from the portfolio on an exact code match', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Customer::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'cardcode' => 'C-1234',
        'name' => 'Cliente Cartera',
    ]);

    Livewire::test('pages::collection-flash')
        ->set('flashCardcode', 'c 1234')
        ->assertSet('flashCustomerName', 'Cliente Cartera')
        ->assertSet('matchedCustomerName', 'Cliente Cartera')
        ->assertSet('customerMatches', []);
});

it('offers suggestions when a partial code matches several customers', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Customer::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'cardcode' => 'C-1001',
        'name' => 'Cliente Uno',
    ]);

    Customer::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'cardcode' => 'C-1002',
        'name' => 'Cliente Dos',
    ]);

    Livewire::test('pages::collection-flash')
        ->set('flashCardcode', 'C100')
        ->assertSet('flashCustomerName', '')
        ->assertCount('customerMatches', 2)
        ->call('selectMatch', 'C-1002')
        ->assertSet('flashCustomerName', 'Cliente Dos')
        ->assertSet('matchedCustomerName', 'Cliente Dos')
        ->assertSet('customerMatches', []);
});

it('keeps the typed name when the customer code is not in the portfolio', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->set('flashCardcode', 'SIN-CLIENTE')
        ->set('flashCustomerName', 'Cliente No Registrado')
        ->assertSet('flashCustomerName', 'Cliente No Registrado')
        ->assertSet('customerMatches', []);
});

it('saves the normalized customer code from the flash page', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->set('amount', '25')
        ->set('flashInvoiceNumber', '4004')
        ->set('flashCardcode', ' cli 004 ')
        ->set('flashCustomerName', 'Cliente Normalizado')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors();

    $event = CollectionEvent::query()->where('flash_invoice_number', '4004')->firstOrFail();

    expect($event->flash_cardcode)->toBe('CLI004');
});

it('lists and searches flash collections by their declared invoice and customer', function () {
    $scenario = flashScenario();

    CollectionEvent::factory()->flash()->create([
        'tenant_id' => $scenario['tenant']->id,
        'seller_user_id' => $scenario['seller']->id,
        'flash_invoice_number' => '7777',
        'flash_cardcode' => 'CLI-777',
        'flash_customer_name' => 'Cliente Flash',
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collections')
        ->assertSee('7777')
        ->assertSee('Cliente Flash')
        ->set('search', 'Cliente Flash')
        ->assertSee('7777')
        ->set('search', 'CLI-777')
        ->assertSee('7777');
});

it('allows reusing a voucher code from a cancelled flash collection', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'FLASH-REUSE-1']),
    );

    // Cancel the collection
    app(CancelCollection::class)->handle($scenario['seller'], $event, 'Registrado por error');

    // Should be able to reuse the voucher code
    $newEvent = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'FLASH-REUSE-1']),
    );

    expect($newEvent->voucher_code)->toBe('FLASH-REUSE-1')
        ->and(CollectionEvent::query()->where('voucher_code', 'FLASH-REUSE-1')->count())->toBe(2);
});

it('allows reusing a voucher code from a rejected flash collection', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'FLASH-REUSE-2']),
    );

    // Reject the collection (requires supervisor)
    $supervisor = memberFor($scenario['tenant'], TenantRole::Supervisor);
    $this->actingAs($supervisor);

    app(RejectCollection::class)->handle($supervisor, $event, 'Datos inconsistentes');

    $this->actingAs($scenario['seller']);

    // Should be able to reuse the voucher code
    $newEvent = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'FLASH-REUSE-2']),
    );

    expect($newEvent->voucher_code)->toBe('FLASH-REUSE-2')
        ->and(CollectionEvent::query()->where('voucher_code', 'FLASH-REUSE-2')->count())->toBe(2);
});

it('still rejects a voucher code from a pending or accepted flash collection', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'FLASH-ACTIVE-1']),
    );

    expect(fn () => app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'FLASH-ACTIVE-1']),
    ))->toThrow(ValidationException::class);

    // Also test with accepted collection
    $supervisor = memberFor($scenario['tenant'], TenantRole::Supervisor);
    $this->actingAs($supervisor);

    app(AcceptCollection::class)->handle($supervisor, $event, '123456789', true);

    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['payment_method' => PaymentMethod::DepositTransfer, 'voucher_code' => 'FLASH-ACTIVE-1']),
    ))->toThrow(ValidationException::class);
});

it('allows a supervisor with the flash permission role to open and use the flash page', function () {
    $scenario = flashScenario();

    // Conceder el permiso al rol Supervisor desde la matriz
    grantRolePermission($scenario['tenant'], TenantRole::Supervisor, Permission::CollectionsCreateFlash);

    $this->actingAs($scenario['supervisor']);

    $this->withoutVite()
        ->get(route('collections.flash'))
        ->assertOk();

    $event = app(RegisterFlashCollection::class)->handle($scenario['supervisor'], flashPayload());

    expect($event->status)->toBe(CollectionStatus::Pending)
        ->and($event->isFlash())->toBeTrue();
});

it('allows a supervisor with the flash permission granted directly to the user', function () {
    $scenario = flashScenario();

    // Conceder el permiso directamente al usuario supervisor
    grantAdditionalPermission($scenario['supervisor'], $scenario['tenant'], Permission::CollectionsCreateFlash);

    $this->actingAs($scenario['supervisor']);

    $this->withoutVite()
        ->get(route('collections.flash'))
        ->assertOk();

    $event = app(RegisterFlashCollection::class)->handle($scenario['supervisor'], flashPayload());

    expect($event->status)->toBe(CollectionStatus::Pending)
        ->and($event->isFlash())->toBeTrue();
});

it('forbids admin without the flash permission by default', function () {
    $scenario = flashScenario();
    $admin = memberFor($scenario['tenant'], TenantRole::Admin);

    // Admin no tiene collections.create.flash por defecto
    expect(allowsInTenant($admin, $scenario['tenant'], Permission::CollectionsCreateFlash))->toBeFalse();

    $this->actingAs($admin);

    $this->withoutVite()
        ->get(route('collections.flash'))
        ->assertForbidden();

    expect(fn () => app(RegisterFlashCollection::class)->handle($admin, flashPayload()))
        ->toThrow(AuthorizationException::class);
});

it('rejects flash invoice number with hyphen as separator on the action', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    expect(fn () => app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['flash_invoice_number' => '12233-12234']),
    ))->toThrow(ValidationException::class);

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('accepts flash invoice numbers separated by comma on the action', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    $event = app(RegisterFlashCollection::class)->handle(
        $scenario['seller'],
        flashPayload(['flash_invoice_number' => '12233,12234']),
    );

    expect($event->flash_invoice_number)->toBe('12233,12234');
});

it('shows validation error on the flash page for hyphen-separated invoice numbers', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->set('amount', '100')
        ->set('flashInvoiceNumber', '12233-12234')
        ->set('flashCardcode', 'CLI-001')
        ->set('flashCustomerName', 'Cliente Prueba')
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasErrors('flashInvoiceNumber');

    expect(CollectionEvent::query()->count())->toBe(0);
});

it('accepts comma-separated invoice numbers on the flash page', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->set('amount', '100')
        ->set('flashInvoiceNumber', '12233,12234')
        ->set('flashCardcode', 'CLI-001')
        ->set('flashCustomerName', 'Cliente Prueba')
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $event = CollectionEvent::query()->where('flash_invoice_number', '12233,12234')->firstOrFail();

    expect($event->flash_invoice_number)->toBe('12233,12234');
});

it('validates flash invoice number format on blur via save attempt', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    // Enviar valor inválido y validar sin guardar (con solo campos requeridos mínimos)
    Livewire::test('pages::collection-flash')
        ->set('flashInvoiceNumber', '12233-12234')
        ->set('flashCardcode', 'CLI-001')
        ->set('flashCustomerName', 'Cliente Prueba')
        ->call('save')
        ->assertHasErrors('flashInvoiceNumber');

    Livewire::test('pages::collection-flash')
        ->set('flashInvoiceNumber', '12233,12234')
        ->set('flashCardcode', 'CLI-001')
        ->set('flashCustomerName', 'Cliente Prueba')
        ->set('amount', '10')
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors('flashInvoiceNumber');
});

it('shows validation error on the flash page with alternate for hyphen-separated invoice numbers', function () {
    $scenario = flashScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->set('amount', '60')
        ->set('flashInvoiceNumber', '12233-12234')
        ->set('flashCardcode', 'CLI-001')
        ->set('flashCustomerName', 'Cliente Prueba')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('withAlternate', true)
        ->set('alternatePaymentMethod', PaymentMethod::Qr->value)
        ->set('alternateAmount', '40')
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasErrors('flashInvoiceNumber');

    expect(CollectionEvent::query()->count())->toBe(0);
});
