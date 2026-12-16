<?php

use App\Enums\CollectionStatus;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Export;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptApplication;
use App\Models\SalesRep;
use App\Models\TenantUser;
use App\Models\User;
use App\Queries\CollectionQuery;
use App\Support\Collection\CollectionReportData;
use App\Support\Collection\CollectionReportFilters;
use App\Support\Collection\CollectionReportPdfGenerator;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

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
 * @return array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}
 */
function collectionReportFilters(array $overrides = []): array
{
    return array_merge([
        'from' => now()->toDateString(),
        'to' => now()->toDateString(),
        'status' => [CollectionStatus::Accepted->value],
        'payment_method' => [],
        'seller_user_id' => [],
        'city' => [],
        'currency' => [],
    ], $overrides);
}

function collectionReportWorkbook(string $contents): Spreadsheet
{
    $path = tempnam(sys_get_temp_dir(), 'cobranzas-');
    expect(is_string($path))->toBeTrue();

    file_put_contents((string) $path, $contents);

    try {
        return (new XlsxReader)->load((string) $path);
    } finally {
        unlink((string) $path);
    }
}

/**
 * Pide una exportación desde la pantalla de reportes. La cola de pruebas es
 * `sync`, así que el job corre en línea y el archivo queda en el disco falso.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{0: Export, 1: string}
 */
function collectionReportExport(User $actor, ExportType $type, array $overrides = []): array
{
    Storage::fake('exports');

    auth()->login($actor);

    $component = Livewire::test('pages::collection-reports')
        ->set('from', $overrides['from'] ?? now()->toDateString())
        ->set('to', $overrides['to'] ?? now()->toDateString())
        ->set('status', $overrides['status'] ?? [CollectionStatus::Accepted->value]);

    if (isset($overrides['paymentMethod'])) {
        $component->set('paymentMethod', $overrides['paymentMethod']);
    }

    if (isset($overrides['sellerId'])) {
        $component->set('sellerId', $overrides['sellerId']);
    }

    if (isset($overrides['city'])) {
        $component->set('city', $overrides['city']);
    }

    if (isset($overrides['currency'])) {
        $component->set('currency', $overrides['currency']);
    }

    $component->call('requestExport', $type->value)->assertHasNoErrors();

    $export = Export::query()
        ->where('user_id', $actor->id)
        ->where('type', $type->value)
        ->latest()
        ->firstOrFail();

    expect($export->status)->toBe(ExportStatus::Done);

    $contents = (string) Storage::disk('exports')->get((string) $export->path);

    return [$export, $contents];
}

/**
 * @return list<string|null>
 */
function collectionReportFirstColumn(Spreadsheet $workbook, string $sheet, string $range): array
{
    return array_map(
        fn (array $row): ?string => $row[0],
        $workbook->getSheetByName($sheet)?->rangeToArray($range) ?? [],
    );
}

it('reports only accepted collections by default grouped by payment method', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertOk()
        ->assertSee('Filtros')
        ->assertSee('Hoy')
        ->assertSee('Efectivo')
        ->assertSee('QR')
        ->assertSee('Depósito-Transferencia')
        ->assertSee('FAC-9001')
        ->assertSee('FLASH-777')
        ->assertSee('100,00')
        ->assertSee('200,00')
        ->assertSee('50,00')
        ->assertSee('Total general recibido')
        ->assertSee('750,00')
        ->assertSee('Cobrado por')
        ->assertSee($scenario['seller']->name)
        ->assertDontSee('RP-000000003');
});

it('shows the invoice reference instead of the number in the report', function () {
    $scenario = collectionReportScenario();

    $scenario['invoice']->update(['num_at_card' => 'REF-REPORTE-01']);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertSee('REF-REPORTE-01')
        ->assertDontSee('FAC-9001');
});

it('filters the report by status and payment method', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->set('status', [])
        ->assertSee('RP-000000003')
        ->set('status', [CollectionStatus::Accepted->value])
        ->set('paymentMethod', [PaymentMethod::Qr->value])
        ->assertSee('FAC-9001')
        ->assertSee('RP-000000002')
        ->assertDontSee('RP-000000001')
        ->assertDontSee('FLASH-777');
});

it('groups the report by status segments with payment methods inside', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->set('status', [CollectionStatus::Accepted->value, CollectionStatus::Pending->value])
        ->assertSee('RP-000000003')
        ->assertSeeHtml('id="report-statusgroup-accepted"')
        ->assertSeeHtml('id="report-statusgroup-pending"')
        ->assertSeeHtml('id="report-group-accepted-cash"')
        ->assertSeeHtml('id="report-group-pending-cash"')
        ->assertSee('En revisión')
        ->call('clearFilters')
        ->assertSet('status', [CollectionStatus::Accepted->value])
        ->assertDontSee('RP-000000003');
});

it('shows the voucher code and per-status arqueo in the PDF', function () {
    $scenario = collectionReportScenario();

    $scenario['flash']->update(['voucher_code' => '0011201023']);

    $this->actingAs($scenario['supervisor']);

    $filters = collectionReportFilters([
        'status' => [CollectionStatus::Accepted->value, CollectionStatus::Pending->value],
    ]);
    $events = app(CollectionQuery::class)->filtered($scenario['supervisor'], $filters)->get();

    $html = app(CollectionReportPdfGenerator::class)->generateHtml(
        $events,
        $filters,
        'Empresa Reporte',
        null,
        'En revisión, Aceptado',
        null,
        (string) $scenario['supervisor']->name,
    );

    $pendingTitle = 'Arqueo de cobranzas por método de pago — En revisión';
    $acceptedTitle = 'Arqueo de cobranzas por método de pago — Aceptado';

    expect($html)
        ->toContain('Id. voucher')
        ->toContain('0011201023')
        ->toContain($pendingTitle)
        ->toContain($acceptedTitle)
        ->and(strpos($html, $pendingTitle))
        ->toBeLessThan(strpos($html, $acceptedTitle));
});

it('shows the voucher code and per-status arqueo in the xlsx', function () {
    $scenario = collectionReportScenario();

    $scenario['flash']->update(['voucher_code' => '0011201023']);

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx, [
        'status' => [CollectionStatus::Accepted->value, CollectionStatus::Pending->value],
    ]);

    $workbook = collectionReportWorkbook($contents);

    $detail = $workbook->getSheetByName('Detalle');
    $rows = $detail?->rangeToArray('A7:N40') ?? [];
    $codes = array_column($rows, 0);
    $flashPosition = array_search('RP-000000004', $codes, true);
    $cashPosition = array_search('RP-000000001', $codes, true);

    expect($flashPosition)->not->toBeFalse()
        ->and($cashPosition)->not->toBeFalse()
        ->and($detail?->getCell('I'.((int) $flashPosition + 7))->getValue())->toBe('0011201023')
        ->and($detail?->getCell('I'.((int) $flashPosition + 7))->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($detail?->getCell('I'.((int) $cashPosition + 7))->getValue())->toBeNull();

    $summary = $workbook->getSheetByName('Resumen');
    $cells = array_map(
        fn (array $row): array => array_map(fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null, $row),
        $summary?->rangeToArray('A1:D60') ?? [],
    );
    $labels = array_column($cells, 0);

    expect($labels)
        ->toContain('Arqueo por método de pago — En revisión')
        ->toContain('Arqueo por método de pago — Aceptado');

    $pendingArqueo = array_slice($cells, (int) array_search('Arqueo por método de pago — En revisión', $labels, true));
    $acceptedArqueo = array_slice($cells, (int) array_search('Arqueo por método de pago — Aceptado', $labels, true));

    expect($pendingArqueo)
        ->toContain(['BOB', 'Efectivo', '1', '300.00'])
        ->and($acceptedArqueo)
        ->toContain(['BOB', 'Efectivo', '2', '500.00']);

    $delivery = $workbook->getSheetByName('Arqueo');
    $deliveryNames = array_filter(array_column($delivery?->rangeToArray('A7:A40') ?? [], 0));

    expect(array_values($deliveryNames))
        ->toContain($scenario['seller']->name.' — En revisión')
        ->toContain($scenario['seller']->name.' — Aceptado');

    $workbook->disconnectWorksheets();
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

    [$export, $contents] = collectionReportExport($otherTenantSeller, ExportType::CollectionReportPdf);

    expect($export->status)->toBe(ExportStatus::Done)
        ->and($contents)->not->toContain('FAC-9001');
});

it('offers PDF and XLSX downloads and no CSV export', function () {
    $scenario = collectionReportScenario();

    $this->actingAs($scenario['supervisor']);

    expect(Route::has('collections.report.csv'))->toBeFalse();
    expect(Route::has('collections.report.pdf'))->toBeFalse();
    expect(Route::has('collections.report.xlsx'))->toBeFalse();

    Livewire::test('pages::collection-reports')
        ->assertOk()
        ->assertSee('Exportar')
        ->assertSee('PDF')
        ->assertSee('Excel (.xlsx)')
        ->assertDontSee('Exportar CSV')
        ->assertSee(route('exports.index', absolute: false));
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
        ->not->toContain('<td>a')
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
        ->toContain('FAC-9001:')
        ->toContain('FAC-9002:')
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
        ->and($filters['status'])->toBe([CollectionStatus::Accepted->value]);

    $allStatuses = CollectionReportFilters::fromRequest(Request::create('/cobranzas/reportes/pdf', 'GET', [
        'status' => [],
    ]));

    $missingStatus = CollectionReportFilters::fromRequest(Request::create('/cobranzas/reportes/pdf', 'GET'));

    expect($allStatuses['status'])->toBe([])
        ->and($missingStatus['status'])->toBe([CollectionStatus::Accepted->value]);
});

it('accepts several filters in the queued PDF export', function () {
    $scenario = collectionReportScenario();

    [$export, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportPdf, [
        'paymentMethod' => [PaymentMethod::Cash->value, PaymentMethod::Qr->value],
        'sellerId' => [$scenario['seller']->id, $scenario['otherSeller']->id],
        'city' => ['Santa Cruz', 'La Paz'],
        'currency' => ['BOB'],
    ]);

    expect($export->type)->toBe(ExportType::CollectionReportPdf)
        ->and($export->filters['payment_method'])->toBe([PaymentMethod::Cash->value, PaymentMethod::Qr->value])
        ->and($export->filters['city'])->toBe(['Santa Cruz', 'La Paz'])
        ->and($contents)->toStartWith('%PDF');
});

it('redirects a user without an active membership away from the report', function () {
    collectionReportScenario();

    $this->actingAs(User::factory()->create());

    $this->get(route('exports.index'))->assertRedirect();
});

it('downloads the report as a queued PDF document', function () {
    $scenario = collectionReportScenario();

    [$export, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportPdf);

    expect($export->status)->toBe(ExportStatus::Done)
        ->and($export->file_name)->toBe('cobranzas_'.now()->toDateString().'_a_'.now()->toDateString().'.pdf')
        ->and($export->checksum)->toBe(hash('sha256', $contents))
        ->and($contents)->toStartWith('%PDF');
});

it('downloads the report as an xlsx workbook with an auditable filename', function () {
    $scenario = collectionReportScenario();

    [$export, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx);

    expect($export->checksum)->toBe(hash('sha256', $contents));

    $filename = 'cobranzas_'.now()->toDateString().'_a_'.now()->toDateString()
        .'_'.substr(hash('sha256', $contents), 0, 16).'.xlsx';

    expect($export->file_name)->toBe($filename)
        ->and($filename)->toMatch('/^cobranzas_\d{4}-\d{2}-\d{2}_a_\d{4}-\d{2}-\d{2}_[0-9a-f]{16}\.xlsx$/');

    $workbook = collectionReportWorkbook($contents);

    expect($workbook->getSheetNames())->toBe(['Detalle', 'Resumen', 'Arqueo']);

    $detail = $workbook->getSheetByName('Detalle');
    $summary = $workbook->getSheetByName('Resumen');

    expect($detail)->not->toBeNull()
        ->and($summary)->not->toBeNull();

    expect($detail?->getCell('A6')->getValue())->toBe('Identificador app')
        ->and($detail?->getCell('B6')->getValue())->toBe('UUID interno')
        ->and($detail?->getCell('I6')->getValue())->toBe('Id. voucher')
        ->and($detail?->getCell('L6')->getValue())->toBe('Fecha / hora de registro')
        ->and(collectionReportFirstColumn($workbook, 'Resumen', 'A1:A40'))
        ->toContain('Huella de datos (SHA-256)');

    $workbook->disconnectWorksheets();
});

it('lists the xlsx detail as a flat list ordered by creation date', function () {
    $scenario = collectionReportScenario();

    $scenario['flash']->forceFill(['created_at' => now()->subMinutes(90)])->saveQuietly();
    $scenario['foreign']->forceFill(['created_at' => now()->subMinutes(30)])->saveQuietly();

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx);

    $workbook = collectionReportWorkbook($contents);

    expect(array_values(array_filter(collectionReportFirstColumn($workbook, 'Detalle', 'A7:A30'))))
        ->toBe(['RP-000000004', 'RP-000000005', 'RP-000000001', 'RP-000000002']);

    $workbook->disconnectWorksheets();
});

it('writes the summary totals by currency, method and city in the xlsx', function () {
    $scenario = collectionReportScenario();

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx);

    $workbook = collectionReportWorkbook($contents);

    $summary = $workbook->getSheetByName('Resumen');
    expect($summary)->not->toBeNull();

    $cells = array_map(
        fn (array $row): array => array_map(fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null, $row),
        $summary?->rangeToArray('A1:D40') ?? [],
    );

    $labels = array_column($cells, 0);

    $huellaRow = array_search('Huella de datos (SHA-256)', $labels, true);

    expect($huellaRow)->not->toBeFalse()
        ->and($summary?->getCell('B'.((int) $huellaRow + 1))?->getValue())->toMatch('/^[0-9a-f]{64}$/');

    expect($labels)
        ->toContain('Filtros del reporte')
        ->toContain('Total general por moneda')
        ->toContain('Arqueo por método de pago — Aceptado')
        ->toContain('Totales por ciudad');

    expect($cells)->toContain(['Moneda', 'Concepto', 'Cobros', 'Monto']);

    $cityTotals = array_slice($cells, (int) array_search('Totales por ciudad', $labels, true));

    expect($cityTotals)
        ->toContain(['Ciudad', 'Moneda', 'Cobros', 'Monto'])
        ->toContain(['La Paz', 'BOB', '1', '400.00'])
        ->toContain(['Santa Cruz', 'BOB', '3', '350.00']);

    $workbook->disconnectWorksheets();
});

it('exports the xlsx applying the report filters', function () {
    $scenario = collectionReportScenario();

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx, [
        'city' => ['Santa Cruz'],
        'paymentMethod' => [PaymentMethod::Qr->value],
    ]);

    $workbook = collectionReportWorkbook($contents);

    expect(array_values(array_filter(collectionReportFirstColumn($workbook, 'Detalle', 'A7:A30'))))
        ->toBe(['RP-000000002']);

    $workbook->disconnectWorksheets();
});

it('limits the xlsx export to the collections of the current seller', function () {
    $scenario = collectionReportScenario();

    [, $contents] = collectionReportExport($scenario['seller'], ExportType::CollectionReportXlsx);

    $workbook = collectionReportWorkbook($contents);

    $codes = array_values(array_filter(collectionReportFirstColumn($workbook, 'Detalle', 'A7:A30')));

    expect($codes)->toContain('RP-000000001')
        ->and($codes)->not->toContain('RP-000000005');

    $workbook->disconnectWorksheets();
});

it('keeps user provided text out of formula cells in the xlsx detail', function () {
    $scenario = collectionReportScenario();

    $scenario['flash']->forceFill(['flash_customer_name' => '=1+1'])->saveQuietly();

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx);

    $workbook = collectionReportWorkbook($contents);

    $detail = $workbook->getSheetByName('Detalle');
    expect($detail)->not->toBeNull();

    $rows = $detail?->rangeToArray('A7:L30') ?? [];
    $position = array_search('RP-000000004', array_column($rows, 0), true);

    expect($position)->not->toBeFalse();

    $cell = $detail?->getCell('E'.((int) $position + 7));

    expect($cell?->getValue())->toBe('=1+1')
        ->and($cell?->getDataType())->toBe(DataType::TYPE_STRING);

    $workbook->disconnectWorksheets();
});

it('writes amounts and dates as numeric cells in the xlsx detail', function () {
    $scenario = collectionReportScenario();

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx);

    $workbook = collectionReportWorkbook($contents);

    $detail = $workbook->getSheetByName('Detalle');
    expect($detail)->not->toBeNull();

    $rows = $detail?->rangeToArray('A7:L30') ?? [];
    $position = array_search('RP-000000001', array_column($rows, 0), true);
    expect($position)->not->toBeFalse();

    $row = (int) $position + 7;

    expect($detail?->getCell('K'.$row)->getValue())->toBe(100.0)
        ->and($detail?->getCell('L'.$row)->getValue())->toBeFloat()
        ->and(ExcelDate::excelToDateTimeObject((float) $detail?->getCell('L'.$row)->getValue())->format('Y-m-d'))
        ->toBe(now()->toDateString());

    $workbook->disconnectWorksheets();
});

it('redirects a guest away from the xlsx export', function () {
    $this->get(route('exports.download', (string) Str::uuid()))->assertRedirect();
});

it('shows whether each payment has an attachment in the report tables', function () {
    $scenario = collectionReportScenario();

    $scenario['cash']->forceFill([
        'proof_disk' => 'local',
        'proof_path' => 'collection-proofs/cash.jpg',
        'proof_original_name' => 'comprobante-cash.jpg',
        'proof_mime_type' => 'application/octet-stream',
    ])->save();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->assertOk()
        ->assertSee('Adjunto')
        ->assertSee('Ver adjunto')
        ->assertSee('comprobante-cash.jpg');
});

it('previews an attached image proof in the report and closes the modal', function () {
    $scenario = collectionReportScenario();

    $scenario['cash']->forceFill([
        'proof_disk' => 'local',
        'proof_path' => 'collection-proofs/cash.jpg',
        'proof_original_name' => 'comprobante-cash.jpg',
        'proof_mime_type' => 'application/octet-stream',
    ])->save();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->call('openProof', $scenario['cash']->id)
        ->assertSet('proofEventId', $scenario['cash']->id)
        ->assertSet('proofIsImage', true)
        ->assertSet('proofUrl', route('collections.proof', $scenario['cash']->id))
        ->assertSee('Comprobante adjunto')
        ->assertDontSee('no se puede previsualizar')
        ->call('closeProof')
        ->assertSet('proofEventId', '')
        ->assertSet('proofUrl', '')
        ->assertSet('proofIsImage', false);
});

it('offers to open a non-image proof in a new tab from the report modal', function () {
    $scenario = collectionReportScenario();

    $scenario['cash']->forceFill([
        'proof_disk' => 'local',
        'proof_path' => 'collection-proofs/cash.pdf',
        'proof_original_name' => 'comprobante-cash.pdf',
        'proof_mime_type' => 'application/pdf',
    ])->save();

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->call('openProof', $scenario['cash']->id)
        ->assertSet('proofIsImage', false)
        ->assertSee('no se puede previsualizar')
        ->assertSee('Abrir archivo');
});

it('returns not found when opening a proof without attachment or outside the seller scope', function () {
    $scenario = collectionReportScenario();

    $scenario['foreign']->forceFill([
        'proof_disk' => 'local',
        'proof_path' => 'collection-proofs/foreign.jpg',
        'proof_mime_type' => 'image/jpeg',
    ])->save();

    $this->actingAs($scenario['seller']);

    Livewire::test('pages::collection-reports')
        ->call('openProof', $scenario['qr']->id)
        ->assertNotFound();

    Livewire::test('pages::collection-reports')
        ->call('openProof', $scenario['foreign']->id)
        ->assertNotFound();
});

it('writes the delivery blocks by collector in the xlsx Arqueo sheet', function () {
    $scenario = collectionReportScenario();

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx);

    $workbook = collectionReportWorkbook($contents);
    $sheet = $workbook->getSheetByName('Arqueo');

    expect($sheet)->not->toBeNull();

    $merges = array_keys($sheet?->getMergeCells() ?? []);

    expect($sheet?->getCell('A6')->getValue())->toBe('Cobrador')
        ->and($sheet?->getCell('B6')->getValue())->toBe('Método de pago')
        ->and($sheet?->getCell('C6')->getValue())->toBe('Monto')
        ->and($sheet?->getCell('D6')->getValue())->toBe('Recibido')
        ->and($sheet?->getCell('E6')->getValue())->toBe('Firma')
        ->and($sheet?->getPageSetup()->getRowsToRepeatAtTop())->toBe([1, 6])
        ->and($sheet?->getPageSetup()->getFitToWidth())->toBe(1);

    // Find the row for each seller (blocks are sorted by seller name)
    $sellerRow = null;
    $otherRow = null;
    for ($row = 7; $row <= 20; $row++) {
        $value = $sheet?->getCell('A'.$row)->getValue();
        if ($value === $scenario['seller']->name) {
            $sellerRow = $row;
        } elseif ($value === $scenario['otherSeller']->name) {
            $otherRow = $row;
        }
    }

    expect($sellerRow)->not->toBeNull()
        ->and($otherRow)->not->toBeNull();

    $sellerStart = $sellerRow;
    $sellerEnd = $sellerStart + 4; // 5 payment methods
    $otherStart = $otherRow;
    $otherEnd = $otherStart + 4;

    expect($merges)->toContain('A'.$sellerStart.':A'.$sellerEnd)
        ->and($merges)->toContain('E'.$sellerStart.':E'.$sellerEnd)
        ->and($merges)->toContain('A'.$otherStart.':A'.$otherEnd)
        ->and($merges)->toContain('E'.$otherStart.':E'.$otherEnd);

    expect(array_map(
        fn (int $row): mixed => $sheet?->getCell('B'.$row)->getValue(),
        range($sellerStart, $sellerEnd),
    ))->toBe(['Efectivo', 'QR', 'Depósito-Transferencia', 'Cheque', 'Otros'])
        ->and(array_map(
            fn (int $row): float => (float) $sheet?->getCell('C'.$row)->getValue(),
            range($sellerStart, $sellerEnd),
        ))->toBe([100.0, 200.0, 50.0, 0.0, 0.0]);

    foreach (range($sellerStart, $sellerEnd) as $row) {
        expect($sheet?->getCell('C'.$row)->getStyle()->getNumberFormat()->getFormatCode())
            ->toContain('BOB')
            ->and($sheet?->getCell('D'.$row)->getValue())->toBeNull();
    }

    expect($sheet?->getCell('E'.$sellerStart)->getValue())->toBeNull()
        ->and($sheet?->getStyle('A'.$sellerStart)->getBorders()->getLeft()->getBorderStyle())->toBe('thin')
        ->and($sheet?->getStyle('E'.$sellerStart)->getBorders()->getRight()->getBorderStyle())->toBe('thin');

    $workbook->disconnectWorksheets();
});

it('keeps currencies separate inside a collector block in the Arqueo sheet', function () {
    $scenario = collectionReportScenario();

    CollectionEvent::factory()->accepted()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 70,
        'currency' => 'USD',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 6,
        'number_code' => 'RP-000000006',
    ]);

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx);

    $workbook = collectionReportWorkbook($contents);
    $sheet = $workbook->getSheetByName('Arqueo');

    // Find the row for the seller (blocks are sorted by seller name)
    $sellerRow = null;
    for ($row = 7; $row <= 25; $row++) {
        $value = $sheet?->getCell('A'.$row)->getValue();
        if ($value === $scenario['seller']->name) {
            $sellerRow = $row;
            break;
        }
    }

    expect($sellerRow)->not->toBeNull();

    $sellerStart = $sellerRow;
    $sellerEnd = $sellerStart + 9; // 5 BOB + 5 USD

    expect(array_keys($sheet?->getMergeCells() ?? []))->toContain('A'.$sellerStart.':A'.$sellerEnd)
        ->and(array_map(
            fn (int $row): mixed => $sheet?->getCell('B'.$row)->getValue(),
            range($sellerStart, $sellerEnd),
        ))->toBe([
            'Efectivo',
            'QR',
            'Depósito-Transferencia',
            'Cheque',
            'Otros', // BOB
            'Efectivo',
            'QR',
            'Depósito-Transferencia',
            'Cheque',
            'Otros', // USD
        ])
        ->and(array_map(
            fn (int $row): float => (float) $sheet?->getCell('C'.$row)->getValue(),
            range($sellerStart, $sellerEnd),
        ))->toBe([100.0, 200.0, 50.0, 0.0, 0.0, 70.0, 0.0, 0.0, 0.0, 0.0])
        ->and($sheet?->getCell('C'.$sellerStart)->getStyle()->getNumberFormat()->getFormatCode())->toContain('BOB')
        ->and($sheet?->getCell('C'.($sellerStart + 5))->getStyle()->getNumberFormat()->getFormatCode())->toContain('USD');

    $workbook->disconnectWorksheets();
});

it('writes an empty message in the Arqueo sheet when there are no collections', function () {
    $scenario = collectionReportScenario();

    [, $contents] = collectionReportExport($scenario['supervisor'], ExportType::CollectionReportXlsx, [
        'from' => now()->addDay()->toDateString(),
        'to' => now()->addDay()->toDateString(),
    ]);

    $workbook = collectionReportWorkbook($contents);
    $sheet = $workbook->getSheetByName('Arqueo');

    expect($sheet?->getCell('A7')->getValue())->toBe('Sin cobros para este periodo y filtros.')
        ->and(array_keys($sheet?->getMergeCells() ?? []))->toContain('A7:E7');

    $workbook->disconnectWorksheets();
});

it('lists all payment methods and omits cancelled collections from delivery blocks', function () {
    $scenario = collectionReportScenario();

    CollectionEvent::factory()->cancelled()->create([
        'tenant_id' => $scenario['tenant']->id,
        'invoice_id' => $scenario['invoice']->id,
        'seller_user_id' => $scenario['seller']->id,
        'amount' => 999,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 7,
        'number_code' => 'RP-000000007',
    ]);

    $events = app(CollectionQuery::class)->filtered($scenario['supervisor'], collectionReportFilters([
        'status' => [CollectionStatus::Accepted->value, CollectionStatus::Cancelled->value],
    ]))->get();

    $data = CollectionReportData::fromEvents($events);
    $blocks = $data->deliveryBlocks();
    $accepted = $blocks->first(fn (array $block): bool => $block['seller'] === $scenario['seller']->name
        && $block['status'] === CollectionStatus::Accepted->value);

    expect($blocks->pluck('status')->all())->not->toContain(CollectionStatus::Cancelled->value)
        ->and($accepted['methods'])->toHaveCount(5)
        ->and(collect($accepted['methods'])->firstWhere('method', PaymentMethod::Cash->value)['total'])->toBe(100.0)
        ->and($data->rows->pluck('status_value')->all())->toContain(CollectionStatus::Cancelled->value);
});
