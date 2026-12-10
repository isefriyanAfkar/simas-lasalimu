<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\KecocokanHariSekolah;
use App\Domains\Foundation\Services\WaktuSekolah;
use Carbon\CarbonImmutable;

/**
 * Membandingkan hari pelajaran dengan hari gerbang siswa selama tujuh hari
 * mulai hari ini: hari pelajaran menurut jadwal jam pelajaran mingguan
 * yang berlaku pada tiap tanggal (JamPelajaran::mingguanPada, hanya slot
 * pelajaran), hari gerbang menurut versi mingguan waktu presensi siswa
 * yang berlaku pada tanggal itu (JadwalPresensi::versiMingguan). Hari libur,
 * periode khusus, dan pengecualian waktu diabaikan, karena yang
 * dibandingkan pengaturan mingguan. Selama jadwal jam pelajaran mingguan
 * belum diatur sama sekali, tidak ada yang dibandingkan.
 */
class KecocokanHariPelajaranGerbang implements KecocokanHariSekolah
{
    public function __construct(
        private JamPelajaran $jamPelajaran,
        private JadwalPresensi $jadwalPresensi,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * @return list<string>
     */
    public function ketidakcocokan(): array
    {
        $hariIni = $this->waktuSekolah->hariIni();
        $pelajaran = $this->jamPelajaran->mingguanPada($hariIni);

        if ($pelajaran === []) {
            return [];
        }

        $perHari = [];

        for ($geser = 0; $geser < 7; $geser++) {
            $tanggal = CarbonImmutable::parse($hariIni)->addDays($geser)->toDateString();
            $hari = Hari::dari($tanggal);
            $adaPelajaran = isset($pelajaran[$hari->value]) && $pelajaran[$hari->value]->adaPelajaran();
            $adaGerbang = $this->jadwalPresensi->versiMingguan(KelompokPresensi::Siswa, $hari, $tanggal)->hari_sekolah;

            if ($adaPelajaran && ! $adaGerbang) {
                $perHari[$hari->value] = "{$hari->label()}: ada pelajaran, tetapi tidak ada jam gerbang siswa.";
            } elseif (! $adaPelajaran && $adaGerbang) {
                $perHari[$hari->value] = "{$hari->label()}: ada jam gerbang siswa, tetapi tidak ada pelajaran.";
            }
        }

        ksort($perHari);

        return array_values($perHari);
    }
}
