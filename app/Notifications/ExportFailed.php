<?php

namespace App\Notifications;

use App\Models\Export;

final class ExportFailed extends InAppNotification
{
    public function __construct(
        private readonly Export $export,
        private readonly ?string $tenantName = null,
    ) {}

    /**
     * @return array{kind: string, title: string, message: string, url: string|null, action_label: string|null, tenant_id: string|null, tenant_name: string|null}
     */
    protected function payload(object $notifiable): array
    {
        return [
            'kind' => 'danger',
            'title' => 'Exportación fallida',
            'message' => $this->export->type->label().': '.$this->reason(),
            'url' => null,
            'action_label' => null,
            'tenant_id' => $this->export->tenant_id,
            'tenant_name' => $this->tenantName,
        ];
    }

    private function reason(): string
    {
        $error = trim((string) ($this->export->error ?? ''));

        return $error !== '' ? $error : 'No fue posible generar el archivo. Intenta de nuevo.';
    }
}
