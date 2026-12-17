<?php

namespace App\Filament\Widgets;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KesehatanServer;
use App\Filament\Pages\LihatKesehatanServer;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Peringatan di dasbor admin: penutupan presensi gerbang atau jurnal gagal
 * dan belum berhasil lagi (KesehatanServer::penutupanGagalTerbuka, paling
 * lama 48 jam). Tampil hanya untuk super_admin, seperti halaman Kesehatan
 * Server. Pesan galat tidak ditampilkan di sini, hanya di halaman itu. Tidak
 * ada query tabel atau pembacaan settings di sini; semuanya lewat Service.
 */
class PeringatanPenutupanGagal extends Widget
{
    protected static ?int $sort = -9;

    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.peringatan-penutupan-gagal';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User
            && $user->isSuperAdmin()
            && app(KesehatanServer::class)->penutupanGagalTerbuka() !== null;
    }

    /**
     * @return array{label: string, waktu: string, url: string}
     */
    protected function getViewData(): array
    {
        $gagal = app(KesehatanServer::class)->penutupanGagalTerbuka();

        return [
            'label' => $gagal['label'] ?? '',
            'waktu' => $gagal === null ? '' : $gagal['pada']->format('d/m/Y H.i'),
            'url' => LihatKesehatanServer::getUrl(),
        ];
    }
}
