<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Ptk;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;

/**
 * Halaman awal panel guru: jam mengajar guru yang masuk pada hari ini
 * (PertemuanGuru), dengan blok yang sedang berlangsung atau berikutnya di
 * kartu "Sekarang" dan blok lain di bawahnya. Setiap blok menyebut apakah
 * jurnalnya sudah diisi dan menautkan ke Isi jurnal. Hanya membaca.
 */
class HariIni extends Page
{
    protected string $view = 'filament.guru.pages.hari-ini';

    protected static ?string $title = 'Hari ini';

    protected static ?string $navigationLabel = 'Hari ini';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 10;

    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        /** @var User $pengguna */
        $pengguna = Filament::auth()->user();
        /** @var Ptk $ptk */
        $ptk = $pengguna->ptk;
        $hari = app(PertemuanGuru::class)->hariIni($ptk);
        $sekarang = $hari->sekarang === null ? null : $hari->blok[$hari->sekarang];

        return [
            'tanggal' => CarbonImmutable::parse($hari->tanggal)->locale('id')->translatedFormat('l, j F Y'),
            'namaGuru' => $ptk->nama_lengkap,
            'libur' => $hari->libur,
            'sekarang' => $sekarang,
            'keadaanSekarang' => $sekarang === null ? null : $this->keadaan($sekarang),
            'lain' => array_values(array_filter($hari->blok, fn (BlokPertemuan $blok): bool => $blok !== $sekarang)),
            'tautanJurnal' => fn (BlokPertemuan $blok): string => IsiJurnal::getUrl(['blok' => $blok->kunci()]),
            'statusJurnal' => fn (BlokPertemuan $blok): string => $blok->jurnal === null ? 'Belum diisi' : 'Sudah diisi · '.$blok->jurnal->status->label(),
            'rekan' => fn (BlokPertemuan $blok): string => implode(', ', array_map(
                fn (Ptk $guru): string => $guru->nama_lengkap,
                array_filter($blok->guru, fn (Ptk $guru): bool => $guru->getKey() !== $ptk->getKey()),
            )),
        ];
    }

    /**
     * "Sedang berlangsung", "Mulai pukul 09.15", atau "Sudah selesai".
     */
    private function keadaan(BlokPertemuan $blok): string
    {
        $sekarang = app(WaktuSekolah::class)->sekarang();

        return match (true) {
            $sekarang < $blok->mulaiPada => 'Mulai pukul '.str_replace(':', '.', $blok->mulai),
            $sekarang >= $blok->selesaiPada => 'Sudah selesai',
            default => 'Sedang berlangsung',
        };
    }
}
