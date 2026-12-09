<?php

namespace App\Notifications;

use App\Models\CashSession;

final class CashSessionRejected extends InAppNotification
{
    public function __construct(
        private readonly CashSession $cashSession,
        private readonly ?string $tenantName = null,
        private readonly ?string $reviewerName = null,
        private readonly ?string $reason = null,
    ) {}

    /**
     * @return array{kind: string, title: string, message: string, url: string|null, action_label: string|null, tenant_id: string|null, tenant_name: string|null}
     */
    protected function payload(object $notifiable): array
    {
        $reason = trim((string) ($this->reason ?? ''));

        return [
            'kind' => 'danger',
            'title' => 'Arqueo rechazado',
            'message' => 'Tu arqueo del '.$this->cashSession->opened_at->format('d/m/Y')
                .' en '.$this->cashSession->currency
                .($this->reviewerName !== null ? ' ('.$this->reviewerName.')' : '')
                .($reason !== '' ? ': '.$reason : '.'),
            'url' => route('cash-sessions.show', $this->cashSession->id, false),
            'action_label' => 'Ver arqueo',
            'tenant_id' => $this->cashSession->tenant_id,
            'tenant_name' => $this->tenantName,
        ];
    }
}
