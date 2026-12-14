<?php

namespace App\Enums;

enum CollectionStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'En revisión',
            self::Accepted => 'Aceptado',
            self::Rejected => 'Rechazado',
            self::Cancelled => 'Anulado',
        };
    }

    /**
     * Estados que NO bloquean la reutilización de un voucher_code.
     * Cobros en estos estados ya no reservan saldo ni tienen flujo para
     * reabrirse, por lo que su voucher queda libre para usar en otro cobro.
     *
     * @return array<int, string>
     */
    public static function nonVoucherBlocking(): array
    {
        return [self::Cancelled->value, self::Rejected->value];
    }

    /**
     * Estados que SÍ bloquean la reutilización de un voucher_code.
     * Cobros pendientes, aceptados (aún sin DocNum) o aceptados con DocNum
     * mantienen activo su comprobante.
     *
     * @return array<int, string>
     */
    public static function voucherBlocking(): array
    {
        return [self::Pending->value, self::Accepted->value];
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
