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
 * Aturan, berurutan:
 * 1. tahap baru = tahap tertinggi yang dicapai total (TahapPoin::untukTotal);
 * 2. tugas MENUNGGU yang ambangnya di atas total gugur ("Total poin turun di
 *    bawah ambang");
 * 3. tugas MENUNGGU di bawah tahap baru gugur ("Dilampaui tahap N");
 * 4. untuk tahap baru: belum ada baris, dibuat berstatus menunggu; ada dan
 *    gugur, DIAKTIFKAN KEMBALI (baris yang sama, total dan waktu
 *    diperbarui, alasan gugur dikosongkan); ada dan menunggu atau selesai,
 *    dibiarkan. Syarat: kalau di tahun ajaran dan untuk siswa yang sama sudah
 *    ada tindak lanjut SELESAI dengan tahap LEBIH TINGGI dari tahap baru,
 *    tahap baru tidak dibuat dan tidak diaktifkan kembali (tahap yang lebih
 *    tinggi sudah ditangani, jadi tahap di bawahnya tidak perlu lagi).
 * Lompatan hanya membuat tahap tertinggi; tahap di bawahnya yang belum
 * pernah ada tidak dibuat. Tugas SELESAI tidak pernah disentuh.
 *
 * Log aktivitas ('kesiswaan', subjek siswa) dicatat untuk dibuat,
 * diaktifkan kembali, dan gugur, tanpa pelaku karena yang memicu adalah
 * hitung ulang sistem (pencatat poinnya sudah ada di log PoinService), dan
 * tanpa rincian pelanggaran. Event TahapPoinTercapai dipancarkan saat dibuat
 * atau diaktifkan kembali, dan baru sampai setelah transaksi commit.
 */
class TahapanPoin
{
    public const string LOG_NAME = PoinService::LOG_NAME;

    public function __construct(private WaktuSekolah $waktuSekolah) {}

    /**
     * Prasyarat: dipanggil di dalam DB::transaction yang sudah memegang kunci
     * baris ringkasan_poin siswa dan tahun ajaran itu (PoinService), supaya
     * dua penulis bersamaan tidak membuat tugas ganda. Jangan dipanggil dari
     * tempat lain.
     *
     * Langkah 2 dan 3 (gugur) selalu berjalan. Langkah 4 (buat atau aktifkan
     * kembali tahap baru) dilewati kalau sudah ada tindak lanjut selesai di
     * tahap yang lebih tinggi dari tahap baru.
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
            if ($baris->status !== StatusTindakLanjut::Menunggu) {
                continue;
            }

            if ($baris->tahap->ambang() > $totalPelanggaran) {
                $this->gugurkan($baris, 'Total poin turun di bawah ambang', $totalPelanggaran, $sekarang);
            } elseif ($tahapBaru !== null && $baris->tahap->ambang() < $tahapBaru->ambang()) {
                $this->gugurkan($baris, "Dilampaui tahap {$tahapBaru->value}", $totalPelanggaran, $sekarang);
            }
        }

        if ($tahapBaru === null) {
            return;
        }

        $sudahSelesaiDiAtas = $tugas->contains(
            fn (TindakLanjutPoin $baris): bool => $baris->status === StatusTindakLanjut::Selesai
                && $baris->tahap->ambang() > $tahapBaru->ambang(),
        );

        if ($sudahSelesaiDiAtas) {
            return;
        }

        $ada = $tugas->first(fn (TindakLanjutPoin $baris): bool => $baris->tahap === $tahapBaru);

        if ($ada === null) {
            $this->buat($siswaId, $tahunAjaranId, $tahapBaru, $totalPelanggaran, $sekarang);
        } elseif ($ada->status === StatusTindakLanjut::Gugur) {
            $this->aktifkanKembali($ada, $totalPelanggaran, $sekarang);
        }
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
