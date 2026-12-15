<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\ErpDeliveryNoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $docentry
 * @property string $number
 * @property string|null $customer_id
 * @property Carbon|null $doc_date
 * @property bool $cancelled
 * @property Carbon|null $synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'tenant_id',
    'docentry',
    'number',
    'customer_id',
    'doc_date',
    'cancelled',
    'synced_at',
])]
class ErpDeliveryNote extends Model
{
    /** @use HasFactory<ErpDeliveryNoteFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $table = 'delivery_notes';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'doc_date' => 'date',
            'cancelled' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsToMany<Invoice, $this>
     */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'delivery_note_invoices')
            ->withTimestamps();
    }
}
