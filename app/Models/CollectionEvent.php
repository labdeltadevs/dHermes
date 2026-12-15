<?php

namespace App\Models;

use App\Contracts\Verifiable;
use App\Enums\CollectionKind;
use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\CollectionEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string|null $invoice_id
 * @property string|null $flash_invoice_number
 * @property string|null $flash_cardcode
 * @property string|null $flash_customer_name
 * @property string $seller_user_id
 * @property string|null $delivered_by_user_id
 * @property string $amount
 * @property string $currency
 * @property string|null $local_amount
 * @property PaymentMethod $payment_method
 * @property Carbon $collected_on
 * @property CollectionKind $kind
 * @property int $verification_version
 * @property CollectionStatus $status
 * @property int|null $number
 * @property string|null $number_code
 * @property string|null $erp_docnum
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $rejection_reason
 * @property string|null $notes
 * @property string|null $voucher_code
 * @property int $voucher_item
 * @property string|null $proof_disk
 * @property string|null $proof_path
 * @property string|null $proof_original_name
 * @property string|null $proof_mime_type
 * @property int|null $proof_size
 * @property string|null $delivery_note_number
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'tenant_id',
    'invoice_id',
    'flash_invoice_number',
    'flash_cardcode',
    'flash_customer_name',
    'seller_user_id',
    'delivered_by_user_id',
    'amount',
    'currency',
    'local_amount',
    'payment_method',
    'collected_on',
    'kind',
    'verification_version',
    'status',
    'number',
    'number_code',
    'erp_docnum',
    'reviewed_by',
    'reviewed_at',
    'rejection_reason',
    'notes',
    'voucher_code',
    'voucher_item',
    'proof_disk',
    'proof_path',
    'proof_original_name',
    'proof_mime_type',
    'proof_size',
    'delivery_note_number',
])]
class CollectionEvent extends Model implements Verifiable
{
    /** @use HasFactory<CollectionEventFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:6',
            'local_amount' => 'decimal:6',
            'payment_method' => PaymentMethod::class,
            'collected_on' => 'date',
            'kind' => CollectionKind::class,
            'verification_version' => 'integer',
            'status' => CollectionStatus::class,
            'reviewed_at' => 'datetime',
            'voucher_item' => 'integer',
            'proof_size' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_user_id');
    }

    /**
     * Usuario que entregó físicamente el pedido asociado a la factura.
     *
     * @return BelongsTo<User, $this>
     */
    public function deliveredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivered_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Líneas de factura del cobro, en el orden elegido al registrar el bloque.
     *
     * @return HasMany<CollectionEventInvoice, $this>
     */
    public function invoiceLines(): HasMany
    {
        return $this->hasMany(CollectionEventInvoice::class)
            ->orderBy('position')
            ->orderBy('id');
    }

    /**
     * @return HasMany<CashSessionItem, $this>
     */
    public function cashSessionItems(): HasMany
    {
        return $this->hasMany(CashSessionItem::class);
    }

    public function isFlash(): bool
    {
        return $this->invoice_id === null;
    }

    public function isBlock(): bool
    {
        return $this->blockInvoiceCount() > 1;
    }

    public function blockInvoiceCount(): int
    {
        $lineCount = $this->relationLoaded('invoiceLines')
            ? $this->invoiceLines->count()
            : $this->invoiceLines()->count();

        return max($lineCount, $this->invoice_id !== null ? 1 : 0);
    }

    /**
     * Números de factura del bloque (o la factura principal / el texto flash).
     */
    public function blockInvoiceNumbers(): string
    {
        $lines = $this->invoiceLinesForDisplay();

        if ($lines->isNotEmpty()) {
            return $lines
                ->map(fn (CollectionEventInvoice $line): string => $line->invoice->displayNumber())
                ->filter(fn (string $number): bool => $number !== '')
                ->implode(', ');
        }

        return $this->invoice_id !== null
            ? $this->invoice->displayNumber()
            : (string) ($this->flash_invoice_number ?? '');
    }

    /**
     * Resumen corto para listados: primera factura y cantidad adicional.
     */
    public function blockInvoiceSummary(): string
    {
        $lines = $this->invoiceLinesForDisplay();

        $first = $lines->isNotEmpty()
            ? $lines->first()->invoice->displayNumber()
            : ($this->invoice_id !== null
                ? $this->invoice->displayNumber()
                : (string) ($this->flash_invoice_number ?? ''));

        if ($first === '') {
            return '—';
        }

        $count = $this->blockInvoiceCount();

        return $count > 1 ? $first.' +'.($count - 1).' más' : $first;
    }

    /**
     * @return Collection<int, CollectionEventInvoice>
     */
    public function invoiceLinesForDisplay(): Collection
    {
        if ($this->relationLoaded('invoiceLines')) {
            return $this->invoiceLines;
        }

        return $this->invoiceLines()->with('invoice:id,number,num_at_card,docentry')->get();
    }

    /**
     * Resumen de notas de remisión para visualización.
     * - Flash: delivery_note_number del evento.
     * - Single/bloque: notas únicas de las líneas (con respaldo al snapshot).
     */
    public function deliveryNoteSummary(): string
    {
        if ($this->isFlash()) {
            return (string) ($this->delivery_note_number ?? '');
        }

        $lines = $this->invoiceLinesForDisplay();

        if ($lines->isEmpty()) {
            return '';
        }

        $notes = $lines
            ->map(fn (CollectionEventInvoice $line): string => $line->delivery_note_number ?? '')
            ->filter(fn (string $n): bool => $n !== '')
            ->unique()
            ->values();

        return $notes->implode(', ');
    }

    /**
     * Líneas con nota de remisión para detalle (factura → nota).
     *
     * @return Collection<int, array{invoice_number: string, delivery_note: string}>
     */
    public function deliveryNoteLines(): Collection
    {
        if ($this->isFlash()) {
            return collect($this->delivery_note_number !== null && $this->delivery_note_number !== ''
                ? [['invoice_number' => $this->flash_invoice_number ?? '', 'delivery_note' => $this->delivery_note_number]]
                : []);
        }

        $lines = $this->invoiceLinesForDisplay();

        /** @var Collection<int, array{invoice_number: string, delivery_note: string}> $result */
        $result = $lines
            ->map(fn (CollectionEventInvoice $line): array => [
                'invoice_number' => $line->invoice->displayNumber(),
                'delivery_note' => $line->delivery_note_number ?? '',
            ])
            ->filter(fn (array $item): bool => $item['delivery_note'] !== '')
            ->values();

        return $result;
    }

    public function verificationPayload(): array
    {
        if ((int) $this->verification_version >= 2) {
            $lines = $this->relationLoaded('invoiceLines')
                ? $this->invoiceLines
                : $this->invoiceLines()->get();

            /** @var list<array{invoice_id: string, amount: string}> $invoices */
            $invoices = $lines
                ->sortBy('invoice_id')
                ->map(fn (CollectionEventInvoice $line): array => [
                    'invoice_id' => (string) $line->invoice_id,
                    'amount' => (string) $line->amount,
                ])
                ->values()
                ->all();

            if ($invoices === [] && $this->invoice_id !== null) {
                $invoices = [[
                    'invoice_id' => (string) $this->invoice_id,
                    'amount' => (string) $this->amount,
                ]];
            }

            return [
                'type' => 'collection_event',
                'version' => 2,
                'id' => $this->id,
                'tenant_id' => $this->tenant_id,
                'seller_user_id' => $this->seller_user_id,
                'amount' => $this->amount,
                'currency' => $this->currency,
                'collected_on' => $this->collected_on->toDateString(),
                'kind' => $this->kind->value,
                'invoices' => $invoices,
            ];
        }

        return [
            'type' => 'collection_event',
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'invoice_id' => $this->invoice_id,
            'seller_user_id' => $this->seller_user_id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'collected_on' => $this->collected_on->toDateString(),
            'kind' => $this->kind->value,
        ];
    }

    public function verificationLabel(): string
    {
        return 'Registro de cobranza';
    }

    /**
     * ¿El comprobante adjunto es una imagen previsualizable? El MIME guardado
     * viene del cliente y en móviles suele ser application/octet-stream, así
     * que la extensión del archivo es el respaldo (siempre presente en el path).
     */
    public function proofIsImage(): bool
    {
        if ($this->proof_path === null) {
            return false;
        }

        if (is_string($this->proof_mime_type) && str_starts_with($this->proof_mime_type, 'image/')) {
            return true;
        }

        $extension = strtolower(pathinfo($this->proof_path, PATHINFO_EXTENSION));

        return in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
    }
}
