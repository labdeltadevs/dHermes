<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\ErpDeliveryNote;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ErpDeliveryNote>
 */
class ErpDeliveryNoteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => fn (): string => app(CurrentTenant::class)->requireId(),
            'docentry' => fake()->unique()->numerify('######'),
            'number' => str_pad((string) fake()->unique()->numberBetween(1, 999999), 5, '0', STR_PAD_LEFT),
            'customer_id' => fn (): ?string => Customer::query()->inRandomOrder()->first()?->id,
            'doc_date' => now()->toDateString(),
            'cancelled' => false,
            'synced_at' => now(),
        ];
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'cancelled' => true,
        ]);
    }

    public function forCustomer(Customer $customer): static
    {
        return $this->state(fn (array $attributes): array => [
            'customer_id' => $customer->id,
            'tenant_id' => $customer->tenant_id,
        ]);
    }
}
