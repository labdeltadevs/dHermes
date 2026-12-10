<?php

namespace App\Actions\Collection;

use App\Models\CollectionEvent;
use App\Models\Invoice;
use App\Models\User;

final class RegisterCollection
{
    /**
     * Registra el cobro de una sola factura delegando en el registro por
     * bloque, que conserva el monto y el tipo (total o parcial) indicados.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(User $seller, Invoice $invoice, array $data): CollectionEvent
    {
        return app(RegisterCollectionBlock::class)->handle($seller, [$invoice->id], $data);
    }
}
