<?php

namespace App\Providers\Filament;

use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Filament\Pages\Auth\BuatKataSandi;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Support\WajibGantiKataSandi;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Panel guru (/guru), dibuka guru dari HP di kelas: menu atas yang pendek,
 * tanpa dasbor dan widget, pindah halaman tanpa memuat ulang (SPA). Masuk
 * memakai halaman Login yang sama dengan panel admin; siapa yang boleh
 * masuk ditentukan User::canAccessPanel.
 */
class GuruPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('guru')
            ->path('guru')
            ->login(Login::class)
            ->profile(EditProfile::class)
            ->brandName(fn (): ?string => app(PengaturanSekolahService::class)->namaPanel())
            ->brandLogo(fn (): ?string => app(PengaturanSekolahService::class)->urlLogo())
            ->brandLogoHeight('2rem')
            ->colors([
                'primary' => Color::Amber,
            ])
            ->topNavigation()
            ->spa()
            ->discoverPages(in: app_path('Filament/Guru/Pages'), for: 'App\Filament\Guru\Pages')
            ->pages([
                BuatKataSandi::class,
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
            ])
            ->authMiddleware([
                WajibGantiKataSandi::class,
            ], isPersistent: true);
    }
}
