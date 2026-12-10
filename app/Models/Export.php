<?php

namespace App\Models;

use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\ExportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Archivo generado en segundo plano (colas) para su posterior descarga.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property ExportType $type
 * @property ExportStatus $status
 * @property array<string, mixed> $filters
 * @property string|null $disk
 * @property string|null $path
 * @property string|null $file_name
 * @property string|null $checksum
 * @property int|null $size_bytes
 * @property string|null $error
 * @property Carbon|null $finished_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'tenant_id',
    'user_id',
    'type',
    'status',
    'filters',
    'disk',
    'path',
    'file_name',
    'checksum',
    'size_bytes',
    'error',
    'finished_at',
    'expires_at',
])]
class Export extends Model
{
    /** @use HasFactory<ExportFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'type' => ExportType::class,
            'status' => ExportStatus::class,
            'filters' => 'array',
            'size_bytes' => 'integer',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [ExportStatus::Queued->value, ExportStatus::Processing->value]);
    }

    public function isDownloadable(): bool
    {
        return $this->status === ExportStatus::Done
            && $this->path !== null
            && ! $this->hasExpired();
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * ¿Sigue existiendo el job de esta exportación en la tabla de colas? El
     * payload serializado de GenerateExport incluye el id de la exportación.
     * Sin fila ya no hay worker que la recoja: quedó abandonada.
     */
    public function hasPendingJob(): bool
    {
        $table = (string) config('queue.connections.database.table', 'jobs');

        return DB::table($table === '' ? 'jobs' : $table)
            ->where('payload', 'like', '%'.$this->id.'%')
            ->exists();
    }

    /**
     * Comparación canónica de filtros para reutilizar una exportación idéntica.
     *
     * @param  array<string, mixed>  $filters
     */
    public function matchesFilters(array $filters): bool
    {
        return $this->canonicalFilters() === self::canonicalizeFilters($filters);
    }

    /**
     * @return array<string, mixed>
     */
    public function canonicalFilters(): array
    {
        return self::canonicalizeFilters($this->filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function canonicalizeFilters(array $filters): array
    {
        array_walk_recursive($filters, function (mixed &$value): void {
            if (! is_array($value)) {
                $value = (string) $value;
            }
        });

        ksort($filters);

        foreach ($filters as $key => $value) {
            if (is_array($value)) {
                sort($value);
                $filters[$key] = $value;
            }
        }

        return $filters;
    }
}
