<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KesehatanServer;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Kesehatan server, hanya super_admin: nilai PHP yang melayani halaman web
 * ini (versi, batas unggahan dan memori, ekstensi foto), zona waktu,
 * penjadwal, dan batas foto, masing-masing dengan tanda cukup atau kurang.
 * Semua nilai dari KesehatanServer; halaman ini tidak menampilkan isi .env,
 * kunci, atau path server. Dikecualikan dari Shield di
 * config/filament-shield.php, jadi tidak ada izin yang bisa diberikan
 * untuknya.
 */
class LihatKesehatanServer extends Page
{
    protected string $view = 'filament.pages.lihat-kesehatan-server';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Kesehatan Server';

    protected static ?string $title = 'Kesehatan Server';

    protected static ?string $slug = 'kesehatan-server';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return ['baris' => app(KesehatanServer::class)->periksa()];
    }
}
