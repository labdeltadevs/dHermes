<?php

namespace Database\Factories;

use App\Models\InvoiceDeliveryNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvoiceDeliveryNote>
 */
class InvoiceDeliveryNoteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => (string) fake()->unique()->numerify(str_repeat('#', 8)),
            'notes' => fake()->optional()->sentence(),
            'created_by_user_id' => User::inRandomOrder()->first()?->id,
        ];
    }
}
