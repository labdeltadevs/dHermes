<?php

use App\Actions\Export\DeleteExports;
use App\Actions\Export\RequestExport;
use App\Enums\CollectionStatus;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Jobs\GenerateExport;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Export;
use App\Models\Invoice;
use App\Models\SalesRep;
use App\Models\User;
use App\Notifications\ExportFailed;
use App\Notifications\ExportReady;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function exportFlowScenario(): array
{
    $tenant = tenantContext(['code' => 'EXP']);
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'Santa Cruz');
    $supervisor = memberFor($tenant, TenantRole::Supervisor);
    $otherSeller = memberFor($tenant, TenantRole::Collector, city: 'La Paz');

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Export',
        'cardcode' => 'C-EXP-01',
    ]);

    $invoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-EXP-1',
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    CollectionEvent::factory()->accepted()->create([
        'tenant_id' => $tenant->id,
        'invoice_id' => $invoice->id,
        'seller_user_id' => $seller->id,
        'amount' => 100,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'number' => 1,
        'number_code' => 'EXP-000000001',
    ]);

    return compact('tenant', 'rep', 'seller', 'supervisor', 'otherSeller');
}

/**
 * @return array{from: string, to: string, status: string, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}
 */
function exportFlowFilters(array $overrides = []): array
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

it('queues the export without generating anything inline', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::collection-reports')
        ->call('requestExport', ExportType::CollectionReportXlsx->value)
        ->assertHasNoErrors()
        ->assertSee('Exportación en cola');

    Queue::assertPushed(GenerateExport::class);

    $this->assertDatabaseHas('exports', [
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportXlsx->value,
        'status' => ExportStatus::Queued->value,
    ]);

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.requested',
        'entity' => Export::class,
    ]);

    expect(Storage::disk('exports')->allFiles())->toBe([]);
});

it('generates the file in the job, stores its checksum and notifies the owner', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $export = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportXlsx,
        exportFlowFilters(),
    )->refresh();

    expect($export->status)->toBe(ExportStatus::Done)
        ->and($export->checksum)->toBe(hash('sha256', Storage::disk('exports')->get((string) $export->path)))
        ->and($export->file_name)->toMatch('/^cobranzas_\d{4}-\d{2}-\d{2}_a_\d{4}-\d{2}-\d{2}_[0-9a-f]{16}\.xlsx$/')
        ->and($export->expires_at?->greaterThan(now()))->toBeTrue();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.generated',
        'entity_id' => $export->id,
    ]);

    $notification = $scenario['supervisor']->fresh()->notifications()->firstOrFail();

    expect($notification->type)->toBe(ExportReady::class)
        ->and($notification->data['title'])->toBe('Exportación lista')
        ->and($notification->data['url'])->toBe('/exportaciones/'.$export->id.'/descargar');
});

it('reuses an identical pending export instead of dispatching another', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $first = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportPdf,
        exportFlowFilters(),
    );

    $second = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportPdf,
        exportFlowFilters(),
    );

    expect($second->id)->toBe($first->id)
        ->and(Export::query()->count())->toBe(1);

    Queue::assertPushed(GenerateExport::class, 1);
});

it('rejects a fourth pending export for the same user', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    foreach (range(1, 3) as $days) {
        app(RequestExport::class)->handle(
            $scenario['supervisor'],
            ExportType::CollectionReportPdf,
            exportFlowFilters(['from' => now()->subDays($days)->toDateString()]),
        );
    }

    expect(fn () => app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportPdf,
        exportFlowFilters(['from' => now()->subDays(9)->toDateString()]),
    ))->toThrow(ValidationException::class);
});

it('fails the job without generating a file when the owner lost access', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $export = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportXlsx,
        exportFlowFilters(),
    );

    $scenario['supervisor']->forceFill(['active' => false])->saveQuietly();

    (new GenerateExport($export->id))->handle();

    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and($export->fresh()->error)->toContain('Ya no tienes acceso')
        ->and(Storage::disk('exports')->allFiles())->toBe([])
        ->and($scenario['supervisor']->fresh()->notifications()->where('type', ExportFailed::class)->exists())->toBeTrue();
});

it('downloads the export for its owner with the checksum header', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $export = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportXlsx,
        exportFlowFilters(),
    )->refresh();

    $response = $this->actingAs($scenario['supervisor'])
        ->get(route('exports.download', $export->id));

    $response->assertOk();
    $response->assertHeader('X-Export-Checksum', $export->checksum);
    $response->assertHeader('Content-Type', ExportType::CollectionReportXlsx->contentType());
    expect($response->headers->get('content-disposition'))->toContain($export->file_name);
});

it('forbids another user from downloading the export', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $export = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportXlsx,
        exportFlowFilters(),
    );

    $this->actingAs($scenario['otherSeller'])
        ->get(route('exports.download', $export->id))
        ->assertForbidden();
});

it('returns conflict while queued and gone once expired', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $export = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportPdf,
        exportFlowFilters(),
    );

    $this->actingAs($scenario['supervisor'])
        ->get(route('exports.download', $export->id))
        ->assertStatus(409);

    $export->forceFill([
        'status' => ExportStatus::Done,
        'expires_at' => now()->subDay(),
    ])->saveQuietly();

    $this->actingAs($scenario['supervisor'])
        ->get(route('exports.download', $export->id))
        ->assertStatus(410);
});

it('rejects a tampered file and marks the export as failed', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $export = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportXlsx,
        exportFlowFilters(),
    )->refresh();

    Storage::disk('exports')->put((string) $export->path, 'contenido alterado');

    $this->actingAs($scenario['supervisor'])
        ->get(route('exports.download', $export->id))
        ->assertStatus(410);

    expect($export->fresh()->status)->toBe(ExportStatus::Failed);

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.tampered',
        'entity_id' => $export->id,
    ]);
});

it('prunes expired exports and their files but keeps fresh ones', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $fresh = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportPdf,
        exportFlowFilters(),
    )->refresh();

    $stale = Export::factory()->done()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportXlsx,
        'expires_at' => now()->subDays(8),
    ]);

    Storage::disk('exports')->put((string) $stale->path, 'viejo');

    $this->artisan('exports:prune')->assertExitCode(0);

    expect(Export::query()->find($stale->id))->toBeNull()
        ->and(Storage::disk('exports')->exists((string) $stale->path))->toBeFalse()
        ->and(Export::query()->find($fresh->id))->not->toBeNull()
        ->and(Storage::disk('exports')->exists((string) $fresh->path))->toBeTrue();
});

it('re-queues a queued export whose job no longer exists', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $export = Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
        'status' => ExportStatus::Queued,
        'created_at' => now()->subMinutes(10),
    ]);

    $this->artisan('exports:recover')->assertExitCode(0);

    expect($export->fresh()->status)->toBe(ExportStatus::Queued);

    Queue::assertPushed(GenerateExport::class, fn (GenerateExport $job): bool => $job->exportId === $export->id);

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.requeued',
        'entity_id' => $export->id,
    ]);
});

it('does not re-queue a fresh queued export within the grace period', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
        'status' => ExportStatus::Queued,
        'created_at' => now()->subMinute(),
    ]);

    $this->artisan('exports:recover')->assertExitCode(0);

    Queue::assertNotPushed(GenerateExport::class);
});

it('does not duplicate a queued export that still has its job', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $export = Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
        'status' => ExportStatus::Queued,
        'created_at' => now()->subMinutes(10),
    ]);

    DB::table('jobs')->insert([
        'queue' => 'exports',
        'payload' => json_encode(['exportId' => $export->id]),
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => now()->timestamp,
        'created_at' => now()->timestamp,
    ]);

    $this->artisan('exports:recover')->assertExitCode(0);

    Queue::assertNotPushed(GenerateExport::class);

    $this->assertDatabaseMissing('audit_events', [
        'action' => 'export.requeued',
        'entity_id' => $export->id,
    ]);
});

it('marks a stale processing export as failed and keeps a fresh one untouched', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $stale = Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
        'status' => ExportStatus::Processing,
        'created_at' => now()->subMinutes(25),
        'updated_at' => now()->subMinutes(20),
    ]);

    $fresh = Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportXlsx,
        'status' => ExportStatus::Processing,
        'created_at' => now()->subMinutes(2),
        'updated_at' => now()->subMinutes(2),
    ]);

    $this->artisan('exports:recover')->assertExitCode(0);

    expect($stale->fresh()->status)->toBe(ExportStatus::Failed)
        ->and($stale->fresh()->error)->toContain('se interrumpió')
        ->and($fresh->fresh()->status)->toBe(ExportStatus::Processing);

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.interrupted',
        'entity_id' => $stale->id,
    ]);

    expect($scenario['supervisor']->fresh()->notifications()->where('type', ExportFailed::class)->exists())->toBeTrue();
});

it('re-queues an abandoned identical pending export when requested again', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $abandoned = Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
        'status' => ExportStatus::Queued,
        'created_at' => now()->subMinutes(10),
    ]);

    $result = app(RequestExport::class)->handle(
        $scenario['supervisor'],
        ExportType::CollectionReportPdf,
        exportFlowFilters(),
    );

    expect($result->id)->toBe($abandoned->id)
        ->and(Export::query()->count())->toBe(1);

    Queue::assertPushed(GenerateExport::class, 1);

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.requeued',
        'entity_id' => $abandoned->id,
    ]);
});

it('retries a failed export from the exports page', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $export = Export::factory()->failed()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::exports')
        ->call('retry', $export->id)
        ->assertHasNoErrors();

    expect($export->fresh()->status)->toBe(ExportStatus::Queued)
        ->and($export->fresh()->error)->toBeNull();

    Queue::assertPushed(GenerateExport::class, 1);

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.requeued',
        'entity_id' => $export->id,
    ]);
});

it('forbids retrying an export owned by another user', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $export = Export::factory()->failed()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
    ]);

    $this->actingAs($scenario['otherSeller']);

    Livewire::test('pages::exports')
        ->call('retry', $export->id)
        ->assertForbidden();

    expect($export->fresh()->status)->toBe(ExportStatus::Failed);

    Queue::assertNotPushed(GenerateExport::class);
});

it('ignores a retry attempt on an export that has not failed', function () {
    $scenario = exportFlowScenario();

    Queue::fake();
    Storage::fake('exports');

    $export = Export::factory()->done()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::exports')
        ->call('retry', $export->id)
        ->assertHasNoErrors();

    expect($export->fresh()->status)->toBe(ExportStatus::Done);

    Queue::assertNotPushed(GenerateExport::class);
});

it('schedules the exports worker to poll briefly within a bounded window', function () {
    Artisan::call('schedule:list');

    $output = Artisan::output();

    expect($output)->toContain('queue:work')
        ->toContain('--queue="exports,default"')
        ->toContain('--sleep=1')
        ->toContain('--stop-when-empty-for=20')
        ->toContain('--max-time=50')
        ->toContain('exports:recover')
        ->not->toContain('--stop-when-empty ');

    $worker = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'queue:work'));

    expect($worker)->not->toBeNull()
        ->and($worker?->expiresAt)->toBe(5);
});

it('deletes finished and failed exports with their files but keeps active and other users exports', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $done = Export::factory()->done()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
    ]);
    Storage::disk('exports')->put((string) $done->path, 'contenido');

    $failed = Export::factory()->failed()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportXlsx,
    ]);

    $queued = Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
        'status' => ExportStatus::Queued,
    ]);

    $otherUserDone = Export::factory()->done()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['otherSeller']->id,
        'type' => ExportType::CollectionReportPdf,
    ]);
    Storage::disk('exports')->put((string) $otherUserDone->path, 'ajeno');

    $result = app(DeleteExports::class)->handle($scenario['supervisor']);

    expect($result)->toBe(['deleted' => 2, 'files' => 1])
        ->and(Export::query()->find($done->id))->toBeNull()
        ->and(Export::query()->find($failed->id))->toBeNull()
        ->and(Export::query()->find($queued->id))->not->toBeNull()
        ->and(Export::query()->find($otherUserDone->id))->not->toBeNull()
        ->and(Storage::disk('exports')->exists((string) $done->path))->toBeFalse()
        ->and(Storage::disk('exports')->exists((string) $otherUserDone->path))->toBeTrue();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.deleted',
        'entity_id' => $done->id,
    ]);
    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'export.deleted',
        'entity_id' => $failed->id,
    ]);
});

it('does not delete exports from another company', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $own = Export::factory()->done()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
    ]);
    Storage::disk('exports')->put((string) $own->path, 'propio');

    $otherTenant = tenantContext(['code' => 'OTR']);
    memberFor($otherTenant, TenantRole::Supervisor, user: $scenario['supervisor']);

    $otherCompany = Export::factory()->done()->create([
        'tenant_id' => $otherTenant->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportXlsx,
    ]);
    Storage::disk('exports')->put((string) $otherCompany->path, 'otra empresa');

    app(CurrentTenant::class)->set($scenario['tenant']->id);

    app(DeleteExports::class)->handle($scenario['supervisor']);

    expect(Export::query()->withoutGlobalScope('tenant')->find($own->id))->toBeNull()
        ->and(Export::query()->withoutGlobalScope('tenant')->find($otherCompany->id))->not->toBeNull()
        ->and(Storage::disk('exports')->exists((string) $own->path))->toBeFalse()
        ->and(Storage::disk('exports')->exists((string) $otherCompany->path))->toBeTrue();
});

it('forbids deleting exports without permission in the current company', function () {
    exportFlowScenario();

    $outsider = User::factory()->create();

    expect(fn () => app(DeleteExports::class)->handle($outsider))
        ->toThrow(AuthorizationException::class);
});

it('deletes all finished exports from the exports page after confirming', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $done = Export::factory()->done()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
    ]);

    $failed = Export::factory()->failed()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportXlsx,
    ]);

    $queued = Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
        'status' => ExportStatus::Queued,
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('pages::exports')
        ->assertSet('confirmingDeleteAll', false)
        ->call('askDeleteAll')
        ->assertSet('confirmingDeleteAll', true)
        ->call('deleteAll')
        ->assertSet('confirmingDeleteAll', false)
        ->assertSet('notice', '2 exportaciones borradas. Las que están en curso se conservan.')
        ->assertHasNoErrors();

    expect(Export::query()->find($done->id))->toBeNull()
        ->and(Export::query()->find($failed->id))->toBeNull()
        ->and(Export::query()->find($queued->id))->not->toBeNull();
});

it('deletes all finished exports from the export status popover', function () {
    $scenario = exportFlowScenario();

    Storage::fake('exports');

    $done = Export::factory()->done()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
    ]);

    $failed = Export::factory()->failed()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportXlsx,
    ]);

    $queued = Export::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'user_id' => $scenario['supervisor']->id,
        'type' => ExportType::CollectionReportPdf,
        'status' => ExportStatus::Queued,
    ]);

    $this->actingAs($scenario['supervisor']);

    Livewire::test('export-status')
        ->call('deleteAll')
        ->assertSet('removedCount', 2)
        ->assertHasNoErrors();

    expect(Export::query()->find($done->id))->toBeNull()
        ->and(Export::query()->find($failed->id))->toBeNull()
        ->and(Export::query()->find($queued->id))->not->toBeNull();
});
