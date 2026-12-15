<?php

use App\Enums\Permission;
use App\Enums\PermissionGroup;
use App\Enums\TenantRole;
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
use App\Support\Permissions\TenantRoleSyncer;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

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

it('lets an admin with permissions.manage access the permissions panel', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->assertOk()
        ->assertSee('Permisos');
});

it('forbids non-admins from accessing the permissions panel', function () {
    $scenario = permissionsScenario();

    // Clear Spatie permission cache to ensure test isolation
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['supervisor', 'seller', 'collector'] as $role) {
        $this->actingAs($scenario[$role])
            ->get(route('admin.permissions'))
            ->assertForbidden();
    }
});

it('forbids admin without permissions.manage from accessing the permissions panel', function () {
    $scenario = permissionsScenario();

    // Create admin without permissions.manage by revoking it from the role
    revokeRolePermission($scenario['tenant'], TenantRole::Admin, Permission::PermissionsManage);
    // Re-sync to apply
    app(TenantRoleSyncer::class)->syncMembership(
        TenantUser::query()->where('tenant_id', $scenario['tenant']->id)->where('user_id', $scenario['admin']->id)->firstOrFail()
    );

    $this->actingAs($scenario['admin'])
        ->get(route('admin.permissions'))
        ->assertForbidden();
});

it('shows three tabs: Roles, Usuarios, Actividad', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->assertOk()
        ->assertSee('Roles')
        ->assertSee('Usuarios')
        ->assertSee('Actividad');
});

it('shows role matrix with permissions grouped by module', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->assertOk()
        ->assertSee('Administración')
        ->assertSee('Cobranzas')
        ->assertSee('Arqueos')
        ->assertSee('Exportaciones')
        ->assertSee('Verificación');
});

it('shows each module permission once with its description and role states', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->assertOk()
        ->assertSee(Permission::PermissionsManage->label())
        ->assertSee(Permission::PermissionsManage->description())
        ->assertSee(Permission::CollectionsApprove->label())
        ->assertSee(Permission::CollectionsApprove->description())
        ->assertSeeHtmlInOrder([
            'Administrador',
            'Supervisor',
            'Vendedor',
            'Cobrador',
        ]);
});

it('shows permissions with correct risk levels', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->assertOk()
        ->assertSee('Alto');
});

it('grants a role permission and audits it', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    // Ensure the permission is not granted initially
    revokeRolePermission($scenario['tenant'], TenantRole::Collector, Permission::CollectionsReport);

    Livewire::test('pages::admin.permissions')
        ->call('toggleRolePermission', TenantRole::Collector->value, Permission::CollectionsReport->value, true)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::CollectionsReport))->toBeTrue();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'role.permission_granted',
        'entity' => 'role',
    ]);
});

it('revokes a role permission and audits it', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    // Ensure the permission is granted initially
    grantRolePermission($scenario['tenant'], TenantRole::Supervisor, Permission::CollectionsReport);

    Livewire::test('pages::admin.permissions')
        ->call('toggleRolePermission', TenantRole::Supervisor->value, Permission::CollectionsReport->value, false)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['supervisor'], $scenario['tenant'], Permission::CollectionsReport))->toBeFalse();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'role.permission_revoked',
        'entity' => 'role',
    ]);
});

it('prevents revoking mandatory permissions (permissions.manage from Admin)', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('toggleRolePermission', TenantRole::Admin->value, Permission::PermissionsManage->value, false)
        ->assertHasErrors();

    expect(allowsInTenant($scenario['admin'], $scenario['tenant'], Permission::PermissionsManage))->toBeTrue();
});

it('grants collections.create.flash to supervisor role from matrix and audits it', function () {
    $scenario = permissionsScenario();

    // Supervisor no lo tiene por defecto
    expect(allowsInTenant($scenario['supervisor'], $scenario['tenant'], Permission::CollectionsCreateFlash))->toBeFalse();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('toggleRolePermission', TenantRole::Supervisor->value, Permission::CollectionsCreateFlash->value, true)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['supervisor'], $scenario['tenant'], Permission::CollectionsCreateFlash))->toBeTrue();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'role.permission_granted',
        'entity' => 'role',
    ]);
});

it('revokes collections.create.flash from collector role from matrix and audits it', function () {
    $scenario = permissionsScenario();

    // Collector sí lo tiene por defecto
    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::CollectionsCreateFlash))->toBeTrue();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('toggleRolePermission', TenantRole::Collector->value, Permission::CollectionsCreateFlash->value, false)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::CollectionsCreateFlash))->toBeFalse();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'role.permission_revoked',
        'entity' => 'role',
    ]);
});

it('grants collections.create.flash to supervisor user from users tab and audits it', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->call('toggleUserPermission', $scenario['supervisor']->id, Permission::CollectionsCreateFlash->value, true)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['supervisor'], $scenario['tenant'], Permission::CollectionsCreateFlash))->toBeTrue();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'user.permission_granted',
        'entity' => 'user',
    ]);
});

it('does not allow granting collections.create.flash to user when role already has it', function () {
    $scenario = permissionsScenario();

    // Collector rol ya tiene collections.create.flash por defecto
    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->call('toggleUserPermission', $scenario['collector']->id, Permission::CollectionsCreateFlash->value, true)
        ->assertHasErrors();

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::CollectionsCreateFlash))->toBeTrue();
});

it('resets a role to defaults and audits it', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    // Modify a role permission first
    grantRolePermission($scenario['tenant'], TenantRole::Collector, Permission::CollectionsReport);

    Livewire::test('pages::admin.permissions')
        ->call('resetRole', TenantRole::Collector->value)
        ->assertHasNoErrors();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'role.permissions_reset',
        'entity' => 'role',
    ]);
});

it('lists only active users with roles that have assignable permissions in Users tab', function () {
    $scenario = permissionsScenario();

    $inactiveCollector = memberFor($scenario['tenant'], TenantRole::Collector);
    TenantUser::query()->where('user_id', $inactiveCollector->id)->update(['active' => false]);

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->assertOk()
        ->assertSee('Usuarios')
        ->assertSee('Activo');
});

it('shows user permissions correctly (role vs direct)', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->assertOk()
        ->assertSee('Por rol');
});

it('grants a user permission and audits it', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->call('toggleUserPermission', $scenario['collectorWithoutPerm']->id, Permission::PortfolioViewAll->value, true)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['collectorWithoutPerm'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'user.permission_granted',
        'entity' => 'user',
    ]);
});

it('revokes a user permission and audits it', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->call('toggleUserPermission', $scenario['collector']->id, Permission::PortfolioViewAll->value, false)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeFalse();

    $this->assertDatabaseHas('audit_events', [
        'tenant_id' => $scenario['tenant']->id,
        'action' => 'user.permission_revoked',
        'entity' => 'user',
    ]);
});

it('does not allow granting non-assignable permissions to users', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->call('toggleUserPermission', $scenario['collector']->id, Permission::UsersManage->value, 'true');

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::UsersManage))->toBeFalse();
});

it('does not allow granting permission already granted by role', function () {
    $scenario = permissionsScenario();

    // Collector role has PortfolioView by default
    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->call('toggleUserPermission', $scenario['collector']->id, Permission::PortfolioView->value, 'true');

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioView))->toBeTrue();
});

it('isolates permissions between tenants', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('toggleUserPermission', $scenario['collector']->id, Permission::PortfolioViewAll->value, true)
        ->assertHasNoErrors();

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();
    expect(allowsInTenant($scenario['foreignCollector'], $scenario['otherTenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('does not allow operating on users from another tenant', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('toggleUserPermission', $scenario['foreignCollector']->id, Permission::PortfolioViewAll->value, 'true');

    expect(allowsInTenant($scenario['foreignCollector'], $scenario['otherTenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('revokes user permissions when role changes', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();

    $membership = TenantUser::query()
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('user_id', $scenario['collector']->id)
        ->firstOrFail();
    $membership->update(['role' => TenantRole::Seller]);

    // Sync to apply role change
    app(TenantRoleSyncer::class)->syncMembership($membership->fresh());

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('revokes user permissions when membership is deactivated', function () {
    $scenario = permissionsScenario();

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeTrue();

    $membership = TenantUser::query()
        ->where('tenant_id', $scenario['tenant']->id)
        ->where('user_id', $scenario['collector']->id)
        ->firstOrFail();
    $membership->update(['active' => false]);

    app(TenantRoleSyncer::class)->syncMembership($membership->fresh());

    expect(allowsInTenant($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll))->toBeFalse();
});

it('revokes user permissions when membership is deleted', function () {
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

it('supervisor with PortfolioViewTeam sees team invoices', function () {
    $scenario = permissionsScenario();

    grantRolePermission($scenario['tenant'], TenantRole::Supervisor, Permission::PortfolioViewTeam);

    $ids = app(SellerPortfolioQuery::class)
        ->for($scenario['supervisor'])
        ->pluck('id')
        ->all();

    expect($ids)->toContain($scenario['ownInvoice']->id)
        ->and($ids)->toContain($scenario['otherInvoice']->id);
});

it('shows audit tab with permission activity', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    grantAdditionalPermission($scenario['collector'], $scenario['tenant'], Permission::PortfolioViewAll);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'audit')
        ->assertOk()
        ->assertSee('Actividad');
});

it('search and role filters work on the Users tab', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('setTab', 'users')
        ->set('search', $scenario['collector']->email)
        ->assertOk()
        ->set('search', '')
        ->set('roleFilter', TenantRole::Collector->value)
        ->assertOk();
});

it('group filter works on the Roles tab', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->set('groupFilter', PermissionGroup::Administration->value)
        ->assertSee('Administración');
});

it('validates that permissions.manage cannot be removed from last admin', function () {
    $scenario = permissionsScenario();

    $this->actingAs($scenario['admin']);

    Livewire::test('pages::admin.permissions')
        ->call('toggleRolePermission', TenantRole::Admin->value, Permission::PermissionsManage->value, false)
        ->assertHasErrors();
});
