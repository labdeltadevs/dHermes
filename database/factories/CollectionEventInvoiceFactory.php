<?php

namespace Database\Factories;

use App\Models\CollectionEvent;
use App\Models\CollectionEventInvoice;
use App\Models\Invoice;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CollectionEventInvoice>
 */
class CollectionEventInvoiceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => fn (): string => app(CurrentTenant::class)->requireId(),
            'collection_event_id' => fn (): string => CollectionEvent::factory()->create()->id,
            'invoice_id' => fn (): string => Invoice::factory()->create()->id,
            'amount' => fake()->randomFloat(2, 10, 5000),
            'position' => 1,
        ];
    }
}
