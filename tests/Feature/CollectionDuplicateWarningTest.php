<?php

use App\Actions\Collection\RegisterCollection;
use App\Enums\CollectionKind;
use App\Enums\CollectionStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SalesRep;
use Livewire\Livewire;

function duplicateWarningScenario(): array
{
    $tenant = tenantContext(['code' => 'DUP', 'local_currency' => 'BOB']);
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep);

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Duplicado',
        'cardcode' => 'C-DUP-01',
    ]);

    $invoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-DUP-001',
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
        'due_date' => now()->addDays(2)->toDateString(),
    ]);

    $invoiceB = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-DUP-002',
        'currency' => 'BOB',
        'total' => 500,
        'balance' => 500,
        'due_date' => now()->addDays(9)->toDateString(),
    ]);

    return compact('tenant', 'rep', 'seller', 'customer', 'invoice', 'invoiceB');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function duplicateWarningPayload(array $overrides = []): array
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

function duplicateWarningPending(array $scenario, float|int|string $amount = 700, ?Invoice $invoice = null): CollectionEvent
{
    return app(RegisterCollection::class)->handle(
        $scenario['seller'],
        $invoice ?? $scenario['invoice'],
        duplicateWarningPayload(['amount' => $amount]),
    );
}

it('warns about a possible duplicate and shows the pending detail and available balance', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    $pending = duplicateWarningPending($scenario, 700);

    Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->assertOk()
        ->assertSee('Posible duplicidad de cobro')
        ->assertSee($pending->number_code)
        ->assertSee('En revisión')
        ->assertSee('Cobros sin conciliar')
        ->assertSee('700,00')
        ->assertSee('Saldo disponible para nuevos cobros')
        ->assertSee('300,00')
        ->assertSee('Entiendo que podría tratarse de un cobro duplicado y aun así quiero registrarlo.');
});

it('requires the duplicate confirmation before saving and saves after confirming it', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    duplicateWarningPending($scenario, 700);

    $component = Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->set('amount', '200')
        ->set('kind', CollectionKind::Partial->value)
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasErrors('duplicateConfirmed');

    expect(CollectionEvent::query()->count())->toBe(1);

    $component->set('duplicateConfirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    expect(CollectionEvent::query()->count())->toBe(2)
        ->and(CollectionEvent::query()->where('amount', 200)->count())->toBe(1);
});

it('counts an accepted collection without ERP DocNum as pending', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    $pending = duplicateWarningPending($scenario, 100);
    $pending->forceFill([
        'status' => CollectionStatus::Accepted,
        'erp_docnum' => null,
    ])->save();

    Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->assertOk()
        ->assertSee('Posible duplicidad de cobro')
        ->assertSee('Aceptado')
        ->assertSee('900,00');
});

it('does not warn about an accepted collection with ERP DocNum', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    $pending = duplicateWarningPending($scenario, 100);
    $pending->forceFill([
        'status' => CollectionStatus::Accepted,
        'erp_docnum' => '100341331',
    ])->save();

    Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->assertOk()
        ->assertDontSee('Posible duplicidad de cobro')
        ->assertDontSee('Entiendo que podría tratarse de un cobro duplicado');
});

it('does not warn or show the extra checkbox without pending collections', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->assertOk()
        ->assertDontSee('Posible duplicidad de cobro')
        ->assertDontSee('Entiendo que podría tratarse de un cobro duplicado')
        ->set('amount', '200')
        ->set('kind', CollectionKind::Partial->value)
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('collections.index'));

    expect(CollectionEvent::query()->count())->toBe(1);
});

it('marks invoices with pending collections in the selection step', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    duplicateWarningPending($scenario, 700);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->assertSee('Cobro pendiente')
        ->call('toggleInvoiceSelection', $scenario['invoice']->id)
        ->assertSee('Posible duplicidad de cobro')
        ->call('openConfirmation')
        ->assertSet('showConfirmation', true)
        ->assertSee('Posible duplicidad de cobro')
        ->assertSee('Entiendo que podría tratarse de un cobro duplicado y aun así quiero registrarlo.');
});

it('shows the same warning in the embedded modal form', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    duplicateWarningPending($scenario, 700);

    Livewire::test('pages::collection-create', ['embedded' => true])
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoice']->id)
        ->call('openConfirmation')
        ->assertSee('Posible duplicidad de cobro')
        ->assertSee('Entiendo que podría tratarse de un cobro duplicado y aun así quiero registrarlo.')
        ->set('amount', '200')
        ->set('kind', CollectionKind::Partial->value)
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->set('duplicateConfirmed', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('collection-created')
        ->assertNoRedirect();

    expect(CollectionEvent::query()->count())->toBe(2);
});

it('shows the remaining balance for a partial collection', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->assertOk()
        ->set('kind', CollectionKind::Partial->value)
        ->set('amount', '400')
        ->assertSee('Saldo disponible')
        ->assertSee('Saldo restante después de este cobro')
        ->assertSee('600,00');
});

it('warns in the ERP when the invoice closes while the form is open', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    $component = Livewire::test('pages::collection-create', ['invoice' => $scenario['invoice']->id])
        ->assertOk()
        ->assertDontSee('Posible duplicidad de cobro');

    $scenario['invoice']->forceFill([
        'status' => InvoiceStatus::Closed,
        'paid' => 1000,
        'balance' => 0,
    ])->save();

    $component->set('amount', '100')
        ->assertSee('Posible duplicidad de cobro')
        ->assertSee('Figura pagada en el ERP (saldo 0)');
});

it('warns that a block cannot be registered while a collection is pending', function () {
    $scenario = duplicateWarningScenario();
    $this->actingAs($scenario['seller']);

    duplicateWarningPending($scenario, 100, $scenario['invoiceB']);

    Livewire::test('pages::collection-create')
        ->assertOk()
        ->call('toggleInvoiceSelection', $scenario['invoice']->id)
        ->call('toggleInvoiceSelection', $scenario['invoiceB']->id)
        ->call('openConfirmation')
        ->assertSee('Posible duplicidad de cobro')
        ->assertSee('no podrá registrarse mientras existan cobros sin conciliar')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('collectedOn', now()->toDateString())
        ->set('confirmed', true)
        ->set('duplicateConfirmed', true)
        ->call('save')
        ->assertHasErrors('invoices');

    expect(CollectionEvent::query()->count())->toBe(1);
});
