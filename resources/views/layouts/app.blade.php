<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="description" content="dHermes: gestión de cartera, cobros, arqueos y verificación de comprobantes.">
    <link rel="icon" type="image/png" href="{{ asset('favicon-96x96.png') }}" sizes="96x96" />
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}" />
    <link rel="shortcut icon" href="{{ asset('favicon.ico') }}" />
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}" />
    <link rel="manifest" href="{{ asset('site.webmanifest') }}" />
    <title>{{ $title ?? config('app.name') }}</title>
    <x-pwa-meta />
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <style>
        @keyframes alternate-flow-in {
            from {
                opacity: 0;
                transform: translateY(-6px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .flow-in {
            animation: alternate-flow-in .3s ease-out both;
        }

        @keyframes cobro-flujo {
            0% {
                transform: translateY(-100%);
                opacity: 0;
            }

            15% {
                opacity: 1;
            }

            85% {
                opacity: 1;
            }

            100% {
                transform: translateY(100%);
                opacity: 0;
            }
        }
    </style>
</head>

<body class="min-h-dvh bg-canvas text-ink antialiased">
    @php
        $user = auth()->user();
        $memberships = $user?->activeMemberships() ?? collect();
        $membership = $memberships->firstWhere('tenant_id', $user?->currentTenantId()) ?? $memberships->first();
        $canManageTenant = $user?->can(\App\Enums\Permission::UsersManage->value) ?? false;
        $canManagePermissions = $user?->can(\App\Enums\Permission::PermissionsManage->value) ?? false;
        $canManageAssignments = $user?->can(\App\Enums\Permission::AssignmentsManage->value) ?? false;
        $canViewAudit = $user?->can('viewAny', \App\Models\AuditEvent::class) ?? false;
        $canViewVerificationCodes = $user?->can('viewAny', \App\Models\VerificationCode::class) ?? false;
        $isPlatformAdmin = $user?->is_platform_admin ?? false;
        $hasAdminAccess =
            $canManageTenant ||
            $canManagePermissions ||
            $canManageAssignments ||
            $canViewAudit ||
            $canViewVerificationCodes ||
            $isPlatformAdmin;
    @endphp

    <a href="#contenido"
        class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-xl focus:bg-ink focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-white">
        Saltar al contenido
    </a>

    <div x-data="{ accountOpen: false, adminOpen: false }" x-on:keydown.escape.window="accountOpen = false; adminOpen = false" class="min-h-dvh">
        <header class="sticky top-0 z-30 border-b border-line/80 bg-white/95 shadow-sm backdrop-blur-xl safe-top">
            <div class="mx-auto flex h-16 max-w-7xl items-center justify-between gap-3 px-4 sm:px-6 lg:px-8">
                <div class="flex min-w-0 flex-1 items-center gap-2 lg:gap-6">
                    <a href="{{ route('dashboard') }}" wire:navigate class="group flex shrink-0 items-center gap-2.5">
                        <x-brand-mark class="size-9 text-brand-600 group-hover:text-brand-700 transition" />
                        <span class="hidden text-[15px] font-semibold tracking-tight text-ink lg:inline">dHermes</span>
                    </a>

                    <nav class="hidden min-w-0 items-center gap-0.5 lg:flex xl:gap-1" aria-label="Navegación principal">
                        <a href="{{ route('dashboard') }}" wire:navigate wire:current="nav-link-active"
                            class="nav-link">
                            Inicio
                        </a>
                        <a href="{{ route('portfolio') }}" wire:navigate wire:current="nav-link-active"
                            class="nav-link">
                            Cartera
                        </a>
                        <a href="{{ route('receipts') }}" wire:navigate wire:current="nav-link-active"
                            class="nav-link">
                            Cobros
                        </a>
                        <a href="{{ route('collections.index') }}" wire:navigate wire:current="nav-link-active"
                            class="nav-link">
                            Cobranzas
                        </a>
                        <a href="{{ route('cash-sessions.index') }}" wire:navigate wire:current="nav-link-active"
                            class="nav-link">
                            Arqueos
                        </a>

                        @if ($hasAdminAccess)
                            <div class="relative ml-1" x-on:click.outside="adminOpen = false">
                                <button type="button" x-on:click="adminOpen = ! adminOpen" :aria-expanded="adminOpen"
                                    aria-haspopup="true"
                                    :class="adminOpen ? 'nav-link-open' : ''"
                                    class="nav-link flex items-center gap-1.5 {{ request()->routeIs('admin.*') ? 'nav-link-active' : '' }}">
                                    Administración
                                    <svg class="size-3.5 transition" :class="adminOpen ? 'rotate-180' : ''"
                                        fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2"
                                            d="m6 9 6 6 6-6" />
                                    </svg>
                                </button>

                                <div x-show="adminOpen" x-cloak x-transition.origin.top.left
                                    class="absolute left-0 top-full z-40 mt-2 w-64 origin-top-left rounded-2xl border border-line bg-surface p-2 shadow-pop">
                                    <p
                                        class="px-3 pb-1.5 pt-1 text-[10px] font-bold uppercase tracking-[0.14em] text-muted">
                                        Gestión</p>

                                    @if ($canManageTenant)
                                        <a href="{{ route('admin.users') }}" wire:navigate
                                            x-on:click="adminOpen = false" wire:current="bg-brand-50 text-brand-800"
                                            class="flex items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                            <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                                    d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm13 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75" />
                                            </svg>
                                            Usuarios
                                        </a>
                                    @endif

                                    @if ($canManagePermissions)
                                        <a href="{{ route('admin.permissions') }}" wire:navigate
                                            x-on:click="adminOpen = false" wire:current="bg-brand-50 text-brand-800"
                                            class="flex items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                            <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                                    d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                            </svg>
                                            Permisos
                                        </a>
                                    @endif

                                    @if ($canManageAssignments)
                                        <a href="{{ route('admin.assignments') }}" wire:navigate
                                            x-on:click="adminOpen = false" wire:current="bg-brand-50 text-brand-800"
                                            class="flex items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                            <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="1.8"
                                                    d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2m-6 9 2 2 4-4" />
                                            </svg>
                                            Asignaciones
                                        </a>
                                    @endif

                                    @if ($canViewAudit)
                                        <a href="{{ route('admin.audit') }}" wire:navigate
                                            x-on:click="adminOpen = false" wire:current="bg-brand-50 text-brand-800"
                                            class="flex items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                            <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="1.8"
                                                    d="M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.586a1 1 0 0 1 .707.293l5.414 5.414a1 1 0 0 1 .293.707V19a2 2 0 0 1-2 2ZM14 3v5h5" />
                                            </svg>
                                            Auditoría
                                        </a>
                                    @endif

                                    @if ($canViewVerificationCodes)
                                        <a href="{{ route('admin.verification-codes') }}" wire:navigate
                                            x-on:click="adminOpen = false" wire:current="bg-brand-50 text-brand-800"
                                            class="flex items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                            <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="1.8"
                                                    d="M4 4h6v6H4V4Zm10 0h6v6h-6V4ZM4 14h6v6H4v-6Zm10 3h3v3M14 14h3" />
                                            </svg>
                                            Comprobantes
                                        </a>
                                    @endif

                                    @if ($isPlatformAdmin)
                                        <a href="{{ route('admin.tenants') }}" wire:navigate
                                            x-on:click="adminOpen = false" wire:current="bg-brand-50 text-brand-800"
                                            class="flex items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                            <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="1.8"
                                                    d="M3 21h18M5 21V7l7-4 7 4v14M9 9h.01M9 13h.01M9 17h.01M15 9h.01M15 13h.01M15 17h.01" />
                                            </svg>
                                            Empresas
                                        </a>

                                        <a href="{{ route('admin.hero-slides') }}" wire:navigate
                                            x-on:click="adminOpen = false" wire:current="bg-brand-50 text-brand-800"
                                            class="flex items-center gap-2.5 rounded-xl px-3 py-2.5 text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                            <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="1.8"
                                                    d="M3 8.25h18M3 12h18M3 15.75h10.5M6 3.75h12A2.25 2.25 0 0 1 20.25 6v12A2.25 2.25 0 0 1 18 20.25H6A2.25 2.25 0 0 1 3.75 18V6A2.25 2.25 0 0 1 6 3.75Z" />
                                            </svg>
                                            Comunicados
                                        </a>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </nav>
                </div>

                <div class="shrink-0">
                    <livewire:notifications-bell />
                </div>

                <div class="hidden shrink-0 items-center gap-3 lg:flex">
                    <button type="button" data-pwa-install hidden class="btn btn-outline btn-sm">
                        Instalar app
                    </button>

                    <div class="relative" x-on:click.outside="accountOpen = false">
                        <button type="button" x-on:click="accountOpen = ! accountOpen" :aria-expanded="accountOpen"
                            class="flex items-center gap-2.5 rounded-xl border border-line bg-surface p-1.5 pr-3 text-left transition hover:border-brand-200 hover:bg-brand-50/50">
                            <span
                                class="flex size-8 items-center justify-center rounded-lg bg-gradient-to-br from-ink to-ink-soft text-xs font-semibold text-white">
                                {{ auth()->user()->initials() }}
                            </span>
                            <span class="hidden min-w-0 lg:block">
                                <span
                                    class="block max-w-40 truncate text-sm font-medium text-ink">{{ auth()->user()->name }}</span>
                                <span class="block text-xs text-muted">{{ $membership?->role->label() }}</span>
                            </span>
                            <svg class="size-4 text-muted" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="m6 9 6 6 6-6" />
                            </svg>
                        </button>

                        <div x-show="accountOpen" x-cloak x-transition.origin.top.right
                            class="absolute right-0 mt-2 w-72 origin-top-right rounded-2xl border border-line bg-surface p-2 shadow-pop">
                            <div class="rounded-xl bg-canvas px-3 py-2.5">
                                <p class="truncate text-sm font-semibold text-ink">{{ auth()->user()->name }}</p>
                                <p class="truncate text-xs text-muted">{{ auth()->user()->email }}</p>
                                <span
                                    class="badge mt-2 bg-brand-100 text-brand-700">{{ $membership?->role->label() }}</span>
                            </div>

                            <x-tenant-switcher :memberships="$memberships" :current-tenant-id="$membership?->tenant_id" />

                            <a href="{{ route('profile') }}" wire:navigate
                                class="mt-1 flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M20 21a8 8 0 0 0-16 0M12 13a5 5 0 1 0 0-10 5 5 0 0 0 0 10Z" />
                                </svg>
                                Mi perfil
                            </a>

                            <a href="{{ route('exports.index') }}" wire:navigate
                                class="mt-1 flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M12 3v12m0 0 4-4m-4 4-4-4M4 21h16" />
                                </svg>
                                Mis exportaciones
                            </a>

                            <button type="button" data-pwa-install hidden
                                class="mt-1 flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-4 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M12 3v12m0 0 4-4m-4 4-4-4M5 21h14" />
                                </svg>
                                Instalar aplicación
                            </button>

                            <p data-pwa-ios-instructions hidden
                                class="mx-2 mt-1 rounded-lg bg-brand-50 px-3 py-2 text-xs leading-5 text-brand-800">
                                En Safari, toca Compartir y luego “Añadir a pantalla de inicio”.
                            </p>

                            <form method="POST" action="{{ route('logout') }}"
                                class="mt-1 border-t border-line pt-1">
                                @csrf
                                <button type="submit"
                                    class="flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-muted transition hover:bg-black/[0.04] hover:text-ink">
                                    <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                        aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                            d="M15 12H3m0 0 4-4m-4 4 4 4m4-11h5a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-5" />
                                    </svg>
                                    Cerrar sesión
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <button type="button" x-on:click="accountOpen = true"
                    class="flex items-center gap-2 rounded-xl border border-line bg-surface p-1.5 pr-2.5 transition hover:border-brand-200 hover:bg-brand-50/50 lg:hidden"
                    aria-label="Abrir navegación y cuenta"
                    aria-haspopup="dialog"
                    :aria-expanded="accountOpen.toString()">
                    <span
                        class="flex size-8 items-center justify-center rounded-lg bg-gradient-to-br from-ink to-ink-soft text-xs font-semibold text-white">
                        {{ auth()->user()->initials() }}
                    </span>
                    <svg class="size-4 text-muted" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                        aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 7h16M4 12h16M4 17h16" />
                    </svg>
                </button>
            </div>

            <div data-pwa-connection hidden
                class="border-t border-brand-200 bg-brand-50 px-4 py-2 text-center text-xs font-medium text-brand-800">
                Sin conexión. Algunas acciones no estarán disponibles hasta recuperar la red.
            </div>
        </header>

        <main id="contenido" class="mx-auto px-4 pb-24 pt-4 sm:px-2 sm:pt-4 lg:pb-12 lg:px-8">
            <x-platform-impersonation-banner />

            @if (session('status'))
                <div
                    class="mb-6 flex items-start gap-3 rounded-2xl border border-mint-200 bg-mint-50 px-4 py-3 text-sm text-mint-700">
                    <svg class="mt-0.5 size-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                        aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="m5 13 4 4L19 7" />
                    </svg>
                    <span>{{ session('status') }}</span>
                </div>
            @endif

            {{ $slot }}
        </main>

        @php
            $mobileTabs = [
                [
                    'label' => 'Inicio',
                    'route' => route('dashboard'),
                    'exactOnly' => true,
                    'icon' => 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1v-9.5Z',
                ],
                [
                    'label' => 'Cartera',
                    'route' => route('portfolio'),
                    'icon' =>
                        'M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2M5 7h14a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2Zm-2 6h18',
                ],
                [
                    'label' => 'Cobros',
                    'route' => route('receipts'),
                    'icon' => 'M7 3h10a1 1 0 0 1 1 1v17l-3-2-3 2-3-2-3 2V4a1 1 0 0 1 1-1Zm2 5h6m-6 4h6',
                ],
                [
                    'label' => 'Cobranzas',
                    'route' => route('collections.index'),
                    'icon' =>
                        'M4 6h16a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2Zm8 3.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5ZM6 12h.01M18 12h.01',
                ],
                [
                    'label' => 'Arqueos',
                    'route' => route('cash-sessions.index'),
                    'icon' =>
                        'M7 2.5h10a2 2 0 0 1 2 2v15a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-15a2 2 0 0 1 2-2ZM8.5 6.5h7v3h-7v-3ZM8.5 13.5h.01M12 13.5h.01M15.5 13.5h.01M8.5 17.5h.01M12 17.5h.01M15.5 17.5h.01',
                ],
            ];
        @endphp

        <nav aria-label="Navegación móvil"
            class="fixed inset-x-0 bottom-0 z-30 border-t border-black/[0.07] bg-white/90
           shadow-[0_-1px_3px_rgb(0_0_0/0.04)] backdrop-blur-xl backdrop-saturate-150
           lg:hidden">
            <div class="mx-auto grid max-w-lg grid-flow-col auto-cols-fr px-1 pt-1.5 safe-bottom">

                @foreach ($mobileTabs as $tab)
                    <a href="{{ $tab['route'] }}" wire:navigate
                        @if (!empty($tab['exactOnly'])) wire:current.exact="tab-item-exact"
                @else
                    wire:current="tab-item-active"
                    wire:current.exact="tab-item-exact" @endif
                        class="tab-item">
                        <span class="tab-item-icon" aria-hidden="true">
                            <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                                stroke-width="1.7">
                                <path stroke-linecap="round" stroke-linejoin="round" d="{{ $tab['icon'] }}" />
                            </svg>
                        </span>

                        <span class="tab-item-label">{{ $tab['label'] }}</span>
                    </a>
                @endforeach

            </div>
        </nav>

        <div x-show="accountOpen" x-cloak class="fixed inset-0 z-40 lg:hidden">
            <div x-show="accountOpen" x-transition.opacity class="absolute inset-0 bg-ink/40 backdrop-blur-sm"
                x-on:click="accountOpen = false"></div>

            <div x-show="accountOpen" x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0"
                x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-y-0"
                x-transition:leave-end="translate-y-full" role="dialog" aria-modal="true"
                aria-label="Navegación y cuenta"
                class="absolute inset-x-0 bottom-0 max-h-[85dvh] overflow-y-auto overscroll-contain rounded-t-3xl border-t border-line bg-surface p-5 pb-8 shadow-pop safe-bottom">
                <div class="relative">
                    <div class="mx-auto mb-5 h-1 w-10 rounded-full bg-black/10"></div>
                    <button type="button" x-on:click="accountOpen = false" aria-label="Cerrar menú"
                        class="absolute -top-3 right-0 flex size-9 items-center justify-center rounded-xl text-muted transition hover:bg-black/[0.04] hover:text-ink">
                        <svg class="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="flex items-center gap-3">
                    <span
                        class="flex size-11 items-center justify-center rounded-2xl bg-gradient-to-br from-ink to-ink-soft text-sm font-semibold text-white">
                        {{ auth()->user()->initials() }}
                    </span>
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold text-ink">{{ auth()->user()->name }}</p>
                        <p class="truncate text-xs text-muted">{{ auth()->user()->email }}</p>
                    </div>
                    <span class="badge ml-auto bg-brand-100 text-brand-700">{{ $membership?->role->label() }}</span>
                </div>

                <x-tenant-switcher :memberships="$memberships" :current-tenant-id="$membership?->tenant_id" />

                <div class="mt-5 space-y-1.5">
                    <p class="px-3 text-[10px] font-bold uppercase tracking-[0.14em] text-muted">Cuenta</p>

                    <a href="{{ route('profile') }}" wire:navigate
                        class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                        <svg class="size-5 text-brand-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M20 21a8 8 0 0 0-16 0M12 13a5 5 0 1 0 0-10 5 5 0 0 0 0 10Z" />
                        </svg>
                        Mi perfil
                    </a>

                    <a href="{{ route('exports.index') }}" wire:navigate
                        class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                        <svg class="size-5 text-brand-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M12 3v12m0 0 4-4m-4 4-4-4M4 21h16" />
                        </svg>
                        Mis exportaciones
                    </a>

                    @if ($hasAdminAccess)
                        <p class="px-3 pt-2 text-[10px] font-bold uppercase tracking-[0.14em] text-muted">
                            Administración</p>

                        @if ($canManageTenant)
                            <a href="{{ route('admin.users') }}" wire:navigate
                                class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-5 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm13 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75" />
                                </svg>
                                Usuarios
                            </a>
                        @endif

                        @if ($canManagePermissions)
                            <a href="{{ route('admin.permissions') }}" wire:navigate
                                class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-5 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                                </svg>
                                Permisos
                            </a>
                        @endif

                        @if ($canManageAssignments)
                            <a href="{{ route('admin.assignments') }}" wire:navigate
                                class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-5 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2m-6 9 2 2 4-4" />
                                </svg>
                                Asignaciones
                            </a>
                        @endif

                        @if ($canViewAudit)
                            <a href="{{ route('admin.audit') }}" wire:navigate
                                class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-5 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.586a1 1 0 0 1 .707.293l5.414 5.414a1 1 0 0 1 .293.707V19a2 2 0 0 1-2 2ZM14 3v5h5" />
                                </svg>
                                Auditoría
                            </a>
                        @endif

                        @if ($canViewVerificationCodes)
                            <a href="{{ route('admin.verification-codes') }}" wire:navigate
                                class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-5 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M4 4h6v6H4V4Zm10 0h6v6h-6V4ZM4 14h6v6H4v-6Zm10 3h3v3M14 14h3" />
                                </svg>
                                Comprobantes
                            </a>
                        @endif

                        @if ($isPlatformAdmin)
                            <a href="{{ route('admin.tenants') }}" wire:navigate
                                class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-5 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M3 21h18M5 21V7l7-4 7 4v14M9 9h.01M9 13h.01M9 17h.01M15 9h.01M15 13h.01M15 17h.01" />
                                </svg>
                                Empresas
                            </a>

                            <a href="{{ route('admin.hero-slides') }}" wire:navigate
                                class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-ink-soft transition hover:bg-brand-50 hover:text-brand-800">
                                <svg class="size-5 text-brand-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                        d="M3 8.25h18M3 12h18M3 15.75h10.5M6 3.75h12A2.25 2.25 0 0 1 20.25 6v12A2.25 2.25 0 0 1 18 20.25H6A2.25 2.25 0 0 1 3.75 18V6A2.25 2.25 0 0 1 6 3.75Z" />
                                </svg>
                                Comunicados
                            </a>
                        @endif
                    @endif

                    <p class="px-3 pt-2 text-[10px] font-bold uppercase tracking-[0.14em] text-muted">Aplicación</p>

                    <button type="button" data-pwa-install hidden
                        class="flex w-full items-center gap-3 rounded-xl border border-brand-200 bg-brand-50 px-3 py-3 text-left text-sm font-semibold text-brand-800 transition hover:bg-brand-100">
                        <svg class="size-5 text-brand-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M12 3v12m0 0 4-4m-4 4-4-4M5 21h14" />
                        </svg>
                        Instalar aplicación
                    </button>

                    <p data-pwa-ios-instructions hidden
                        class="rounded-xl bg-brand-50 px-3 py-3 text-xs leading-5 text-brand-800">
                        En Safari, toca Compartir y luego “Añadir a pantalla de inicio”.
                    </p>

                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit"
                            class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium text-muted transition hover:bg-black/[0.04] hover:text-ink">
                            <svg class="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                    d="M15 12H3m0 0 4-4m-4 4 4 4m4-11h5a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-5" />
                            </svg>
                            Cerrar sesión
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div data-pwa-update-banner hidden
            class="fixed inset-x-4 bottom-24 z-40 rounded-2xl border border-black/5 bg-ink p-4 text-white shadow-pop md:bottom-6 md:left-auto md:right-6 md:w-96">
            <p class="text-sm font-semibold">Hay una nueva versión de dHermes.</p>
            <p class="mt-1 text-xs leading-5 text-white/60">Actualiza para cargar las últimas mejoras.</p>
            <div class="mt-3 flex gap-2">
                <button type="button" data-pwa-update class="btn btn-primary btn-sm">
                    Actualizar ahora
                </button>
                <button type="button" data-pwa-dismiss-update
                    class="btn btn-sm border border-white/15 text-white/70 hover:bg-white/10">
                    Después
                </button>
            </div>
        </div>
    </div>

    @livewireScripts
</body>

</html>
