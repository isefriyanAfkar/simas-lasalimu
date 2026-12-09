<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Services\JadwalPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\KejadianPelajaran;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Ptk;

/**
 * Pertemuan seorang guru pada satu tanggal, untuk panel guru dan jurnal
 * mengajar. Dibaca dari JadwalPelajaran::untuk, jadi hari libur, periode
 * khusus, versi roster yang berlaku, dan penugasan pengganti tetap sudah
 * ditangani di sana; modul ini tidak membaca roster atau jam pelajaran
 * sendiri.
 *
 * - Blok: jam ke- berurutan (menurut nomornya, juga kalau di antaranya ada
 *   istirahat) untuk sasaran yang sama pada tanggal itu. Sasarannya rombel
 *   dan mapel untuk pelajaran rombel, atau kelompok mapel pilihan. Satu
 *   blok diisi satu jurnal.
 * - Team teaching (beberapa penugasan untuk rombel, mapel, dan jam yang
 *   sama) menjadi satu blok dengan semua gurunya; blok itu tampil bagi
 *   setiap guru tersebut.
 * - Tanggal libur tidak punya blok, dan nama liburnya disebut.
 * - Blok "sekarang" (hanya untuk hari ini menurut WaktuSekolah): yang
 *   sedang berlangsung; kalau tidak ada, blok berikutnya; kalau semua sudah
 *   lewat, blok terakhir.
 *
 * Hanya membaca, tanpa kunci.
 */
class PertemuanGuru
{
    public function __construct(
        private JadwalPelajaran $jadwalPelajaran,
        private JamPelajaran $jamPelajaran,
        private WaktuSekolah $waktuSekolah,
    ) {}

    public function hariIni(Ptk $ptk): HariMengajar
    {
        return $this->pada($ptk, $this->waktuSekolah->hariIni());
    }

    public function pada(Ptk $ptk, string $tanggal): HariMengajar
    {
        $hari = $this->jamPelajaran->untuk($tanggal);
        $blok = array_values(array_filter(
            $this->blok($this->jadwalPelajaran->untuk($tanggal)),
            fn (BlokPertemuan $satu): bool => in_array($ptk->getKey(), array_map(fn (Ptk $guru): mixed => $guru->getKey(), $satu->guru), true),
        ));

        return new HariMengajar(
            $tanggal,
            $hari->sumber === SumberJamPelajaran::Libur ? $hari->nama : null,
            $blok,
            $tanggal === $this->waktuSekolah->hariIni() ? $this->sekarang($blok) : null,
        );
    }

    /**
     * Semua blok dari pelajaran satu tanggal, urut jam ke- pertama lalu
     * labelnya.
     *
     * @param  list<KejadianPelajaran>  $kejadian
     * @return list<BlokPertemuan>
     */
    private function blok(array $kejadian): array
    {
        $perSasaran = [];

        foreach ($kejadian as $satu) {
            $sasaran = $satu->kelompok !== null
                ? 'k'.$satu->kelompok->getKey()
                : 'r'.$satu->rombel?->getKey().'-m'.$satu->mataPelajaran->getKey();
            $perSasaran[$sasaran][$satu->jamKe][] = $satu;
        }

        $hasil = [];

        foreach ($perSasaran as $perJam) {
            ksort($perJam);
            $deret = [];

            foreach ($perJam as $jamKe => $satuJam) {
                if ($deret !== [] && array_key_last($deret) !== $jamKe - 1) {
                    $hasil[] = $this->satuBlok($deret);
                    $deret = [];
                }

                $deret[$jamKe] = $satuJam;
            }

            $hasil[] = $this->satuBlok($deret);
        }

        usort($hasil, fn (BlokPertemuan $a, BlokPertemuan $b): int => [$a->jamMulaiKe, $a->label()] <=> [$b->jamMulaiKe, $b->label()]);

        return $hasil;
    }

    /**
     * @param  non-empty-array<int, non-empty-list<KejadianPelajaran>>  $deret  jam ke- berurutan => pelajarannya
     */
    private function satuBlok(array $deret): BlokPertemuan
    {
        $semua = array_merge(...array_values($deret));
        $pertama = $deret[array_key_first($deret)][0];
        $terakhir = $deret[array_key_last($deret)][0];
        $guru = [];
        $penugasan = [];

        foreach ($semua as $satu) {
            if ($satu->ptk !== null) {
                $guru[$satu->ptk->getKey()] = $satu->ptk;
            }

            if ($satu->penugasan !== null) {
                $penugasan[$satu->penugasan->getKey()] = $satu->penugasan;
            }
        }

        usort($guru, fn (Ptk $a, Ptk $b): int => strcasecmp($a->user->name, $b->user->name));
        ksort($penugasan);

        return new BlokPertemuan(
            tanggal: $pertama->tanggal,
            jamMulaiKe: $pertama->jamKe,
            jamSelesaiKe: $terakhir->jamKe,
            mulai: $pertama->mulai,
            selesai: $terakhir->selesai,
            mulaiPada: $pertama->mulaiPada,
            selesaiPada: $terakhir->selesaiPada,
            mataPelajaran: $pertama->mataPelajaran,
            rombel: $pertama->kelompok === null ? $pertama->rombel : null,
            kelompok: $pertama->kelompok,
            guru: $guru,
            penugasan: array_values($penugasan),
        );
    }

    /**
     * @param  list<BlokPertemuan>  $blok
     */
    private function sekarang(array $blok): ?int
    {
        if ($blok === []) {
            return null;
        }

        $sekarang = $this->waktuSekolah->sekarang();

        foreach ($blok as $urutan => $satu) {
            if ($satu->mulaiPada <= $sekarang && $sekarang < $satu->selesaiPada) {
                return $urutan;
            }
        }

        foreach ($blok as $urutan => $satu) {
            if ($satu->mulaiPada > $sekarang) {
                return $urutan;
            }
        }

        return array_key_last($blok);
    }
}
