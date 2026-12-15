<?php

namespace App\Enums;

enum PermissionGroup: string
{
    case Administration = 'administration';
    case Portfolio = 'portfolio';
    case Receipts = 'receipts';
    case Collections = 'collections';
    case CashSessions = 'cash-sessions';
    case Exports = 'exports';
    case Verification = 'verification';

    public function label(): string
    {
        return match ($this) {
            self::Administration => 'Administración',
            self::Portfolio => 'Cartera',
            self::Receipts => 'Cobros',
            self::Collections => 'Cobranzas',
            self::CashSessions => 'Arqueos',
            self::Exports => 'Exportaciones',
            self::Verification => 'Verificación',
        };
    }

    public function order(): int
    {
        return match ($this) {
            self::Administration => 1,
            self::Portfolio => 2,
            self::Receipts => 3,
            self::Collections => 4,
            self::CashSessions => 5,
            self::Exports => 6,
            self::Verification => 7,
        };
    }

    /**
     * @return array<int, self>
     */
    public static function ordered(): array
    {
        $cases = self::cases();
        usort($cases, fn (self $a, self $b) => $a->order() <=> $b->order());

        return $cases;
    }
}
