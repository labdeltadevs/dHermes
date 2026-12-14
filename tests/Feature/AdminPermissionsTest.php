<?php

use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\CollectionEvent;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptApplication;
use App\Models\SalesRep;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Queries\ReceiptQuery;
use App\Queries\SellerPortfolioQuery;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

function permissionsScenario(): array
{
    $tenant = tenantContext(['name' => 'Empresa Principal']);
    $admin = memberFor($tenant, TenantRole::Admin);
    $supervisor = memberFor($tenant, TenantRole::Supervisor);
    $seller = memberFor($tenant, TenantRole::Seller);
    $collector = memberFor($tenant, TenantRole::Collector);
    $collectorWithoutPerm = memberFor($tenant, TenantRole::Collector);

    $salesRep = SalesRep::factory()->create(['tenant_id' => $tenant->id]);

    $ownCustomer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $salesRep->id,
        'collector_user_id' => $collector->id,
        'name' => 'Cliente Asignado',
    ]);

    $otherCustomer = Customer::factory()->create([
        'tenant_id' => $tenant->id,
        'sales_rep_id' => $salesRep->id,
        'collector_user_id' => $collectorWithoutPerm->id,
        'name' => 'Cliente Otro Cobrador',
    ]);

    $ownInvoice = Invoice::factory()->create([
        'customer_id' => $ownCustomer->id,
        'sales_rep_id' => $salesRep->id,
        'balance' => 1000,
    ]);

    $otherInvoice = Invoice::factory()->create([
        'customer_id' => $otherCustomer->id,
        'sales_rep_id' => $salesRep->id,
        'balance' => 2000,
    ]);

    $otherTenant = Tenant::factory()->create(['name' => 'Empresa Ajena']);
    app(CurrentTenant::class)->set($otherTenant->id);
    $foreignCollector = memberFor($otherTenant, TenantRole::Collector);
    $foreignCustomer = Customer::factory()->create([
        'tenant_id' => $otherTenant->id,
        'collector_user_id' => $foreignCollector->id,
    ]);
    $foreignInvoice = Invoice::factory()->create([
        'customer_id' => $foreignCustomer->id,
        'balance' => 3000,
    ]);
    app(CurrentTenant::class)->set($tenant->id);

    return compact(
        'tenant',
        'admin',
        'supervisor',
        'seller',
        'collector',
        'collectorWithoutPerm',
        'salesRep',
        'ownCustomer',
        'otherCustomer',
        'ownInvoice',
        'otherInvoice',
        'foreignInvoice',
        'foreignCollector',
        'otherTenant',
    );
}

it('lets an admin access the permissions panel', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->assertOk()
        ->assertSee('Permisos')
        ->assertSee($scenario['collector']->email);
});

it('forbids non-admins from accessing the permissions panel', function () {
    $scenario = permissionsScenario();

    foreach (['supervisor', 'seller', 'collector'] as $role) {
        $this->actingAs($scenario[$role])
            ->get(route('admin.permissions'))
            ->assertForbidden();
    }
});

it('lists only active users with roles that have additional permissions', function () {
    $scenario = permissionsScenario();

    $inactiveCollector = memberFor($scenario['tenant'], TenantRole::Collector);
    TenantUser::query()->where('user_id', $inactiveCollector->id)->update(['active' => false]);

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->assertOk()
        ->assertSee($scenario['collector']->email)
        ->assertSee($scenario['collectorWithoutPerm']->email)
        ->assertDontSee($inactiveCollector->email)
        ->assertDontSee($scenario['seller']->email)
        ->assertDontSee($scenario['supervisor']->email)
        ->assertDontSee($scenario['admin']->email);
});

it('shows the switch for PortfolioViewAll for collectors', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->assertOk()
        ->assertSee('Ver toda la cartera');
});

it('grants the permission to a collector and audits it', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    $component = Livewire::test('pages::admin.permissions')
        ->call('togglePermission', $scenario['collectorWithoutPerm']->id, Permission::PortfolioViewAll->value)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['collectorWithoutPerm'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'user.permission_granted',
        'entity' => 'user',
        'entity_id' => $scenario['collectorWithoutPerm']->id,
    ]);

    $audit = AuditEvent::query()->latest()->firstOrFail();
    expect($audit->details['permission'])->toBe(Permission::PortfolioViewAll->value)
        ->and($audit->details['permission_label'])->toBe('Ver toda la cartera')
        ->and($audit->details['role'])->toBe(TenantRole::Collector->value);
});

it('revokes the permission from a collector and audits it', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    $this->actingAs($scenario['admin']);

    $component = Livewire::test('pages::admin.permissions')
        ->call('togglePermission', $scenario['collector']->id, Permission::PortfolioViewAll->value)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeFalse();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'user.permission_revoked',
        'entity' => 'user',
        'entity_id' => $scenario['collector']->id,
    ]);
});

it('does not allow granting non-additional permissions', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('togglePermission', $scenario['collector']->id, Permission::UsersManage->value);

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::UsersManage))->toBeFalse();
});

it('isolates permissions between tenants', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('togglePermission', $scenario['collector']->id, Permission::PortfolioViewAll->value)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();
    expect(allowsInTenant($scenario['foreignCollector'], $scenario['otherTenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('does not allow operating on users from another tenant', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('togglePermission', $scenario['foreignCollector']->id, Permission::PortfolioViewAll->value);

    expect(allowsInTenant($scenario['foreignCollector'], $scenario['otherTenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('revokes additional permissions when role changes', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();

    $membership = TenantUser::query()
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('user_id', $scenario['collector']->id)
        ->firstOrFail();
    $membership->update(['role' => TenantRole::Seller]);

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('revokes additional permissions when membership is deactivated', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();

    $membership = TenantUser::query()
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('user_id', $scenario['collector']->id)
        ->firstOrFail();
    $membership->update(['active' => false]);

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('revokes additional permissions when membership is deleted', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();

    $membership = TenantUser::query()
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('user_id', $scenario['collector']->id)
        ->firstOrFail();
    $membership->delete();

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('collector with PortfolioViewAll sees all open invoices', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    $ids = app(SellerPortfolioQuery::class)
        ->for($scenario['collector'])
        ->pluck('id')
        ->all();

    expect($ids)
        ->toContain($scenario['ownInvoice']->id)
        ->and($ids)->toContain($scenario['otherInvoice']->id);
});

it('collector without PortfolioViewAll sees only assigned invoices', function () {
    $scenario = permissionsScenario();

    // collectorWithoutPerm has otherCustomer assigned, so should see otherInvoice
    $ids = app(SellerPortfolioQuery::class)
        ->for($scenario['collectorWithoutPerm'])
        ->pluck('id')
        ->all();

    expect($ids)->toBe([$scenario['otherInvoice']->id])
        ->and($ids)->not->toContain($scenario['ownInvoice']->id);
});

it('collector with PortfolioViewAll sees all receipts', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    $ownReceipt = Receipt::factory()->create(['customer_id' => $scenario['ownCustomer']->id]);
    ReceiptApplication::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'receipt_id' => $ownReceipt->id,
        'invoice_id' => $scenario['ownInvoice']->id,
        'applied_amount' => 100,
    ]);

    $otherReceipt = Receipt::factory()->create(['customer_id' => $scenario['otherCustomer']->id]);
    ReceiptApplication::factory()->create([
        'tenant_id' => $scenario['tenant']->id,
        'receipt_id' => $otherReceipt->id,
        'invoice_id' => $scenario['otherInvoice']->id,
        'applied_amount' => 200,
    ]);

    $receipts = app(ReceiptQuery::class)
        ->for($scenario['collector'])
        ->get();

    expect($receipts->count())->toBe(2);
});

it('collector with PortfolioViewAll can access any customer', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    expect($scenario['collector']->canAccessCustomer($scenario['ownCustomer']))->toBeTrue()
        ->and($scenario['collector']->canAccessCustomer($scenario['otherCustomer']))->toBeTrue();
});

it('collector with PortfolioViewAll can access any invoice', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    expect($scenario['collector']->canAccessInvoice($scenario['ownInvoice']))->toBeTrue()
        ->and($scenario['collector']->canAccessInvoice($scenario['otherInvoice']))->toBeTrue();
});

it('collector with PortfolioViewAll can access any receipt', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    $ownReceipt = Receipt::factory()->create(['customer_id' => $scenario['ownCustomer']->id]);
    $otherReceipt = Receipt::factory()->create(['customer_id' => $scenario['otherCustomer']->id]);

    expect($scenario['collector']->canAccessReceipt($ownReceipt))->toBeTrue()
        ->and($scenario['collector']->canAccessReceipt($otherReceipt))->toBeTrue();
});

it('collector with PortfolioViewAll can create collections on any invoice', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    expect(Gate::forUser($scenario['collector'])->allows('create', [CollectionEvent::class, $scenario['ownInvoice']]))->toBeTrue()
        ->and(Gate::forUser($scenario['collector'])->allows('create', [CollectionEvent::class, $scenario['otherInvoice']]))->toBeTrue();
});

it('collector with PortfolioViewAll still sees only own collection events', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    $ownEvent = CollectionEvent::factory()->create([
        'invoice_id' => $scenario['ownInvoice']->id,
        'seller_user_id' => $scenario['collector']->id,
    ]);

    $otherEvent = CollectionEvent::factory()->create([
        'invoice_id' => $scenario['otherInvoice']->id,
        'seller_user_id' => $scenario['collectorWithoutPerm']->id,
    ]);

    expect(Gate::forUser($scenario['collector'])->allows('view', $ownEvent))->toBeTrue()
        ->and(Gate::forUser($scenario['collector'])->allows('view', $otherEvent))->toBeFalse();
});

it('search and role filters work on the permissions page', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->set('search', $scenario['collector']->email)
        ->assertSee($scenario['collector']->email)
        ->assertDontSee($scenario['collectorWithoutPerm']->email)
        ->set('search', '')
        ->set('roleFilter', TenantRole::Collector->value)
        ->assertSee($scenario['collector']->email)
        ->assertSee($scenario['collectorWithoutPerm']->email);
});
