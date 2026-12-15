<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\CollectionEventInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Línea de una factura dentro de un cobro. Un cobro regular tiene una línea
 * por factura incluida en el bloque; el monto del evento es la suma de líneas.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $collection_event_id
 * @property string $invoice_id
 * @property string|null $delivery_note_id
 * @property string|null $delivery_note_number
 * @property string $amount
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'tenant_id',
    'collection_event_id',
    'invoice_id',
    'delivery_note_id',
    'delivery_note_number',
    'amount',
    'position',
])]
class CollectionEventInvoice extends Model
{
    /** @use HasFactory<CollectionEventInvoiceFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:6',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<CollectionEvent, $this>
     */
    public function collectionEvent(): BelongsTo
    {
        return $this->belongsTo(CollectionEvent::class);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<InvoiceDeliveryNote, $this>
     */
    public function deliveryNote(): BelongsTo
    {
        return $this->belongsTo(InvoiceDeliveryNote::class, 'delivery_note_id');
    }
}
