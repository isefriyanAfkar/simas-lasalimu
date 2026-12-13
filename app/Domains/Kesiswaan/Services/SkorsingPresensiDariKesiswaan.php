<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Attendance\Services\SkorsingPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use Illuminate\Database\Eloquent\Builder;

/**
 * Mengisi kontrak SkorsingPresensi (Attendance) dengan skorsing aktif
 * (dibatalkan_pada kosong) dari tabel skorsing_siswa, rentang tanggalnya
 * termasuk kedua ujung. Diikat di AppServiceProvider. Hanya membaca.
 *
 * diskorsPada dan siswaDiskorsPada membaca dengan kunci bersama (locking
 * read), karena dipakai penulis presensi di dalam transaksinya: bacaan itu
 * selalu melihat skorsing terkomit terbaru, juga di balik snapshot
 * transaksi, dan menunggu penulis skorsing yang sedang berjalan. rentang
 * untuk rekap dan tampilan, tanpa kunci.
 */
class SkorsingPresensiDariKesiswaan implements SkorsingPresensi
{
    public function diskorsPada(int $siswaId, string $tanggal): bool
    {
        return $this->aktifPada($tanggal)->where('siswa_id', $siswaId)->sharedLock()->exists();
    }

    public function siswaDiskorsPada(string $tanggal, ?array $siswaId = null): array
    {
        if ($siswaId === []) {
            return [];
        }

        $kueri = $this->aktifPada($tanggal);

        if ($siswaId !== null) {
            $kueri->whereIn('siswa_id', $siswaId);
        }

        return $kueri->sharedLock()->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->unique()->sort()->values()->all();
    }

    public function rentang(?array $siswaId, string $dari, string $sampai): array
    {
        if ($siswaId === []) {
            return [];
        }

        return SkorsingSiswa::query()
            ->whereNull('dibatalkan_pada')
            ->when($siswaId !== null, fn (Builder $query): Builder => $query->whereIn('siswa_id', $siswaId))
            ->whereDate('tanggal_mulai', '<=', $sampai)
            ->whereDate('tanggal_selesai', '>=', $dari)
            ->orderBy('siswa_id')
            ->orderBy('tanggal_mulai')
            ->get()
            ->map(fn (SkorsingSiswa $skorsing): array => [
                'siswa_id' => (int) $skorsing->siswa_id,
                'rombel_id' => (int) $skorsing->rombel_id,
                'mulai' => $skorsing->tanggal_mulai->format('Y-m-d'),
                'selesai' => $skorsing->tanggal_selesai->format('Y-m-d'),
            ])
            ->all();
    }

    /**
     * Skorsing aktif yang mencakup $tanggal (kedua ujung termasuk).
     *
     * @return Builder<SkorsingSiswa>
     */
    private function aktifPada(string $tanggal): Builder
    {
        return SkorsingSiswa::query()
            ->whereNull('dibatalkan_pada')
            ->whereDate('tanggal_mulai', '<=', $tanggal)
            ->whereDate('tanggal_selesai', '>=', $tanggal);
    }
}
