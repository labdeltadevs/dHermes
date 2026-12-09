<?php

use App\Actions\Cash\ApproveCashSession;
use App\Actions\Collection\CancelCollection;
use App\Actions\Collection\RejectCollection;
use App\Enums\CashSessionStatus;
use App\Enums\CollectionStatus;
use App\Enums\ExportType;
use App\Enums\PaymentMethod;
use App\Enums\TenantRole;
use App\Models\CashSession;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Export;
use App\Models\Invoice;
use App\Models\SalesRep;
use App\Notifications\CashSessionRejected;
use App\Notifications\CollectionCancelled;
use App\Notifications\CollectionRejected;
use App\Notifications\ExportReady;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

function notificationScenario(): array
{
    $tenant = tenantContext(['code' => 'NTF']);
    $rep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);
    $seller = memberFor($tenant, TenantRole::Seller, salesRep: $rep, city: 'Santa Cruz');
    $supervisor = memberFor($tenant, TenantRole::Supervisor);

    $customer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $rep->id,
        'name' => 'Cliente Aviso',
        'cardcode' => 'C-NTF-01',
    ]);

    $invoice = Invoice::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_rep_id' => $rep->id,
        'number' => 'FAC-NTF-1',
        'currency' => 'BOB',
        'total' => 1000,
        'balance' => 1000,
    ]);

    $pending = CollectionEvent::factory()->create([
        'tenant_id' => $tenant->id,
        'invoice_id' => $invoice->id,
        'seller_user_id' => $seller->id,
        'amount' => 250,
        'currency' => 'BOB',
        'payment_method' => PaymentMethod::Cash,
        'collected_on' => now()->toDateString(),
        'status' => CollectionStatus::Pending,
        'number' => 1,
        'number_code' => 'NTF-000000001',
    ]);

    return compact('tenant', 'rep', 'seller', 'supervisor', 'customer', 'invoice', 'pending');
}

it('notifies the seller when their collection is rejected', function () {
    $scenario = notificationScenario();

    Notification::fake();

    $this->actingAs($scenario['supervisor']);

    app(RejectCollection::class)->handle($scenario['supervisor'], $scenario['pending'], 'Comprobante ilegible');

    Notification::assertSentTo(
        $scenario['seller'],
        CollectionRejected::class,
        fn (CollectionRejected $notification): bool => $notification->toDatabase($scenario['seller'])['kind'] === 'danger'
            && str_contains($notification->toDatabase($scenario['seller'])['message'], 'Comprobante ilegible')
            && $notification->toDatabase($scenario['seller'])['url'] === '/cobranzas',
    );
});

it('notifies the seller when their collection is cancelled by a supervisor', function () {
    $scenario = notificationScenario();

    Notification::fake();

    $this->actingAs($scenario['supervisor']);

    app(CancelCollection::class)->handle($scenario['supervisor'], $scenario['pending'], 'Registro duplicado');

    Notification::assertSentTo(
        $scenario['seller'],
        CollectionCancelled::class,
        fn (CollectionCancelled $notification): bool => $notification->toDatabase($scenario['seller'])['kind'] === 'warning'
            && str_contains($notification->toDatabase($scenario['seller'])['message'], 'Registro duplicado'),
    );
});

it('does not notify a seller who cancels their own collection', function () {
    $scenario = notificationScenario();

    Notification::fake();

    $this->actingAs($scenario['seller']);

    app(CancelCollection::class)->handle($scenario['seller'], $scenario['pending'], 'Me equivoqué de monto');

    Notification::assertNothingSentTo($scenario['seller']);
});

it('notifies the seller when their cash session is rejected', function () {
    $scenario = notificationScenario();

    $session = CashSession::factory()->submitted()->create([
        'tenant_id' => $scenario['tenant']->id,
        'seller_user_id' => $scenario['seller']->id,
        'status' => CashSessionStatus::Submitted,
    ]);

    Notification::fake();

    $this->actingAs($scenario['supervisor']);

    app(ApproveCashSession::class)->reject($scenario['supervisor'], $session, 'Falta el conteo de monedas');

    Notification::assertSentTo(
        $scenario['seller'],
        CashSessionRejected::class,
        fn (CashSessionRejected $notification): bool => str_contains(
            $notification->toDatabase($scenario['seller'])['message'],
            'Falta el conteo de monedas',
        ),
    );
});

it('shows the notifications page and marks everything as read', function () {
    $scenario = notificationScenario();

    $scenario['seller']->notify(new CollectionRejected(
        $scenario['pending']->forceFill(['rejection_reason' => 'Sin comprobante']),
        $scenario['tenant']->name,
        $scenario['supervisor']->name,
    ));

    $this->actingAs($scenario['seller']);

    Livewire::test('pages::notifications')
        ->assertOk()
        ->assertSee('Cobranza rechazada')
        ->assertSee('Sin comprobante')
        ->call('markAllRead');

    expect($scenario['seller']->fresh()->unreadNotifications()->count())->toBe(0);
});

it('opens a notification, marks it read and switches to its tenant', function () {
    $scenario = notificationScenario();

    $otherTenant = tenantContext(['code' => 'NTF2']);
    $otherSellerMembership = memberFor($otherTenant, TenantRole::Seller, user: $scenario['seller']);
    $otherExport = Export::factory()->create([
        'tenant_id' => $otherTenant->id,
        'user_id' => $scenario['seller']->id,
        'type' => ExportType::CollectionReportXlsx,
    ]);

    $scenario['seller']->notify(new ExportReady($otherExport, $otherTenant->name));

    $notification = $scenario['seller']->notifications()->latest()->firstOrFail();

    $this->actingAs($scenario['seller'])
        ->withSession(['tenant_id' => $scenario['tenant']->id]);

    $this->get(route('notifications.open', $notification->id))
        ->assertRedirect('/exportaciones/'.$otherExport->id.'/descargar')
        ->assertSessionHas('tenant_id', $otherTenant->id);

    expect($notification->fresh()->read_at)->not->toBeNull()
        ->and($otherSellerMembership->active)->toBeTrue();
});

it('purges old read notifications and keeps unread and recent ones', function () {
    $scenario = notificationScenario();
    $seller = $scenario['seller'];

    $seller->notify(new CollectionRejected($scenario['pending'], $scenario['tenant']->name));
    $seller->notify(new CollectionRejected($scenario['pending'], $scenario['tenant']->name));
    $seller->notify(new CollectionRejected($scenario['pending'], $scenario['tenant']->name));

    $rows = $seller->notifications()->orderBy('created_at')->get();

    $rows[0]->forceFill([
        'created_at' => now()->subDays(100),
        'read_at' => now()->subDays(99),
    ])->saveQuietly();

    $rows[1]->forceFill(['created_at' => now()->subDays(100)])->saveQuietly();

    $this->artisan('notifications:purge')->assertExitCode(0);

    $remaining = $seller->fresh()->notifications()->pluck('id')->all();

    expect($remaining)->not->toContain($rows[0]->id)
        ->and($remaining)->toContain($rows[1]->id)
        ->and($remaining)->toContain($rows[2]->id);
});

it('redirects a guest away from the notifications page', function () {
    $this->get(route('notifications.index'))->assertRedirect();
});
