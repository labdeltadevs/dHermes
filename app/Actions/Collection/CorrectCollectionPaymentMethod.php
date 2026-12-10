<?php

namespace App\Actions\Collection;

use App\Enums\CollectionStatus;
use App\Enums\PaymentMethod;
use App\Models\CollectionEvent;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ratifica el método de pago de un cobro desde el visor de reportes.
 * Solo cambia el método (nunca el monto), por lo que la firma/verificación
 * del registro no se ve afectada. Queda registrado en auditoría.
 */
final class CorrectCollectionPaymentMethod
{
    public function handle(User $actor, CollectionEvent $collectionEvent, PaymentMethod|string $newMethod): CollectionEvent
    {
        abort_unless($collectionEvent->tenant_id === $actor->currentTenantId(), 403);

        Gate::authorize('correctPaymentMethod', $collectionEvent);

        $validated = Validator::make(['payment_method' => $newMethod], [
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
        ], [
            'payment_method.required' => 'Selecciona el método de pago correcto.',
            'payment_method.enum' => 'El método de pago seleccionado no es válido.',
        ])->validate();

        $target = $validated['payment_method'] instanceof PaymentMethod
            ? $validated['payment_method']
            : PaymentMethod::from((string) $validated['payment_method']);

        if ($target === $collectionEvent->payment_method) {
            return $collectionEvent;
        }

        return DB::transaction(function () use ($actor, $collectionEvent, $target): CollectionEvent {
            $locked = CollectionEvent::query()
                ->whereKey($collectionEvent->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === CollectionStatus::Rejected
                || $locked->status === CollectionStatus::Cancelled) {
                throw ValidationException::withMessages([
                    'payment_method' => 'Solo se puede corregir el método de cobros vigentes.',
                ]);
            }

            if ($target === $locked->payment_method) {
                return $locked;
            }

            $previous = $locked->payment_method;

            $locked->update(['payment_method' => $target->value]);

            // Si el cobro ya está en un arqueo, su ítem refleja el mismo método.
            $syncedItems = $locked->cashSessionItems()
                ->where('payment_method', '!=', $target->value)
                ->update(['payment_method' => $target->value]);

            app(AuditLogger::class)->record(
                $locked->tenant_id,
                'collection.payment_method_corrected',
                CollectionEvent::class,
                $locked->id,
                [
                    'number_code' => $locked->number_code,
                    'amount' => $locked->amount,
                    'currency' => $locked->currency,
                    'previous_payment_method' => $previous->value,
                    'new_payment_method' => $target->value,
                    'cash_session_items_synced' => $syncedItems,
                ],
                $actor,
            );

            return $locked->refresh();
        });
    }
}
