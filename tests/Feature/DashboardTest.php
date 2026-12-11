<?php

use App\Enums\TenantRole;
use Livewire\Livewire;

it('shows a direct button to reports as the fourth quick action for sellers', function () {
    $tenant = tenantContext();
    $seller = memberFor($tenant, TenantRole::Seller);

    $this->actingAs($seller);

    Livewire::test('pages::dashboard')
        ->assertOk()
        ->assertSeeHtmlInOrder(['Cobro flash', 'Cobro Regular', 'Ver cartera', 'Reportes'])
        ->assertSeeHtml(route('collections.report'));
});
