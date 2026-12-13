<?php

namespace App\Domains\Attendance\Services;

/**
 * Siapa yang sedang diskors pada suatu tanggal, yang dibutuhkan presensi
 * kelas (pertemuan, jurnal, penutupan jurnal, rekap) tanpa membuat
 * Attendance bergantung pada domain yang menyimpan skorsing. Kesiswaan yang
 * mengisinya (App\Domains\Kesiswaan\Services\SkorsingPresensiDariKesiswaan,
 * diikat di AppServiceProvider). Hanya skorsing aktif (belum dibatalkan)
 * yang dihitung, dan rentang tanggalnya termasuk kedua ujung. Hanya
 * membaca.
 *
 * Anti-balapan: diskorsPada dan siswaDiskorsPada dipakai penulis presensi
 * di dalam transaksinya, jadi keduanya membaca dengan kunci bersama
 * (locking read): selalu melihat skorsing terkomit terbaru dan menunggu
 * penulis skorsing yang sedang berjalan. rentang dipakai untuk rekap dan
 * tampilan, jadi dibaca tanpa kunci.
 */
interface SkorsingPresensi
{
    /**
     * Apakah siswa itu diskors pada $tanggal (Y-m-d). Dibaca dengan kunci
     * bersama.
     */
    public function diskorsPada(int $siswaId, string $tanggal): bool;

    /**
     * Id siswa yang diskors pada $tanggal (Y-m-d), terurut naik; dibatasi
     * pada $siswaId kalau diberikan. Dibaca dengan kunci bersama.
     *
     * @param  list<int>|null  $siswaId
     * @return list<int>
     */
    public function siswaDiskorsPada(string $tanggal, ?array $siswaId = null): array;

    /**
     * Skorsing aktif $siswaId yang beririsan dengan rentang $dari sampai
     * $sampai (Y-m-d, inklusif), terurut menurut siswa lalu tanggal mulai.
     * Dibaca tanpa kunci.
     *
     * $siswaId null berarti semua siswa; daftar kosong berarti tidak ada.
     * Setiap elemen memuat rombel_id, yaitu rombel siswa saat skorsing
     * dijatuhkan (tersimpan di skorsing), yang dipakai rekap untuk
     * mengelompokkan per rombel tanpa menghitung ulang masa lalu.
     *
     * @param  list<int>|null  $siswaId
     * @return list<array{siswa_id: int, rombel_id: int, mulai: string, selesai: string}>
     */
    public function rentang(?array $siswaId, string $dari, string $sampai): array;
}
