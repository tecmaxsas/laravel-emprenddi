<?php

namespace App\Providers\Filament;

use App\Filament\App\Pages\Auth\Register;
use App\Filament\App\Widgets\DashboardOverviewWidget;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Http\Middleware\SetActiveCompany;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            ->path('app')
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->profile(EditProfile::class, isSimple: false)
            ->registration(Register::class)
            ->brandName('Emprenddi')
            ->brandLogo(asset('logos/logo_emprenddi.svg'))
            ->darkModeBrandLogo(asset('logos/logo_emprenddi_sin_fondo_blanco.png'))
            ->brandLogoHeight('3.75rem')
            ->favicon(asset('logos/favicon_emprenddi.svg'))
            ->colors([
                'primary' => Color::Indigo,
            ])
            // Sidebar contraíble en desktop: el hamburger queda en el topbar y
            // al contraer la barra lateral muestra solo iconos.
            ->sidebarCollapsibleOnDesktop()
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\\Filament\\App\\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\\Filament\\App\\Pages')
            // Orden de los grupos del menu lateral. Sin esto Filament los
            // ordena alfabeticamente, que no es el recorrido que sigue el
            // usuario: primero lo que se opera a diario, luego reportes,
            // contabilidad y por ultimo la configuracion.
            ->navigationGroups([
                'Gestión de usuarios',
                'Contactos',
                'Productos',
                'Restaurante',
                'Parqueadero',
                'Hotel',
                'Billares',
                'Ventas',
                'Toma pedidos',
                'Servicio',
                'Compras',
                'Inventario',
                'Gastos',
                'Reportes contables',
                'Reportes operativos',
                'Contabilidad',
                'Nómina',
                'Claude AI',
                'Configuración',
            ])
            ->pages([
                // El escritorio propio: igual al de Filament, salvo que a quien
                // no tiene ninguna seccion disponible lo manda a su POS en vez
                // de dejarlo en una pantalla vacia.
                \App\Filament\App\Pages\Escritorio::class,
            ])
            ->widgets([
                DashboardOverviewWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                // Va también aquí (y no solo en authMiddleware) porque las
                // peticiones de Livewire —donde las tablas cargan, buscan y
                // paginan— no pasan por el authMiddleware del panel. Sin esto
                // CurrentCompany llega vacío en esas requests.
                SetActiveCompany::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                SetActiveCompany::class,
            ])
            // Barra de sesión de soporte: solo aparece cuando un
            // superadministrador entró como un usuario de esta empresa.
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string => view('partials.suplantacion-banner')->render(),
            )
            // Botón "POS" en el topbar — order:-1 lo coloca a la izquierda
            // del user menu en el flex container del TOPBAR_END.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => view('filament.app.topbar.pos-button')->render(),
            )
            // Botón "Ayuda" en el topbar — abre emprenddi.com/docs/ en nueva
            // pestaña. order:-1 lo deja junto al boton POS.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => view('filament.app.topbar.docs-button')->render(),
            )
            // Puente QZ Tray — impresión ESC/POS en impresoras locales del cajero.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => view('filament.qz-bridge')->render(),
            )
            // Puente de comandas por navegador (cuando no hay impresora).
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => view('filament.kot-print-bridge')->render(),
            )
            // Puente del recibo de venta por navegador (idem).
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => view('filament.receipt-print-bridge')->render(),
            )
            // Boton flotante de soporte tecnico por WhatsApp.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => view('filament.support-whatsapp')->render(),
            )
            // Reemplaza el chevron del botón de colapso del sidebar por
            // un icono hamburguesa. El bundle de Filament no expone forma
            // declarativa de cambiar ese icono — usamos CSS con mask para
            // ocultar el SVG original y dibujar el burger.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('partials.filament-brand-styles')->render(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => <<<'HTML'
<style>
    /* Botón de colapso del sidebar en desktop: oculta el chevron y pinta
       una hamburguesa via CSS mask. El selector cubre varias clases
       posibles que Filament usa según versión. */
    .fi-sidebar-header .fi-icon-btn > svg,
    [aria-label*="Collapse sidebar" i] > svg,
    [aria-label*="Expand sidebar" i] > svg {
        display: none !important;
    }
    .fi-sidebar-header .fi-icon-btn::before,
    [aria-label*="Collapse sidebar" i]::before,
    [aria-label*="Expand sidebar" i]::before {
        content: "";
        display: inline-block;
        width: 20px;
        height: 20px;
        background-color: currentColor;
        -webkit-mask: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke-width='2' stroke='currentColor'><path stroke-linecap='round' stroke-linejoin='round' d='M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5'/></svg>") no-repeat center / contain;
                mask: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke-width='2' stroke='currentColor'><path stroke-linecap='round' stroke-linejoin='round' d='M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5'/></svg>") no-repeat center / contain;
    }
</style>
HTML,
            );
    }
}
