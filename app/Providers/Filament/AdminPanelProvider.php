<?php

namespace App\Providers\Filament;

use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\People\Services\ImportSiswaService;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Support\WajibGantiKataSandi;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->profile(EditProfile::class)
            ->brandName(fn (): ?string => app(PengaturanSekolahService::class)->namaPanel())
            ->brandLogo(fn (): ?string => app(PengaturanSekolahService::class)->urlLogo())
            ->brandLogoHeight('2.5rem')
            ->colors([
                'primary' => Color::Amber,
            ])
            // Menu mengikuti urutan kerja. Setiap layar baru wajib masuk salah
            // satu grup ini, dengan navigationSort kelipatan 10 di dalamnya.
            ->navigationGroups(['Kurikulum', 'Jadwal', 'Data Induk', 'Presensi', 'Kesiswaan', 'Persuratan', 'Perpustakaan', 'Buku Tamu', 'Pengaturan'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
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
            ], isPersistent: true)
            // While an import is checked or saved, writes of students,
            // parents and account identities wait for it (KunciIdentitas):
            // every page says so.
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): View|string => app(ImportSiswaService::class)->sedangMemproses() ? view('filament.banner-import-berjalan') : '')
            ->plugins([
                FilamentShieldPlugin::make()
                    ->navigationGroup('Pengaturan')
                    ->navigationSort(30),
            ]);
    }
}
