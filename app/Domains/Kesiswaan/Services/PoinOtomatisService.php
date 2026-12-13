<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use Illuminate\Support\Facades\DB;

/**
 * Memutuskan catatan poin otomatis apa yang SEHARUSNYA ada untuk seorang
 * siswa pada satu tanggal, berdasarkan presensi gerbang hari itu, lalu
 * menyerahkan penulisannya ke PoinService::sinkronOtomatis (satu transaksi,
 * satu kunci ringkasan). Service ini sendiri tidak menulis apa pun.
 *
 * Aturan pemicu (pemicuYangBerlaku):
 * - alpa: status presensi gerbang hari itu alpa;
 * - terlambat: menit_terlambat lebih dari 0, apa pun sumber presensinya
 *   (scan, manual, koreksi).
 * Pemicu baru (misalnya bolos) cukup ditambahkan di pemicuYangBerlaku dan
 * punya aturan berpemicu di aturan_poin; penulisan dan pembatalannya sudah
 * umum untuk semua PemicuPoin.
 *
 * Hitung ulang bersifat idempoten dan berlaku untuk koreksi: catatan
 * otomatis yang masih benar dibiarkan (bobot lama tetap), yang tidak lagi
 * benar dibatalkan ("koreksi presensi"), yang belum ada dibuat. Rombel
 * catatan adalah rombel yang tersimpan di catatan presensi gerbang hari itu
 * (rombel saat kejadian), bukan rombel siswa sekarang. Tanggal sesudah hari
 * ini dan tanggal di luar semester mana pun tidak diproses.
 */
class PoinOtomatisService
{
    public function __construct(
        private PresensiGerbang $presensiGerbang,
        private PeriodeAkademik $periodeAkademik,
        private PoinService $poinService,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * Menyamakan catatan poin otomatis siswa pada $tanggal (Y-m-d) dengan
     * presensi gerbang saat ini. Tidak berbuat apa-apa (dan tidak membuat
     * baris ringkasan) kalau tidak ada pemicu dan tidak ada catatan otomatis
     * aktif. Presensi dibaca ulang setelah kunci ringkasan diperoleh, jadi
     * dua hitung ulang bersamaan untuk siswa yang sama berurutan dan yang
     * terakhir selalu memakai presensi terkini.
     */
    public function hitungUlang(int $siswaId, string $tanggal): void
    {
        if ($tanggal > $this->waktuSekolah->hariIni()) {
            return;
        }

        $semester = $this->periodeAkademik->semesterPada($tanggal);

        if ($semester === null) {
            return;
        }

        if ($this->pemicuYangBerlaku($this->bacaPresensi($siswaId, $tanggal)) === [] && ! $this->poinService->adaCatatanOtomatisAktif($siswaId, $tanggal)) {
            return;
        }

        DB::transaction(function () use ($siswaId, $tanggal, $semester): void {
            $this->poinService->kunciRingkasan($siswaId, (int) $semester->tahun_ajaran_id);
            $presensi = $this->bacaPresensi($siswaId, $tanggal);

            $this->poinService->sinkronOtomatis($siswaId, $tanggal, $semester, $presensi['rombel_id'] ?? null, $this->pemicuYangBerlaku($presensi));
        });
    }

    /**
     * @return array{status: StatusPresensi, jam_masuk: string|null, menit_terlambat: int|null, rombel_id: int|null}|null
     */
    private function bacaPresensi(int $siswaId, string $tanggal): ?array
    {
        return $this->presensiGerbang->statusSiswaPada($tanggal, [$siswaId])[$siswaId] ?? null;
    }

    /**
     * @param  array{status: StatusPresensi, jam_masuk: string|null, menit_terlambat: int|null, rombel_id: int|null}|null  $presensi
     * @return list<PemicuPoin>
     */
    private function pemicuYangBerlaku(?array $presensi): array
    {
        if ($presensi === null) {
            return [];
        }

        $pemicu = [];

        if ($presensi['status'] === StatusPresensi::Alpa) {
            $pemicu[] = PemicuPoin::Alpa;
        }

        if (($presensi['menit_terlambat'] ?? 0) > 0) {
            $pemicu[] = PemicuPoin::Terlambat;
        }

        return $pemicu;
    }
}
