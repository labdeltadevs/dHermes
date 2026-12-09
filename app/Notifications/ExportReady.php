<?php

namespace App\Notifications;

use App\Models\Export;
use Illuminate\Support\Carbon;

final class ExportReady extends InAppNotification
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
            'kind' => 'success',
            'title' => 'Exportación lista',
            'message' => $this->export->type->label().' del '.$this->period().' ya está disponible.',
            'url' => route('exports.download', $this->export->id, false),
            'action_label' => 'Descargar',
            'tenant_id' => $this->export->tenant_id,
            'tenant_name' => $this->tenantName,
        ];
    }

    private function period(): string
    {
        $filters = $this->export->filters;

        return $this->format($filters['from'] ?? null).' al '.$this->format($filters['to'] ?? null);
    }

    private function format(mixed $value): string
    {
        $date = is_string($value) && $value !== '' ? Carbon::parse($value) : now();

        return $date->format('d/m/Y');
    }
}
