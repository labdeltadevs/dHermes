<?php

namespace App\Enums;

enum Permission: string
{
    case UsersManage = 'users.manage';
    case PermissionsManage = 'permissions.manage';
    case AssignmentsManage = 'assignments.manage';
    case PortfolioView = 'portfolio.view';
    case PortfolioViewAll = 'portfolio.view.all';
    case PortfolioViewTeam = 'portfolio.view.team';
    case ReceiptsView = 'receipts.view';
    case CollectionsView = 'collections.view';
    case CollectionsCreate = 'collections.create';
    case CollectionsCreateFlash = 'collections.create.flash';
    case CollectionsApprove = 'collections.approve';
    case CollectionsCancelAny = 'collections.cancel.any';
    case CollectionsVoid = 'collections.void';
    case CollectionsReport = 'collections.report';
    case CashSessionsView = 'cash-sessions.view';
    case CashSessionsOperate = 'cash-sessions.operate';
    case CashSessionsApprove = 'cash-sessions.approve';
    case ExportsView = 'exports.view';
    case ExportsCreate = 'exports.create';
    case AuditView = 'audit.view';
    case VerificationCodesView = 'verification-codes.view';

    public function label(): string
    {
        return match ($this) {
            self::UsersManage => 'Gestionar usuarios',
            self::PermissionsManage => 'Gestionar permisos',
            self::AssignmentsManage => 'Gestionar asignaciones',
            self::PortfolioView => 'Ver cartera',
            self::PortfolioViewAll => 'Ver toda la cartera',
            self::PortfolioViewTeam => 'Ver cartera del equipo',
            self::ReceiptsView => 'Ver cobros',
            self::CollectionsView => 'Ver cobranzas',
            self::CollectionsCreate => 'Registrar cobranzas',
            self::CollectionsCreateFlash => 'Registrar cobranzas flash',
            self::CollectionsApprove => 'Aprobar o rechazar cobranzas',
            self::CollectionsCancelAny => 'Anular cobranzas de cualquier usuario',
            self::CollectionsVoid => 'Anular cobranzas aprobadas',
            self::CollectionsReport => 'Ver reportes de cobranzas',
            self::CashSessionsView => 'Ver arqueos',
            self::CashSessionsOperate => 'Operar arqueos propios',
            self::CashSessionsApprove => 'Aprobar o rechazar arqueos',
            self::ExportsView => 'Ver exportaciones',
            self::ExportsCreate => 'Crear exportaciones',
            self::AuditView => 'Ver auditoría',
            self::VerificationCodesView => 'Ver comprobantes verificables',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::UsersManage => 'Crear, editar, activar/desactivar y cambiar roles de usuarios de la empresa.',
            self::PermissionsManage => 'Modificar la matriz de permisos por rol y otorgar permisos adicionales a usuarios.',
            self::AssignmentsManage => 'Asignar vendedores y cobradores a clientes y carteras.',
            self::PortfolioView => 'Ver facturas pendientes de los clientes asignados al usuario.',
            self::PortfolioViewAll => 'Ver todas las facturas pendientes de la empresa (clientes, facturas y comprobantes).',
            self::PortfolioViewTeam => 'Ver facturas pendientes de los vendedores/cobradores a cargo.',
            self::ReceiptsView => 'Ver recibos de cobro de los clientes asignados.',
            self::CollectionsView => 'Ver listado de cobranzas propias o del equipo según el rol.',
            self::CollectionsCreate => 'Registrar cobranzas sobre facturas asignadas.',
            self::CollectionsCreateFlash => 'Registrar cobranzas flash (sin factura SAP previa).',
            self::CollectionsApprove => 'Aprobar o rechazar cobranzas pendientes de revisión.',
            self::CollectionsCancelAny => 'Anular cobranzas de cualquier usuario, incluso aprobadas.',
            self::CollectionsVoid => 'Anular cobranzas ya aprobadas.',
            self::CollectionsReport => 'Acceder a reportes consolidados de cobranzas por vendedor, moneda, estado.',
            self::CashSessionsView => 'Ver arqueos de caja propios o del equipo según el rol.',
            self::CashSessionsOperate => 'Abrir, registrar movimientos y cerrar propios arqueos de caja.',
            self::CashSessionsApprove => 'Aprobar o rechazar arqueos de caja de otros usuarios.',
            self::ExportsView => 'Ver y descargar exportaciones generadas.',
            self::ExportsCreate => 'Generar nuevas exportaciones de datos.',
            self::AuditView => 'Ver el registro de auditoría de acciones sensibles.',
            self::VerificationCodesView => 'Ver y gestionar códigos de verificación de comprobantes.',
        };
    }

    public function group(): PermissionGroup
    {
        return match ($this) {
            self::UsersManage,
            self::PermissionsManage,
            self::AssignmentsManage,
            self::AuditView => PermissionGroup::Administration,
            self::PortfolioView,
            self::PortfolioViewAll,
            self::PortfolioViewTeam => PermissionGroup::Portfolio,
            self::ReceiptsView => PermissionGroup::Receipts,
            self::CollectionsView,
            self::CollectionsCreate,
            self::CollectionsCreateFlash,
            self::CollectionsApprove,
            self::CollectionsCancelAny,
            self::CollectionsVoid,
            self::CollectionsReport => PermissionGroup::Collections,
            self::CashSessionsView,
            self::CashSessionsOperate,
            self::CashSessionsApprove => PermissionGroup::CashSessions,
            self::ExportsView,
            self::ExportsCreate => PermissionGroup::Exports,
            self::VerificationCodesView => PermissionGroup::Verification,
        };
    }

    public function risk(): PermissionRisk
    {
        return match ($this) {
            self::UsersManage,
            self::PermissionsManage,
            self::CollectionsCancelAny,
            self::CollectionsVoid,
            self::CashSessionsApprove => PermissionRisk::High,
            self::AssignmentsManage,
            self::CollectionsApprove,
            self::CollectionsCreateFlash,
            self::ExportsCreate => PermissionRisk::Medium,
            default => PermissionRisk::Low,
        };
    }

    /**
     * Roles que reciben este permiso al crearse el rol por primera vez.
     *
     * @return array<int, TenantRole>
     */
    public function defaultRoles(): array
    {
        return match ($this) {
            self::UsersManage,
            self::PermissionsManage,
            self::AssignmentsManage => [TenantRole::Admin],
            self::AuditView => [TenantRole::Admin, TenantRole::Supervisor],
            self::PortfolioView,
            self::ReceiptsView,
            self::CollectionsView,
            self::CashSessionsView => [TenantRole::Admin, TenantRole::Supervisor, TenantRole::Seller, TenantRole::Collector],
            self::CollectionsApprove,
            self::CollectionsCancelAny,
            self::CollectionsVoid,
            self::CashSessionsApprove => [TenantRole::Admin, TenantRole::Supervisor],
            self::PortfolioViewAll => [TenantRole::Admin], // Solo por defecto para Admin; asignable a Collector/Seller
            self::CollectionsCreateFlash => [TenantRole::Seller, TenantRole::Collector],
            self::CollectionsCreate,
            self::CashSessionsOperate => [TenantRole::Admin, TenantRole::Supervisor, TenantRole::Seller, TenantRole::Collector],
            self::PortfolioViewTeam => [TenantRole::Admin, TenantRole::Supervisor],
            self::CollectionsReport => [TenantRole::Admin, TenantRole::Supervisor],
            self::ExportsView,
            self::ExportsCreate => [TenantRole::Admin, TenantRole::Supervisor, TenantRole::Seller, TenantRole::Collector],
            self::VerificationCodesView => [TenantRole::Admin, TenantRole::Supervisor],
        };
    }

    /**
     * Indica si este permiso puede otorgarse directamente a un usuario (además de su rol).
     */
    public function userAssignable(): bool
    {
        return match ($this) {
            self::PortfolioViewAll,
            self::PortfolioViewTeam,
            self::CollectionsReport,
            self::CollectionsCreateFlash => true,
            default => false,
        };
    }

    /**
     * Roles para los que tiene sentido otorgar este permiso como adicional por usuario.
     *
     * @return array<int, TenantRole>
     */
    public function assignableRoles(): array
    {
        return match ($this) {
            self::PortfolioViewAll => [TenantRole::Collector],
            self::PortfolioViewTeam => [TenantRole::Supervisor],
            self::CollectionsReport => [TenantRole::Supervisor, TenantRole::Admin],
            self::CollectionsCreateFlash => [TenantRole::Admin, TenantRole::Supervisor, TenantRole::Seller, TenantRole::Collector],
            default => [],
        };
    }

    /**
     * Roles en los que este permiso es obligatorio y no se puede revocar.
     *
     * @return array<int, TenantRole>
     */
    public function mandatoryFor(): array
    {
        return match ($this) {
            self::PermissionsManage => [TenantRole::Admin],
            default => [],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return array<int, self>
     */
    public static function byGroup(PermissionGroup $group): array
    {
        return array_filter(self::cases(), fn (self $p): bool => $p->group() === $group);
    }

    /**
     * @return array<int, self>
     */
    public static function userAssignablePermissions(): array
    {
        return array_filter(self::cases(), fn (self $p): bool => $p->userAssignable());
    }
}

enum PermissionRisk: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public function label(): string
    {
        return match ($this) {
            self::Low => 'Bajo',
            self::Medium => 'Medio',
            self::High => 'Alto',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Low => 'emerald',
            self::Medium => 'amber',
            self::High => 'rose',
        };
    }
}
