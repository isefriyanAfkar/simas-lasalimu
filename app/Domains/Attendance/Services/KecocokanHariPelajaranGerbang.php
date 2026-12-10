<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Services\HariPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\SlotJamPelajaran;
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
 * yang berlaku pada tanggal itu (JadwalPresensi::versiMingguanAntara, satu
 * query untuk ketujuh tanggal). Hari libur,
 * periode khusus, dan pengecualian waktu diabaikan, karena yang
 * dibandingkan pengaturan mingguan. Pada hari yang punya keduanya, Mulai
 * pulang siswa yang lebih awal dari selesainya blok pelajaran terakhir
 * juga diperingatkan, karena penutupan jurnal hanya membebaskan blok
 * sesudah jam pulang pada tanggal yang punya pengecualian waktu. Selama
 * jadwal jam pelajaran mingguan belum diatur sama sekali, tidak ada yang
 * dibandingkan.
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
        $sampai = CarbonImmutable::parse($hariIni)->addDays(6)->toDateString();

        foreach ($this->jadwalPresensi->versiMingguanAntara(KelompokPresensi::Siswa, $hariIni, $sampai) as $tanggal => $versi) {
            $hari = Hari::dari($tanggal);
            $adaPelajaran = isset($pelajaran[$hari->value]) && $pelajaran[$hari->value]->adaPelajaran();
            $adaGerbang = $versi->hari_sekolah;

            if ($adaPelajaran && ! $adaGerbang) {
                $perHari[$hari->value] = "{$hari->label()}: ada pelajaran, tetapi tidak ada jam gerbang siswa.";
            } elseif (! $adaPelajaran && $adaGerbang) {
                $perHari[$hari->value] = "{$hari->label()}: ada jam gerbang siswa, tetapi tidak ada pelajaran.";
            } elseif ($adaPelajaran && $versi->mulai_pulang !== null) {
                $blokTerakhir = $this->blokPelajaranTerakhir($pelajaran[$hari->value]);
                $mulaiPulang = substr($versi->mulai_pulang, 0, 5);

                if ($blokTerakhir !== null && $mulaiPulang < substr($blokTerakhir->selesai, 0, 5)) {
                    $perHari[$hari->value] = sprintf(
                        '%s: Mulai pulang siswa %s lebih awal dari blok pelajaran terakhir (%s–%s).',
                        $hari->label(),
                        $this->jam($mulaiPulang),
                        $this->jam($blokTerakhir->mulai),
                        $this->jam($blokTerakhir->selesai),
                    );
                }
            }
        }

        ksort($perHari);

        return array_values($perHari);
    }

    /**
     * Slot pelajaran yang selesai paling akhir pada hari itu, atau null
     * kalau hari itu tidak punya slot pelajaran.
     */
    private function blokPelajaranTerakhir(HariPelajaran $hari): ?SlotJamPelajaran
    {
        $terakhir = null;

        foreach ($hari->slot as $slot) {
            if ($slot->jenis === JenisSlotJam::Pelajaran && ($terakhir === null || $slot->selesai > $terakhir->selesai)) {
                $terakhir = $slot;
            }
        }

        return $terakhir;
    }

    /**
     * Jam "HH:MM[:SS]" sebagai "HH.MM", seperti tulisan jam di layar.
     */
    private function jam(string $jam): string
    {
        return str_replace(':', '.', substr($jam, 0, 5));
    }
}
