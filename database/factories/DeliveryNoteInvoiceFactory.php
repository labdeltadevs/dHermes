<?php

namespace Database\Factories;

use App\Models\DeliveryNoteInvoice;
use App\Models\ErpDeliveryNote;
use App\Models\Invoice;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryNoteInvoice>
 */
class DeliveryNoteInvoiceFactory extends Factory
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
            'delivery_note_id' => fn (): string => ErpDeliveryNote::factory()->create()->id,
            'invoice_id' => fn (): string => Invoice::factory()->create()->id,
        ];
    }
}
