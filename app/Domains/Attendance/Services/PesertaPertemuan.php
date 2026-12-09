<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Attendance\Enums\PenandaKehadiran;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\People\Models\Siswa;

/**
 * Seorang peserta pertemuan seperti dibaca PertemuanGuru::peserta: siswanya,
 * rombelnya (yang tersimpan di jurnal, atau rombelnya sekarang kalau belum
 * tersimpan), status kehadirannya (yang tersimpan, atau status awal), dan
 * penanda otomatis dari presensi gerbang.
 */
final readonly class PesertaPertemuan
{
    public function __construct(
        public Siswa $siswa,
        public Rombel $rombel,
        public StatusKehadiranKelas $status,
        public ?PenandaKehadiran $penanda,
    ) {}
}
