<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Filament\Support\KhususGuru;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Ringkasan Poin di panel guru (/guru/ringkasan-poin), hanya membaca, untuk
 * guru BK dan kepala sekolah (PoinSiswa::bolehMelihatRahasia, sama dengan
 * halaman Skorsing). Hanya angka tahun ajaran aktif, dibaca lewat
 * PoinSiswa::ringkasanDasbor: tindak lanjut yang menunggu, jumlah siswa per
 * tahap, dan skorsing yang berlaku hari ini. Tanpa nama siswa dan tanpa
 * butir. Tautan ke halaman Tindak Lanjut dan Skorsing hanya tampil bila
 * penonton boleh membukanya. Halaman guru tidak memakai izin Shield.
 */
class RingkasanPoin extends Page
{
    use KhususGuru;

    protected string $view = 'filament.guru.pages.ringkasan-poin';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 55;

    protected static ?string $navigationLabel = 'Ringkasan Poin';

    protected static ?string $title = 'Ringkasan Poin';

    protected static ?string $slug = 'ringkasan-poin';

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return static::penggunaAdalahGuruAktif() && $pengguna !== null && app(PoinSiswa::class)->bolehMelihatRahasia($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /**
     * @return array{angka: array{menunggu: int, per_tahap: array<int, int>, skorsing_hari_ini: int}, daftarTahap: array<int, array{label: string, jumlah: int}>, urlTindakLanjut: string|null, urlSkorsing: string|null}
     */
    protected function getViewData(): array
    {
        $pengguna = self::pengguna();
        abort_if($pengguna === null, 403);

        $angka = app(PoinSiswa::class)->ringkasanDasbor($pengguna);
        $daftarTahap = [];
        foreach (TahapPoin::cases() as $tahap) {
            $daftarTahap[] = ['label' => $tahap->label(), 'jumlah' => $angka['per_tahap'][$tahap->value] ?? 0];
        }

        return [
            'angka' => $angka,
            'daftarTahap' => $daftarTahap,
            'urlTindakLanjut' => TindakLanjut::canAccess() ? TindakLanjut::getUrl() : null,
            'urlSkorsing' => Skorsing::canAccess() ? Skorsing::getUrl() : null,
        ];
    }

    private static function pengguna(): ?User
    {
        $pengguna = Filament::auth()->user();

        return $pengguna instanceof User ? $pengguna : null;
    }
}
