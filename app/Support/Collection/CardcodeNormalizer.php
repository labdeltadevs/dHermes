<?php

namespace App\Support\Collection;

/**
 * Normaliza el código de cliente (CardCode de SAP) que los vendedores
 * escriben a mano en el cobro flash, para tolerar errores de tipeo:
 * sin espacios, sin símbolos y siempre en mayúsculas.
 */
final class CardcodeNormalizer
{
    public static function normalize(string $value): string
    {
        $stripped = preg_replace('/[^A-Za-z0-9]/', '', $value) ?? '';

        return mb_strtoupper($stripped);
    }

    /**
     * Normaliza una lista de códigos separados por coma, elimina vacíos y
     * duplicados preservando el orden de entrada.
     *
     * @return list<string>
     */
    public static function normalizeList(string $value): array
    {
        $codes = [];

        foreach (explode(',', $value) as $item) {
            $normalized = self::normalize($item);

            if ($normalized === '' || in_array($normalized, $codes, true)) {
                continue;
            }

            $codes[] = $normalized;
        }

        return $codes;
    }

    /**
     * @param  list<string>  $codes
     */
    public static function join(array $codes): string
    {
        return implode(',', $codes);
    }
}
