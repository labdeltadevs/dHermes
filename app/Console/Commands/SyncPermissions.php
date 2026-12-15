<?php

namespace App\Console\Commands;

use App\Enums\TenantRole;
use App\Models\Tenant;
use App\Support\Permissions\TenantRoleSyncer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dhermes:permissions:sync {--reset : Restablece todos los roles a sus permisos por defecto}')]
#[Description('Sincroniza los permisos, los roles por empresa y las asignaciones de usuarios')]
class SyncPermissions extends Command
{
    public function handle(TenantRoleSyncer $syncer): int
    {
        if ($this->option('reset')) {
            if (! $this->confirm('¿Restablecer TODOS los roles de TODAS las empresas a sus permisos por defecto? Esta acción es destructiva e irrevocable.')) {
                $this->components->warn('Operación cancelada.');

                return self::INVALID;
            }

            foreach (TenantRole::cases() as $role) {
                foreach (Tenant::query()->get() as $tenant) {
                    $syncer->resetRoleToDefaults($tenant->id, $role);
                }
            }

            $this->components->info('Todos los roles restablecidos a valores por defecto.');
        } else {
            $syncer->syncAll();

            $this->components->info('Permisos, roles por empresa y asignaciones sincronizados.');
        }

        return self::SUCCESS;
    }
}
