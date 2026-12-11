<?php

namespace App\Support\Exports\Contracts;

use App\Models\User;

/**
 * Contrato de los generadores de archivos exportables. Cada implementación
 * corre dentro de un job, nunca durante la petición HTTP.
 */
interface ExportsFiles
{
    /**
     * Devuelve el contenido binario del archivo.
     *
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     */
    public function generate(User $user, array $filters): string;

    /**
     * Nombre de descarga. Puede incluir la huella del contenido.
     *
     * @param  array{from: string, to: string}  $filters
     */
    public function fileName(array $filters, string $contents): string;
}
