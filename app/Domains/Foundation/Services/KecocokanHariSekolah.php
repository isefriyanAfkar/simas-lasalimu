<?php

namespace App\Domains\Foundation\Services;

/**
 * Hari dalam pekan yang punya pelajaran tetapi tidak punya jam gerbang
 * siswa, atau sebaliknya, untuk baris Kesehatan Server dan peringatan di
 * Pengaturan Presensi, tanpa membuat Foundation bergantung pada Academic
 * dan Attendance. Attendance yang mengisinya
 * (App\Domains\Attendance\Services\KecocokanHariPelajaranGerbang, diikat di
 * AppServiceProvider).
 */
interface KecocokanHariSekolah
{
    /**
     * Satu kalimat per hari yang tidak cocok, urut Senin sampai Minggu;
     * kosong kalau semuanya cocok.
     *
     * @return list<string>
     */
    public function ketidakcocokan(): array;
}
