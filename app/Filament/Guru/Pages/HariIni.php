<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Ptk;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;

/**
 * Halaman awal panel guru: jam mengajar guru yang masuk pada hari ini
 * (PertemuanGuru), dengan blok yang sedang berlangsung atau berikutnya di
 * kartu utama dan blok lain di bawahnya. Kartu utama berjudul "Sekarang",
 * atau "Berikutnya" bila blok itu belum mulai. Setiap blok menyebut apakah
 * jurnalnya sudah diisi dan menautkan ke Isi jurnal, kecuali blok yang
 * diserahkan kepada guru pengganti atau sudah ditukar. Blok yang guru ini
 * gantikan dan blok di luar jadwal disebut begitu. Tautan Mengajar di luar
 * jadwal membuka tukar jam. Bagian Jurnal yang dibuka menyebut jurnal hari
 * lalu yang kuncinya dibuka operator (PertemuanGuru::jurnalDibuka), dengan
 * batasnya dan tautan ke Isi jurnal untuk tanggal itu. Hanya membaca.
 * Halaman awal ini juga dibuka Petugas Persuratan yang bukan guru
 * (TerbukaBagiPetugasPersuratan) dan Petugas Perpustakaan yang bukan guru
 * (TerbukaBagiPetugasPerpustakaan); bagi mereka jam mengajarnya kosong.
 */
class HariIni extends Page implements TerbukaBagiPetugasPerpustakaan, TerbukaBagiPetugasPersuratan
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
            'judulSekarang' => $sekarang !== null && $this->belumMulai($sekarang) ? 'Berikutnya' : 'Sekarang',
            'keadaanSekarang' => $sekarang === null ? null : $this->keadaan($sekarang),
            'lain' => array_values(array_filter($hari->blok, fn (BlokPertemuan $blok): bool => $blok !== $sekarang)),
            'tautanJurnal' => fn (BlokPertemuan $blok): string => IsiJurnal::getUrl(['blok' => $blok->kunci()]),
            'bisaDiisi' => fn (BlokPertemuan $blok): bool => ! $blok->digantikanBagi($ptk) && $blok->jurnal?->status !== StatusPertemuan::Ditukar,
            'statusJurnal' => fn (BlokPertemuan $blok): string => $this->statusJurnal($blok, $ptk),
            'tautanTukar' => MengajarDiLuarJadwal::getUrl(),
            'dibuka' => array_map(fn (BlokPertemuan $blok): array => [
                'waktu' => CarbonImmutable::parse($blok->tanggal)->locale('id')->translatedFormat('l, j F Y').' · '.$blok->jam().' · '.$blok->pukul(),
                'kelas' => $blok->label(),
                'batas' => 'Bisa diubah sampai '.$blok->jurnal?->dibuka_sampai?->locale('id')->translatedFormat('l, j F Y \p\u\k\u\l H.i'),
                'tautan' => IsiJurnal::getUrl(['blok' => $blok->kunci(), 'pada' => $blok->tanggal]),
            ], app(PertemuanGuru::class)->jurnalDibuka($ptk)),
            'rekan' => fn (BlokPertemuan $blok): string => implode(', ', array_map(
                fn (Ptk $guru): string => $guru->nama_lengkap,
                array_filter($blok->guru, fn (Ptk $guru): bool => $guru->getKey() !== $ptk->getKey()),
            )),
        ];
    }

    /**
     * Keadaan jurnal blok bagi guru ini, misalnya "Belum diisi",
     * "Digantikan oleh Sari", "Menggantikan Hafida · Belum diisi", "Di luar
     * jadwal · Sudah diisi · Terlaksana", atau "Ditukar ke Senin, 7
     * Desember 2026 jam ke-6".
     */
    private function statusJurnal(BlokPertemuan $blok, Ptk $ptk): string
    {
        if ($blok->digantikanBagi($ptk)) {
            return 'Digantikan oleh '.$blok->penggantian?->ptkPengganti->nama_lengkap;
        }

        $jurnal = $blok->jurnal;

        if ($jurnal?->status === StatusPertemuan::Ditukar) {
            $ke = $jurnal->ditukarKe;

            return $ke === null ? 'Ditukar' : 'Ditukar ke '.$ke->tanggal->locale('id')->translatedFormat('l, j F Y').' jam ke-'.$ke->jam_mulai_ke;
        }

        $keadaan = $jurnal === null ? 'Belum diisi' : 'Sudah diisi · '.$jurnal->status->label();

        return match (true) {
            $blok->menggantikanBagi($ptk) => 'Menggantikan '.$blok->penggantian?->ptkAsal->nama_lengkap.' · '.$keadaan,
            $blok->diLuarJadwal() => 'Di luar jadwal · '.$keadaan,
            default => $keadaan,
        };
    }

    /**
     * "Sedang berlangsung", "Mulai pukul 09.15", atau "Sudah selesai".
     */
    private function keadaan(BlokPertemuan $blok): string
    {
        $sekarang = app(WaktuSekolah::class)->sekarang();

        return match (true) {
            $this->belumMulai($blok) => 'Mulai pukul '.str_replace(':', '.', $blok->mulai),
            $sekarang >= $blok->selesaiPada => 'Sudah selesai',
            default => 'Sedang berlangsung',
        };
    }

    /**
     * Apakah blok belum mulai pada waktu sekolah sekarang.
     */
    private function belumMulai(BlokPertemuan $blok): bool
    {
        return app(WaktuSekolah::class)->sekarang() < $blok->mulaiPada;
    }
}
