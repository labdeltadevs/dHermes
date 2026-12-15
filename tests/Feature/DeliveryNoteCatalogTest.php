<?php

use App\Enums\CollectionKind;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\DeliveryNoteInvoice;
use App\Models\ErpDeliveryNote;
use App\Models\Invoice;
use App\Models\InvoiceDeliveryNote;
use App\Models\SalesRep;
use App\Models\Tenant;
use App\Queries\DeliveryNoteCatalogQuery;
use App\Support\Tenancy\CurrentTenant;
use Livewire\Livewire;

function deliveryNoteCatalogScenario(): array
{
    $tenant = tenantContext(['name' => 'Empresa Remisiones']);
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep);

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Remisiones',
        'cardcode' => 'CLI-DN01',
    ]);
    $otherCustomer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Ajeno Remisiones',
        'cardcode' => 'CLI-DN02',
    ]);

    $invoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);
    $otherInvoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $otherCustomer->id,
        'sales_rep_id' => $rep->id,
        'currency' => 'BOB',
        'total' => 500,
        'balance' => 500,
    ]);

    return compact('tenant', 'rep', 'seller', 'customer', 'otherCustomer', 'invoice', 'otherInvoice');
}

it('searches catalog notes by customer with leading-zero-insensitive matching and linked notes first', function () {
    $scenario = deliveryNoteCatalogScenario();
    $tenantId = $scenario['tenant']->id;

    $linked = ErpDeliveryNote::factory()->create([
        'tenant_id' => $tenantId,
        'docentry' => '900001',
        'number' => '00100',
        'customer_id' => $scenario['customer']->id,
        'doc_date' => now()->subDays(5)->toDateString(),
    ]);
    DeliveryNoteInvoice::factory()->create([
        'tenant_id' => $tenantId,
        'delivery_note_id' => $linked->id,
        'invoice_id' => $scenario['invoice']->id,
    ]);

    $exact = ErpDeliveryNote::factory()->create([
        'tenant_id' => $tenantId,
        'docentry' => '900002',
        'number' => '100',
        'customer_id' => $scenario['customer']->id,
        'doc_date' => now()->toDateString(),
    ]);
    ErpDeliveryNote::factory()->create([
        'tenant_id' => $tenantId,
        'docentry' => '900003',
        'number' => '2100',
        'customer_id' => $scenario['customer']->id,
    ]);
    ErpDeliveryNote::factory()->create([
        'tenant_id' => $tenantId,
        'docentry' => '900004',
        'number' => '001009',
        'customer_id' => $scenario['customer']->id,
        'cancelled' => true,
    ]);
    ErpDeliveryNote::factory()->create([
        'tenant_id' => $tenantId,
        'docentry' => '900005',
        'number' => '100',
        'customer_id' => $scenario['otherCustomer']->id,
    ]);
    ErpDeliveryNote::factory()->create([
        'tenant_id' => $tenantId,
        'docentry' => '900006',
        'number' => '3100',
        'customer_id' => $scenario['customer']->id,
    ]);
    InvoiceDeliveryNote::factory()->create([
        'tenant_id' => $tenantId,
        'invoice_id' => $scenario['otherInvoice']->id,
        'number' => '3100',
    ]);

    $results = app(DeliveryNoteCatalogQuery::class)->searchForInvoice($tenantId, '100', $scenario['invoice']);

    expect($results->first()?->id)->toBe($linked->id)
        ->and($results->pluck('id')->all())->toContain($exact->id)
        ->and($results->pluck('number')->all())->toContain('2100')
        ->and($results->pluck('customer_id')->unique()->all())->toBe([$scenario['customer']->id])
        ->and($results->pluck('number')->all())->not->toContain('3100')
        ->and($results->pluck('number')->all())->not->toContain('001009');
});

it('isolates catalog search by tenant and searches tenant-wide without customers', function () {
    $scenario = deliveryNoteCatalogScenario();

    $own = ErpDeliveryNote::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'docentry' => '910001',
        'number' => '00500',
        'customer_id' => $scenario['customer']->id,
    ]);

    $otherTenant = Tenant::factory()->create();
    app(CurrentTenant::class)->set($otherTenant->id);
    $foreign = ErpDeliveryNote::factory()->create([
        'tenant_id' => $otherTenant->id,
        'docentry' => '910002',
        'number' => '00500',
        'customer_id' => null,
    ]);
    app(CurrentTenant::class)->set($scenario['tenant']->id);

    $query = app(DeliveryNoteCatalogQuery::class);
    $forInvoice = $query->searchForInvoice($scenario['tenant']->id, '500', $scenario['invoice']);
    $tenantWide = $query->searchForCustomers($scenario['tenant']->id, '500', []);

    expect($forInvoice->pluck('id')->all())->toBe([$own->id])
        ->and($tenantWide->pluck('id')->all())->toBe([$own->id])
        ->and($tenantWide->pluck('id')->all())->not->toContain($foreign->id);
});

it('finds an exact catalog number ignoring leading zeros', function () {
    $scenario = deliveryNoteCatalogScenario();

    $note = ErpDeliveryNote::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'docentry' => '920001',
        'number' => '00100',
        'customer_id' => $scenario['customer']->id,
    ]);

    $query = app(DeliveryNoteCatalogQuery::class);

    expect($query->findExact($scenario['tenant']->id, '100', [$scenario['customer']->id])?->id)->toBe($note->id)
        ->and($query->findExact($scenario['tenant']->id, '9999', [$scenario['customer']->id]))->toBeNull();
});

it('suggests and saves a catalog delivery note from the collection page', function () {
    $scenario = deliveryNoteCatalogScenario();
    $invoice = $scenario['invoice'];

    $note = ErpDeliveryNote::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'docentry' => '930001',
        'number' => '00100',
        'customer_id' => $scenario['customer']->id,
        'doc_date' => now()->toDateString(),
    ]);
    DeliveryNoteInvoice::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'delivery_note_id' => $note->id,
        'invoice_id' => $invoice->id,
    ]);

    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['invoice' => $invoice->id])
        ->assertOk()
        ->set('deliveryNotes.'.$invoice->id, '100')
        ->assertSet('deliveryNoteSources.'.$invoice->id, 'catalog')
        ->assertSee('00100')
        ->assertSee('Encontrada en ERP')
        ->assertSee('Vinculada a esta factura')
        ->call('pickDeliveryNoteSuggestion', $invoice->id, '00100')
        ->assertSet('deliveryNotes.'.$invoice->id, '00100')
        ->set('amount', '1000')
        ->set('kind', CollectionKind::Full->value)
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $saved = InvoiceDeliveryNote::query()
        ->withoutGlobalScope('tenant')
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('invoice_id', $invoice->id)
        ->first();

    expect($saved?->number)->toBe('00100');
});

it('saves a manual delivery note when it is not in the catalog', function () {
    $scenario = deliveryNoteCatalogScenario();
    $invoice = $scenario['invoice'];

    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['invoice' => $invoice->id])
        ->assertOk()
        ->set('deliveryNotes.'.$invoice->id, '77777')
        ->assertSet('deliveryNoteSources.'.$invoice->id, 'manual')
        ->assertSee('Manual: se guardará como nota escrita.')
        ->set('amount', '1000')
        ->set('kind', CollectionKind::Full->value)
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $saved = InvoiceDeliveryNote::query()
        ->withoutGlobalScope('tenant')
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('invoice_id', $invoice->id)
        ->first();

    expect($saved?->number)->toBe('77777');
});

it('suggests and saves a catalog delivery note from the flash page', function () {
    $scenario = deliveryNoteCatalogScenario();

    ErpDeliveryNote::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'docentry' => '940001',
        'number' => '00200',
        'customer_id' => $scenario['customer']->id,
    ]);
    ErpDeliveryNote::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'docentry' => '940002',
        'number' => '00200',
        'customer_id' => $scenario['otherCustomer']->id,
    ]);

    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->assertOk()
        ->set('flashCardcode', $scenario['customer']->cardcode)
        ->set('deliveryNoteNumber', '200')
        ->assertSet('deliveryNoteSource', 'catalog')
        ->assertSee('00200')
        ->assertSee('Encontrada en ERP')
        ->call('pickDeliveryNoteSuggestion', '00200')
        ->assertSet('deliveryNoteNumber', '00200')
        ->set('amount', '25')
        ->set('flashInvoiceNumber', '2001')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $event = CollectionEvent::query()
        ->withoutGlobalScope('tenant')
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('delivery_note_number', '00200')
        ->first();

    expect($event?->isFlash())->toBeTrue();
});

it('saves a manual delivery note from the flash page when it is not in the catalog', function () {
    $scenario = deliveryNoteCatalogScenario();

    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-flash')
        ->assertOk()
        ->set('deliveryNoteNumber', '88888')
        ->assertSet('deliveryNoteSource', 'manual')
        ->assertSee('Manual: se guardará como nota escrita.')
        ->set('amount', '25')
        ->set('flashInvoiceNumber', '2002')
        ->set('flashCardcode', 'CLI-DN01')
        ->set('flashCustomerName', 'Cliente Manual')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    $event = CollectionEvent::query()
        ->withoutGlobalScope('tenant')
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('delivery_note_number', '88888')
        ->first();

    expect($event?->isFlash())->toBeTrue();
});
