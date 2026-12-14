<?php

use App\Enums\Permission;
use App\Enums\TenantRole;
use App\Models\SalesRep;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Permissions\TenantRoleSyncer;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * @param  array<string, mixed>  $attributes
 */
function tenantContext(array $attributes = []): Tenant
{
    $tenant = Tenant::factory()->create($attributes);

    app(CurrentTenant::class)->set($tenant->id);

    return $tenant;
}

function memberFor(
    Tenant $tenant,
    TenantRole $role = TenantRole::Seller,
    ?User $user = null,
    ?SalesRep $salesRep = null,
    ?string $city = null,
): User {
    app(CurrentTenant::class)->set($tenant->id);

    $user ??= User::factory()->create();

    TenantUser::factory()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'role' => $role,
        'city' => $city,
        'sales_rep_id' => $salesRep?->id,
    ]);

    return $user;
}

function grantAdditionalPermission(User $user, Tenant $tenant, Permission $permission): void
{
    app(TenantRoleSyncer::class)->withTeam(
        $tenant->id,
        function () use ($user, $permission): void {
            $user->givePermissionTo($permission->value);
        },
    );
}

function allowsInTenant(User $user, Tenant $tenant, Permission $permission): bool
{
    return app(TenantRoleSyncer::class)->withTeam($tenant->id, function () use ($user, $permission): bool {
        $user->unsetRelation('roles')->unsetRelation('permissions');

        return $user->can($permission->value);
    });
}
