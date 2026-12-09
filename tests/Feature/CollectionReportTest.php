<?php

use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptApplication;
use App\Models\SalesRep;
use App\Models\TenantUser;
use App\Models\User;
use App\Queries\CollectionQuery;
use App\Support\Collection\CollectionReportFilters;
use App\Support\Collection\CollectionReportPdfGenerator;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

function collectionReportScenario(): array
{
    $tenant = tenantContext(['code' => 'RP']);

    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'Santa Cruz');
    $supervisor = memberFor($tenant, TenantRole::Supervisor);
    $otherSeller = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'La Paz');

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Reporte',
        'cardcode' => 'C-REP-01',
    ]);

    $invoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-9001',
        'currency' => 'BOB',
        'total' => 5000,
        'balance' => 5000,
    ]);

    $otherInvoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-9002',
        'currency' => 'BOB',
        'total' => 5000,
        'balance' => 5000,
    ]);

    $cash = CollectionEvent::factory()->accepted()->create([
        'tenant_id' => $tenant->id,
        'invoice_id' => $invoice->id,
        'seller_user_id' => $seller->id,
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 1,
        'number_code' => 'RP-000000001',
    ]);

    $qr = CollectionEvent::factory()->accepted()->create([
        'tenant_id' => $tenant->id,
        'invoice_id' => $invoice->id,
        'seller_user_id' => $seller->id,
        'amount' => 200,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Qr,
        'collected_on' => now()->toDateString(),
        'number' => 2,
        'number_code' => 'RP-000000002',
    ]);

    $pending = CollectionEvent::factory()->create([
        'tenant_id' => $tenant->id,
        'invoice_id' => $invoice->id,
        'seller_user_id' => $seller->id,
        'amount' => 300,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Pending,
        'number' => 3,
        'number_code' => 'RP-000000003',
    ]);

    $flash = CollectionEvent::factory()->accepted()->flash()->create([
        'tenant_id' => $tenant->id,
        'seller_user_id' => $seller->id,
        'amount' => 50,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::DepositTransfer,
        'collected_on' => now()->toDateString(),
        'number' => 4,
        'number_code' => 'RP-000000004',
        'flash_invoice_number' => 'FLASH-777',
        'flash_cardcode' => 'C-FLASH',
        'flash_customer_name' => 'Cliente Flash',
    ]);

    $foreign = CollectionEvent::factory()->accepted()->create([
        'tenant_id' => $tenant->id,
        'invoice_id' => $otherInvoice->id,
        'seller_user_id' => $otherSeller->id,
        'amount' => 400,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 5,
        'number_code' => 'RP-000000005',
    ]);

    return compact(
        'tenant',
        'seller',
        'supervisor',
        'otherSeller',
        'customer',
        'invoice',
        'otherInvoice',
        'cash',
        'qr',
        'pending',
        'flash',
        'foreign',
    );
}

/**
 * @return array{from: string, to: string, status: string, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}
 */
function collectionReportFilters(array $overrides = []): array
{
    return array_merge([
        'from' => now()->toDateString(),
        'to' => now()->toDateString(),
        'status' => CollectionStatus::Accepted->value,
        'payment_method' => [],
        'seller_user_id' => [],
        'city' => [],
        'currency' => [],
    ], $overrides);
}

it('reports only accepted collections by default grouped by payment method', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertOk()
        ->assertSee('Efectivo')
        ->assertSee('QR')
        ->assertSee('Depósito-Transferencia')
        ->assertSee('FAC-9001')
        ->assertSee('FLASH-777')
        ->assertSee('100,00')
        ->assertSee('200,00')
        ->assertSee('50,00')
        ->assertSee('Total general de pagos recibidos')
        ->assertSee('750,00')
        ->assertSee('Cobrado por')
        ->assertSee($scenario['seller']->name)
        ->assertDontSee('RP-000000003');
});

it('filters the report by status and payment method', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->set('status', '')
        ->assertSee('RP-000000003')
        ->set('status', CollectionStatus::Accepted->value)
        ->set('paymentMethod', [PaymentMethod::Qr->value])
        ->assertSee('FAC-9001')
        ->assertSee('RP-000000002')
        ->assertDontSee('RP-000000001')
        ->assertDontSee('FLASH-777');
});

it('shows a seller only their own collections in the report', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-reports')
        ->assertOk()
        ->assertSee('FAC-9001')
        ->assertDontSee('FAC-9002');
});

it('does not expose another tenant collections in the PDF', function () {
    collectionReportScenario();

    $otherTenant = tenantContext(['code' => 'OTRO']);
    $otherRep = SalesRep::factory()->create(['tenant_id' => $otherTenant->id]);
    $otherTenantSeller = memberFor($otherTenant, TenantRole::Seller, salesRep: $otherRep);
    app(CurrentTenant::class)->set($otherTenant->id);

    $this->actingAs($otherTenantSeller);

    $response = $this->get(route('collections.report.pdf'));

    expect($response)->assertOk();
    expect($response->getContent())->not->toContain('FAC-9001');
});

it('offers only the PDF download and no CSV export', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    expect(Route::has('collections.report.csv'))->toBeFalse();

    Livewire::test('pages::collection-reports')
        ->assertOk()
        ->assertSee('Descargar PDF')
        ->assertDontSee('Exportar CSV');
});

it('renders the PDF report with a single payment method column, arqueo and user identification', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    $filters = collectionReportFilters();
    $events = app(CollectionQuery::class)->filtered($scenario['supervisor'], $filters)->get();

    $html = app(CollectionReportPdfGenerator::class)->generateHtml(
        $events,
        $filters,
        'Empresa Reporte',
        null,
        CollectionStatus::Accepted->label(),
        null,
        (string) $scenario['supervisor']->name,
    );

    expect($html)
        ->toContain('Forma de pago')
        ->toContain('Cobrado por')
        ->toContain($scenario['seller']->name)
        ->toContain('Arqueo de cobranzas por método de pago')
        ->toContain('Total general de pagos recibidos')
        ->toContain('Generado por:')
        ->toContain((string) $scenario['supervisor']->name)
        ->toContain('N° reporte:')
        ->toContain('RP-000000001')
        ->toContain('FLASH-777')
        ->toContain('Depósito-Transferencia')
        ->toContain('500,00')
        ->toContain('750,00')
        ->not->toContain('Identificador interno')
        ->not->toContain('Subtotal')
        ->not->toContain('RP-000000003');
});

it('lists every invoice of a single payment separated by commas', function () {
    $scenario = collectionReportScenario();

    $receipt = Receipt::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'customer_id' => $scenario['customer']->id,
        'number' => '900100',
        'currency' => 'BOB',
        'total' => 600,
    ]);

    ReceiptApplication::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'receipt_id' => $receipt->id,
        'invoice_id' => $scenario['invoice']->id,
        'invtype' => '13',
    ]);

    ReceiptApplication::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'receipt_id' => $receipt->id,
        'invoice_id' => $scenario['otherInvoice']->id,
        'invtype' => '13',
    ]);

    CollectionEvent::factory()->accepted()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 600,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Check,
        'collected_on' => now()->toDateString(),
        'number' => 6,
        'number_code' => 'RP-000000006',
        'erp_docnum' => '900100',
    ]);

    CollectionEvent::factory()->accepted()->flash()->create([
        'tenant_id' => $scenario['tenant']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 75,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 7,
        'number_code' => 'RP-000000007',
        'flash_invoice_number' => 'FAC-A , FAC-B,FAC-C',
        'flash_cardcode' => 'C-MULTI',
        'flash_customer_name' => 'Cliente Multi',
    ]);

    $this->actingAs($scenario['supervisor']);

    $filters = collectionReportFilters();
    $events = app(CollectionQuery::class)->filtered($scenario['supervisor'], $filters)->get();

    $html = app(CollectionReportPdfGenerator::class)->generateHtml(
        $events,
        $filters,
        'Empresa Reporte',
        null,
        CollectionStatus::Accepted->label(),
        null,
        (string) $scenario['supervisor']->name,
    );

    expect($html)
        ->toContain('FAC-9001, FAC-9002')
        ->toContain('FAC-A, FAC-B, FAC-C');
});

it('allows an approver to filter the report by seller', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertSee('FAC-9002')
        ->set('sellerId', [$scenario['seller']->id])
        ->assertSee('FAC-9001')
        ->assertDontSee('FAC-9002');
});

it('allows an approver to filter the report by several sellers at once', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->set('sellerId', [$scenario['seller']->id])
        ->assertSee('FAC-9001')
        ->assertDontSee('FAC-9002')
        ->set('sellerId', [$scenario['seller']->id, $scenario['otherSeller']->id])
        ->assertSee('FAC-9001')
        ->assertSee('FAC-9002')
        ->set('sellerId', [])
        ->assertSee('FAC-9002');
});

it('filters the report by city', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertSee('FAC-9002')
        ->set('city', ['Santa Cruz'])
        ->assertSee('FAC-9001')
        ->assertDontSee('FAC-9002')
        ->set('city', ['La Paz'])
        ->assertSee('FAC-9002')
        ->assertDontSee('FAC-9001')
        ->set('city', ['Santa Cruz', 'La Paz'])
        ->assertSee('FAC-9001')
        ->assertSee('FAC-9002')
        ->set('city', [])
        ->assertSee('FAC-9002');
});

it('finds historical collections by city after the seller changes role', function () {
    $scenario = collectionReportScenario();

    TenantUser::query()
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('user_id', $scenario['seller']->id)
        ->update(['role' => TenantRole::Admin->value]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->set('city', ['Santa Cruz'])
        ->assertSee('FAC-9001')
        ->assertDontSee('FAC-9002');
});

it('shows the totals by city in the report', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertSee('Totales por ciudad')
        ->assertSee('Santa Cruz')
        ->assertSee('La Paz')
        ->assertSee('350,00')
        ->assertSee('400,00');
});

it('allows filtering the report by several payment methods at once', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->set('paymentMethod', [PaymentMethod::Cash->value, PaymentMethod::Qr->value])
        ->assertSee('RP-000000001')
        ->assertSee('RP-000000002')
        ->assertSee('RP-000000005')
        ->assertDontSee('FLASH-777')
        ->assertDontSee('RP-000000004');
});

it('allows filtering the report by several currencies at once', function () {
    $scenario = collectionReportScenario();

    CollectionEvent::factory()->accepted()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 10,
        'currency' => 'USD',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 8,
        'number_code' => 'RP-000000008',
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertSee('RP-000000008')
        ->set('currency', ['BOB'])
        ->assertSee('RP-000000001')
        ->assertDontSee('RP-000000008')
        ->set('currency', ['BOB', 'USD'])
        ->assertSee('RP-000000001')
        ->assertSee('RP-000000008')
        ->set('currency', ['USD'])
        ->assertDontSee('RP-000000001')
        ->assertSee('RP-000000008');
});

it('renders the report header with several sellers and payment methods', function () {
    $scenario = collectionReportScenario();

    $filters = collectionReportFilters([
        'payment_method' => [PaymentMethod::Cash->value, PaymentMethod::Qr->value],
        'seller_user_id' => [$scenario['seller']->id, $scenario['otherSeller']->id],
        'city' => ['Santa Cruz', 'La Paz'],
        'currency' => ['BOB', 'USD'],
    ]);

    $this->actingAs($scenario['supervisor']);

    $events = app(CollectionQuery::class)->filtered($scenario['supervisor'], $filters)->get();

    $html = app(CollectionReportPdfGenerator::class)->generateHtml(
        $events,
        $filters,
        'Empresa Reporte',
        'Ana, Beto',
        CollectionStatus::Accepted->label(),
        'Efectivo, QR',
        (string) $scenario['supervisor']->name,
        'Santa Cruz, La Paz',
    );

    expect($html)
        ->toContain('Vendedor(es):')
        ->toContain('Ana, Beto')
        ->toContain('Ciudad(es):')
        ->toContain('Santa Cruz, La Paz')
        ->toContain('Método(s):')
        ->toContain('Efectivo, QR')
        ->toContain('BOB, USD');
});

it('includes the city column and totals by city in the PDF', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    $filters = collectionReportFilters();
    $events = app(CollectionQuery::class)->filtered($scenario['supervisor'], $filters)->get();

    $html = app(CollectionReportPdfGenerator::class)->generateHtml(
        $events,
        $filters,
        'Empresa Reporte',
        null,
        CollectionStatus::Accepted->label(),
        null,
        (string) $scenario['supervisor']->name,
    );

    expect($html)
        ->toContain('Ciudad')
        ->toContain('Totales por ciudad')
        ->toContain('Santa Cruz')
        ->toContain('La Paz');
});

it('normalizes repeated report filters and ignores invalid values', function () {
    $request = Request::create('/cobranzas/reportes/pdf', 'GET', [
        'payment_method' => [PaymentMethod::Cash->value, 'inexistente', PaymentMethod::Cash->value],
        'seller_user_id' => ['vendedor-a', 'vendedor-b', ''],
        'city' => ['Santa Cruz', 'Santa Cruz', ''],
        'currency' => ['BOB'],
        'status' => 'inexistente',
    ]);

    $filters = CollectionReportFilters::fromRequest($request);

    expect($filters['payment_method'])->toBe([PaymentMethod::Cash->value])
        ->and($filters['seller_user_id'])->toBe(['vendedor-a', 'vendedor-b'])
        ->and($filters['city'])->toBe(['Santa Cruz'])
        ->and($filters['currency'])->toBe(['BOB'])
        ->and($filters['status'])->toBe(CollectionStatus::Accepted->value);
});

it('accepts several filters in the PDF download query string', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    $response = $this->get(route('collections.report.pdf', [
        'from' => now()->toDateString(),
        'to' => now()->toDateString(),
        'payment_method' => [PaymentMethod::Cash->value, PaymentMethod::Qr->value],
        'seller_user_id' => [$scenario['seller']->id, $scenario['otherSeller']->id],
        'city' => ['Santa Cruz', 'La Paz'],
        'currency' => ['BOB'],
    ]));

    $response->assertOk();
    $response->assertHeader('content-type', 'application/pdf');

    expect($response->getContent())->toStartWith('%PDF');
});

it('redirects a user without an active membership away from the report', function () {
    collectionReportScenario();

    $this->actingAs(User::factory()->create());

    $this->get(route('collections.report.pdf'))->assertRedirect();
});

it('downloads the report as a PDF document', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    $response = $this->get(route('collections.report.pdf', [
        'from' => now()->toDateString(),
        'to' => now()->toDateString(),
    ]));

    $response->assertOk();
    $response->assertHeader('content-type', 'application/pdf');
    $response->assertHeader(
        'content-disposition',
        'attachment; filename="cobranzas_'.now()->toDateString().'_a_'.now()->toDateString().'.pdf"',
    );

    expect($response->getContent())->toStartWith('%PDF');
});
