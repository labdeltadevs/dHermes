<?php

namespace App\Notifications;

use App\Models\CollectionEvent;

final class CollectionRejected extends InAppNotification
{
    public function __construct(
        private readonly CollectionEvent $collectionEvent,
        private readonly ?string $tenantName = null,
        private readonly ?string $reviewerName = null,
    ) {}

    /**
     * @return array{kind: string, title: string, message: string, url: string|null, action_label: string|null, tenant_id: string|null, tenant_name: string|null}
     */
    protected function payload(object $notifiable): array
    {
        $reason = trim((string) ($this->collectionEvent->rejection_reason ?? ''));

        return [
            'kind' => 'danger',
            'title' => 'Cobranza rechazada',
            'message' => $this->subject().($this->reviewerName !== null ? ' ('.$this->reviewerName.')' : '')
                .($reason !== '' ? ': '.$reason : '.'),
            'url' => route('collections.index', absolute: false),
            'action_label' => 'Ver cobranzas',
            'tenant_id' => $this->collectionEvent->tenant_id,
            'tenant_name' => $this->tenantName,
        ];
    }

    private function subject(): string
    {
        $number = trim((string) ($this->collectionEvent->number_code ?? ''));
        $amount = number_format((float) $this->collectionEvent->amount, 2, ',', '.');
        $date = $this->collectionEvent->collected_on->format('d/m/Y');

        return ($number !== '' ? 'La cobranza '.$number : 'Una cobranza').' de '.$this->collectionEvent->currency
            .' '.$amount.' del '.$date.' fue rechazada';
    }
}
