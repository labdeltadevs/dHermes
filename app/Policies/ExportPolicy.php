<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Export;
use App\Models\User;
use App\Policies\Concerns\AuthorizesTenant;

class ExportPolicy
{
    use AuthorizesTenant;

    public function viewAny(User $user): bool
    {
        return $this->hasCurrentPermission($user, Permission::CollectionsView);
    }

    public function create(User $user): bool
    {
        return $this->hasCurrentPermission($user, Permission::CollectionsView);
    }

    /**
     * Solo el dueño del pedido descarga el archivo, y sigue necesitando
     * acceso vigente a la empresa que lo generó.
     */
    public function download(User $user, Export $export): bool
    {
        return $export->user_id === $user->id
            && $this->hasPermission($user, $export, Permission::CollectionsView);
    }

    /**
     * Solo el dueño del pedido puede volver a encolar su exportación fallida,
     * y sigue necesitando acceso vigente a la empresa que la originó.
     */
    public function retry(User $user, Export $export): bool
    {
        return $export->user_id === $user->id
            && $this->hasPermission($user, $export, Permission::CollectionsView);
    }

    /**
     * Borrar en lote las exportaciones propias terminadas o fallidas desde el
     * popover o la página de exportaciones. Solo quien puede ver exportaciones
     * en la empresa activa.
     */
    public function deleteAny(User $user): bool
    {
        return $this->hasCurrentPermission($user, Permission::CollectionsView);
    }

    public function delete(User $user, Export $export): bool
    {
        return false;
    }
}
