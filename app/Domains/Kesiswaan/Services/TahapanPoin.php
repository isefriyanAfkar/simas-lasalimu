<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Events\TahapPoinTercapai;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;

/**
 * Menyesuaikan tindak lanjut tahap (tindak_lanjut_poin) dengan total poin
 * pelanggaran terbaru seorang siswa di satu tahun ajaran. Hanya dipanggil
 * dari PoinService::perbaruiRingkasan, di dalam transaksi dan di bawah kunci
 * baris ringkasan_poin yang sama dengan penulisan poin.
 *
 * Status tahap mengikuti total saat ini, tidak bergantung pada apakah tahap
 * yang lebih tinggi sudah ditindak. Aturan, berurutan:
 * 1. tahap baru = tahap tertinggi yang dicapai total (TahapPoin::untukTotal);
 * 2. tugas MENUNGGU yang ambangnya di atas total gugur ("Total poin turun di
 *    bawah ambang");
 * 3. tugas MENUNGGU di bawah tahap baru gugur ("Dilampaui tahap N");
 * 4. tugas yang sudah GUGUR diberi alasan yang sesuai total sekarang: ambang
 *    di atas total "Total poin turun di bawah ambang", ambang di bawah tahap
 *    tertinggi sekarang "Dilampaui tahap N" (N tahap tertinggi sekarang).
 *    Hanya alasan yang berubah; status dan waktu gugur tetap, dan tidak ada
 *    event. Yang alasannya sudah benar tidak disentuh;
 * 5. untuk tahap baru: belum ada baris, dibuat berstatus menunggu; ada dan
 *    gugur, DIAKTIFKAN KEMBALI (baris yang sama, total dan waktu
 *    diperbarui, alasan gugur dikosongkan); ada dan menunggu atau selesai,
 *    dibiarkan. Ini berlaku juga kalau tahap di atasnya sudah selesai.
 * Lompatan hanya membuat tahap tertinggi; tahap di bawahnya yang belum
 * pernah ada tidak dibuat (kecuali kelak menjadi tahap tertinggi yang
 * dicapai). Tugas SELESAI tidak pernah disentuh.
 *
 * Log aktivitas ('kesiswaan', subjek siswa) dicatat untuk dibuat,
 * diaktifkan kembali, gugur, dan alasan gugur diperbarui, tanpa pelaku
 * karena yang memicu adalah hitung ulang sistem (pencatat poinnya sudah ada
 * di log PoinService), dan tanpa rincian pelanggaran. Event TahapPoinTercapai
 * dipancarkan saat dibuat atau diaktifkan kembali, dan baru sampai setelah
 * transaksi commit.
 */
class TahapanPoin
{
    public const string LOG_NAME = PoinService::LOG_NAME;

    private const string ALASAN_TURUN = 'Total poin turun di bawah ambang';

    public function __construct(private WaktuSekolah $waktuSekolah) {}

    /**
     * Prasyarat: dipanggil di dalam DB::transaction yang sudah memegang kunci
     * baris ringkasan_poin siswa dan tahun ajaran itu (PoinService), supaya
     * dua penulis bersamaan tidak membuat tugas ganda. Jangan dipanggil dari
     * tempat lain.
     *
     * Semua langkah selalu berjalan; tindak lanjut selesai di tahap yang
     * lebih tinggi tidak menghalangi tahap baru dibuat atau diaktifkan
     * kembali.
     */
    public function sesuaikan(int $siswaId, int $tahunAjaranId, int $totalPelanggaran): void
    {
        $tahapBaru = TahapPoin::untukTotal($totalPelanggaran);
        $sekarang = $this->waktuSekolah->sekarang();

        $tugas = TindakLanjutPoin::query()
            ->where('siswa_id', $siswaId)
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->lockForUpdate()
            ->get();

        foreach ($tugas as $baris) {
            if ($baris->status === StatusTindakLanjut::Menunggu) {
                if ($baris->tahap->ambang() > $totalPelanggaran) {
                    $this->gugurkan($baris, self::ALASAN_TURUN, $totalPelanggaran, $sekarang);
                } elseif ($tahapBaru !== null && $baris->tahap->ambang() < $tahapBaru->ambang()) {
                    $this->gugurkan($baris, "Dilampaui tahap {$tahapBaru->value}", $totalPelanggaran, $sekarang);
                }
            } elseif ($baris->status === StatusTindakLanjut::Gugur) {
                $alasan = $this->alasanGugurSekarang($baris->tahap, $tahapBaru, $totalPelanggaran);

                if ($alasan !== null && $baris->alasan_gugur !== $alasan) {
                    $this->perbaruiAlasanGugur($baris, $alasan, $totalPelanggaran);
                }
            }
        }

        if ($tahapBaru === null) {
            return;
        }

        $ada = $tugas->first(fn (TindakLanjutPoin $baris): bool => $baris->tahap === $tahapBaru);

        if ($ada === null) {
            $this->buat($siswaId, $tahunAjaranId, $tahapBaru, $totalPelanggaran, $sekarang);
        } elseif ($ada->status === StatusTindakLanjut::Gugur) {
            $this->aktifkanKembali($ada, $totalPelanggaran, $sekarang);
        }
    }

    /**
     * Alasan gugur yang benar untuk baris gugur menurut total sekarang:
     * ambang di atas total "turun di bawah ambang"; ambang di bawah tahap
     * tertinggi sekarang "Dilampaui tahap N"; null untuk tahap yang sama
     * dengan tahap tertinggi (akan diaktifkan kembali di langkah 5).
     */
    private function alasanGugurSekarang(TahapPoin $tahap, ?TahapPoin $tahapBaru, int $total): ?string
    {
        if ($tahap->ambang() > $total) {
            return self::ALASAN_TURUN;
        }

        if ($tahapBaru !== null && $tahap->ambang() < $tahapBaru->ambang()) {
            return "Dilampaui tahap {$tahapBaru->value}";
        }

        return null;
    }

    private function buat(int $siswaId, int $tahunAjaranId, TahapPoin $tahap, int $total, CarbonImmutable $sekarang): void
    {
        $baru = TindakLanjutPoin::query()->create([
            'siswa_id' => $siswaId,
            'tahun_ajaran_id' => $tahunAjaranId,
            'tahap' => $tahap,
            'total_saat_tercapai' => $total,
            'tercapai_pada' => $sekarang,
            'status' => StatusTindakLanjut::Menunggu,
        ]);

        $this->catatLog($baru, 'tahap_poin_dibuat', 'Tindak lanjut poin dibuat', null, $total, null);
        event(new TahapPoinTercapai((int) $baru->getKey(), $siswaId, $tahunAjaranId, $tahap, $total));
    }

    private function aktifkanKembali(TindakLanjutPoin $tugas, int $total, CarbonImmutable $sekarang): void
    {
        $tugas->update([
            'status' => StatusTindakLanjut::Menunggu,
            'total_saat_tercapai' => $total,
            'tercapai_pada' => $sekarang,
            'alasan_gugur' => null,
            'gugur_pada' => null,
        ]);

        $this->catatLog($tugas, 'tahap_poin_diaktifkan_kembali', 'Tindak lanjut poin diaktifkan kembali', StatusTindakLanjut::Gugur, $total, null);
        event(new TahapPoinTercapai((int) $tugas->getKey(), $tugas->siswa_id, $tugas->tahun_ajaran_id, $tugas->tahap, $total));
    }

    private function gugurkan(TindakLanjutPoin $tugas, string $alasan, int $total, CarbonImmutable $sekarang): void
    {
        $tugas->update([
            'status' => StatusTindakLanjut::Gugur,
            'alasan_gugur' => $alasan,
            'gugur_pada' => $sekarang,
        ]);

        $this->catatLog($tugas, 'tahap_poin_gugur', 'Tindak lanjut poin gugur', StatusTindakLanjut::Menunggu, $total, $alasan);
    }

    private function perbaruiAlasanGugur(TindakLanjutPoin $tugas, string $alasan, int $total): void
    {
        $tugas->update(['alasan_gugur' => $alasan]);

        $this->catatLog($tugas, 'tahap_poin_alasan_gugur_diperbarui', 'Alasan gugur tindak lanjut poin diperbarui', StatusTindakLanjut::Gugur, $total, $alasan);
    }

    private function catatLog(TindakLanjutPoin $tugas, string $event, string $deskripsi, ?StatusTindakLanjut $statusLama, int $total, ?string $alasanGugur): void
    {
        $properti = [
            'tindak_lanjut_poin_id' => $tugas->getKey(),
            'tahap' => $tugas->tahap->value,
            'status_lama' => $statusLama?->value,
            'status_baru' => $tugas->status->value,
            'total' => $total,
        ];

        if ($alasanGugur !== null) {
            $properti['alasan_gugur'] = $alasanGugur;
        }

        activity(self::LOG_NAME)
            ->performedOn(Siswa::query()->findOrFail($tugas->siswa_id))
            ->event($event)
            ->withProperties($properti)
            ->log($deskripsi);
    }
}
