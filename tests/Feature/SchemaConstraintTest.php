<?php

use App\Enums\TenantRole;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Database\QueryException;

it('rejects documents that reference a customer from another tenant', function () {
    tenantContext();
    $customer = Customer::factory()->create();

    $otherTenant = tenantContext();

    expect(fn () => Invoice::factory()->create([
        'tenant_id' => $otherTenant->id,
        'customer_id' => $customer->id,
    ]))->toThrow(QueryException::class);
});

it('defaults the tenant membership city to La Paz', function () {
    $tenant = tenantContext();
    $user = User::factory()->create();

    $membership = TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'role' => TenantRole::Seller->value,
        'active' => true,
    ]);

    expect($membership->fresh()?->city)->toBe('La Paz');
});

it('rejects duplicate tenant codes', function () {
    Tenant::factory()->create(['code' => 'DUP']);

    expect(fn () => Tenant::factory()->create(['code' => 'DUP']))
        ->toThrow(QueryException::class);
});

it('rejects duplicate invoice source keys within a tenant', function () {
    tenantContext();
    $customer = Customer::factory()->create();
    Invoice::factory()->create(['customer_id' => $customer->id, 'docentry' => '9001']);

    expect(fn () => Invoice::factory()->create([
        'customer_id' => $customer->id,
        'docentry' => '9001',
    ]))->toThrow(QueryException::class);
});
