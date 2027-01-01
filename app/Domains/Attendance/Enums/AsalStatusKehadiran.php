<?php

namespace App\Domains\Attendance\Enums;

/**
 * Siapa yang menetapkan status kehadiran kelas seorang siswa: guru lewat
 * jurnal (JurnalMengajarService), atau penutupan jurnal
 * (PenutupanJurnalService: alpa, bolos, serta sakit dan izin dari gerbang).
 * Hanya status dari penutupan yang boleh disesuaikan lagi dengan gerbang.
 * Skorsing: status ditetapkan sistem karena siswa sedang diskors, tidak
 * pernah diubah guru maupun disesuaikan dengan gerbang.
 * Pembatalan skorsing: baris yang tadinya berasal skorsing dan ditulis ulang
 * sistem saat skorsing dibatalkan, yaitu Hadir untuk siswa yang hari itu
 * Hadir di gerbang (guru tidak bisa mencatatnya selama skorsing aktif), atau
 * tidak hadir pada tanggal yang belum ditutup supaya penutupan
 * memprosesnya. Tidak disesuaikan lagi dengan gerbang, karena bukan
 * ketetapan penutupan.
 * Pembatalan izin: baris yang masih sama dengan izin atau sakit di gerbang
 * tepat sebelum permohonannya dibatalkan. Selanjutnya mengikuti gerbang lewat
 * PenutupanJurnalService::betulkanPembatalanIzin, yang tidak pernah
 * menghasilkan bolos, sampai guru mengubah statusnya.
 * Pembatalan izin, tidak hadir: sama, untuk baris yang gurunya sendiri
 * menandai tidak hadir. Hadir di gerbang menjadi Alpa (tanpa poin), bukan
 * Hadir, karena guru tidak melihat siswanya.
 */
enum AsalStatusKehadiran: string
{
    case Guru = 'guru';
    case Penutupan = 'penutupan';
    case Skorsing = 'skorsing';
    case PembatalanSkorsing = 'pembatalan_skorsing';
    case PembatalanIzin = 'pembatalan_izin';
    case PembatalanIzinTidakHadir = 'batal_izin_absen';

    /**
     * Baris yang mengikuti gerbang karena izin atau sakitnya dibatalkan.
     */
    public function dariPembatalanIzin(): bool
    {
        return $this === self::PembatalanIzin || $this === self::PembatalanIzinTidakHadir;
    }
}
