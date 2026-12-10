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

    public function delete(User $user, Export $export): bool
    {
        return false;
    }
}
