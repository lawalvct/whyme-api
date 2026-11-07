<?php

namespace App\Providers\Filament;

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Staff console (super-admin, moderators, finance). Uses the separate `admin`
 * guard and TOTP multi-factor sign-in (ACC04, NFR02).
 */
class AdminPanelProvider extends PanelProvider
{
    /**
     * Filament puts a dark colour like the brand green at shade 700, but fills
     * buttons with 600 (white text) or 400 (dark text). Moving the generated
     * palette one step lighter makes 600 exactly the brand green.
     *
     * @return array<int, string>
     */
    private static function paletteWithShade600(string $hex): array
    {
        $generated = Color::hex($hex);
        $shades = array_keys($generated);
        $shifted = [];
        foreach ($shades as $i => $shade) {
            $shifted[$shade] = $generated[$shades[min($i + 1, count($shades) - 1)]];
        }

        return $shifted;
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->authGuard('admin')
            ->login()
            ->multiFactorAuthentication(
                [AppAuthentication::make()->recoverable()->brandName('WHY ME')],
                isRequired: config('whyme.admin.mfa_required'),
            )
            ->brandName('WHY ME Admin')
            ->brandLogo(asset('brand/whyme-logo-full.png'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('brand/favicon.png'))
            // Brand colours from the logo, the same values as @whyme/tokens.
            ->colors([
                'primary' => self::paletteWithShade600('#027F45'),
                'warning' => Color::hex('#E7A33A'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
