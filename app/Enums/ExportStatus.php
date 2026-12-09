<?php

namespace App\Enums;

enum ExportStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Done = 'done';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'En cola',
            self::Processing => 'Generando',
            self::Done => 'Lista',
            self::Failed => 'Fallida',
        };
    }

    /**
     * Estados que siguen en proceso y cuentan contra el límite de pendientes.
     */
    public function isActive(): bool
    {
        return $this === self::Queued || $this === self::Processing;
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
