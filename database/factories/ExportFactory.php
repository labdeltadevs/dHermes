<?php

namespace Database\Factories;

use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Models\Export;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Export>
 */
class ExportFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => fn (): string => app(CurrentTenant::class)->requireId(),
            'user_id' => User::factory(),
            'type' => ExportType::CollectionReportPdf,
            'status' => ExportStatus::Queued,
            'filters' => [
                'from' => now()->toDateString(),
                'to' => now()->toDateString(),
                'status' => 'accepted',
                'payment_method' => [],
                'seller_user_id' => [],
                'city' => [],
                'currency' => [],
            ],
            'disk' => null,
            'path' => null,
            'file_name' => null,
            'checksum' => null,
            'size_bytes' => null,
            'error' => null,
            'finished_at' => null,
            'expires_at' => null,
        ];
    }

    public function done(): static
    {
        return $this->state(function (array $attributes): array {
            $id = (string) ($attributes['id'] ?? Str::uuid());
            $tenantId = $attributes['tenant_id'] instanceof \Closure
                ? $attributes['tenant_id']()
                : $attributes['tenant_id'];
            $type = $attributes['type'] instanceof ExportType
                ? $attributes['type']
                : ExportType::from((string) $attributes['type']);

            return [
                'id' => $id,
                'tenant_id' => $tenantId,
                'status' => ExportStatus::Done,
                'disk' => 'exports',
                'path' => 'exports/'.$tenantId.'/'.$id.'.'.$type->extension(),
                'file_name' => 'cobranzas_'.$attributes['filters']['from'].'_a_'.$attributes['filters']['to'].'.'.$type->extension(),
                'checksum' => hash('sha256', $id),
                'size_bytes' => 1024,
                'finished_at' => now(),
                'expires_at' => now()->addDays(7),
            ];
        });
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ExportStatus::Failed,
            'error' => 'No fue posible generar el archivo.',
            'finished_at' => now(),
        ]);
    }
}
