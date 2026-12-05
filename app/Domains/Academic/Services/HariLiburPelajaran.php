<?php

namespace App\Domains\Academic\Services;

/**
 * Hari libur yang dibutuhkan jam pelajaran, tanpa membuat Academic
 * bergantung pada domain yang menyimpannya. Attendance yang mengisinya
 * (App\Domains\Attendance\Services\HariLiburUntukPelajaran, diikat di
 * AppServiceProvider).
 */
interface HariLiburPelajaran
{
    /**
     * Nama hari libur pada $tanggal (Y-m-d), jenis apa pun: untuk semua,
     * khusus siswa, atau khusus PTK. Tanpa guru tidak ada yang mengajar atau
     * mengisi jurnal kelas, jadi setiap hari libur menghentikan pelajaran.
     * Null kalau $tanggal bukan hari libur.
     */
    public function liburPada(string $tanggal): ?string;

    /**
     * Nama hari libur setiap tanggal dari $dari sampai $sampai (keduanya
     * Y-m-d, keduanya termasuk), dengan aturan yang sama seperti liburPada.
     * Tanggal yang bukan hari libur tidak muncul. Kosong kalau $dari sesudah
     * $sampai.
     *
     * @return array<string, string> tanggal Y-m-d => nama, urut tanggal
     */
    public function liburAntara(string $dari, string $sampai): array;
}
