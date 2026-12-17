<?php

namespace App\Support\Collection;

use Illuminate\Validation\ValidationException;

final class InvoiceNumberList
{
    public const MAX_TOKEN_LENGTH = 32;

    /**
     * Mensaje de error estandarizado para la validación de números de factura.
     */
    public const VALIDATION_MESSAGE = 'Cada número de factura debe contener solo dígitos (1-32). Separa varias con coma. Ej: 01001,01002';

    /**
     * Normaliza una lista de números de factura separados por coma.
     * Cada token debe ser solo dígitos (1-32). Descarta vacíos y duplicados.
     *
     * @return list<string>
     */
    public static function normalize(string $value): array
    {
        $tokens = [];

        foreach (explode(',', $value) as $item) {
            $token = trim((string) $item);

            if ($token === '') {
                continue;
            }

            if (! preg_match('/^\d{1,'.self::MAX_TOKEN_LENGTH.'}$/', $token)) {
                throw ValidationException::withMessages([
                    'flash_invoice_number' => self::VALIDATION_MESSAGE,
                ]);
            }

            if (! in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }

        return $tokens;
    }

    /**
     * Valida el formato sin lanzar excepción.
     * Útil para validación en Livewire o Form Requests.
     */
    public static function isValid(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        foreach (explode(',', $value) as $item) {
            $token = trim((string) $item);

            if ($token === '') {
                continue;
            }

            if (! preg_match('/^\d{1,'.self::MAX_TOKEN_LENGTH.'}$/', $token)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Une tokens normalizados en una sola cadena separada por coma.
     *
     * @param  list<string>  $tokens
     */
    public static function join(array $tokens): string
    {
        return implode(',', $tokens);
    }
}
