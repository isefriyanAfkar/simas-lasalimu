<?php

namespace App\Domains\Attendance\Enums;

/**
 * Siapa yang menetapkan status kehadiran kelas seorang siswa: guru lewat
 * jurnal (JurnalMengajarService), atau penutupan jurnal
 * (PenutupanJurnalService: alpa, bolos, serta sakit dan izin dari gerbang).
 * Hanya status dari penutupan yang boleh disesuaikan lagi dengan gerbang.
 */
enum AsalStatusKehadiran: string
{
    case Guru = 'guru';
    case Penutupan = 'penutupan';
}
