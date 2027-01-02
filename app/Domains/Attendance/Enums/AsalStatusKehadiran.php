<?php

namespace App\Domains\Attendance\Enums;

/**
 * Siapa yang menetapkan status kehadiran kelas seorang siswa: guru lewat
 * jurnal (JurnalMengajarService), atau penutupan jurnal
 * (PenutupanJurnalService: alpa, bolos, serta sakit dan izin dari gerbang).
 * Hanya status dari penutupan yang boleh disesuaikan lagi dengan gerbang.
 * Skorsing: status ditetapkan sistem karena siswa sedang diskors, tidak
 * pernah diubah guru maupun disesuaikan dengan gerbang.
 * Skorsing, tidak hadir: sama dengan skorsing, untuk baris yang sebelum
 * skorsing dicatat sudah ditandai tidak hadir oleh guru padahal siswanya
 * hadir di gerbang. Saat skorsing dibatalkan, pengamatan guru itu
 * dikembalikan dan diproses seperti biasa, termasuk bisa menjadi bolos.
 * Pembatalan skorsing: baris yang tadinya berasal skorsing dan ditulis ulang
 * sistem saat skorsing dibatalkan. Yang hadir di gerbang menjadi Hadir (guru
 * tidak bisa mencatatnya selama skorsing aktif). Selain itu mengikuti gerbang
 * lewat PenutupanJurnalService::betulkanPembatalanIzin dan penutupan jurnal,
 * tanpa pernah menjadi bolos; yang sudah Hadir tidak diubah lagi.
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
    case SkorsingTidakHadir = 'skorsing_absen';
    case PembatalanSkorsing = 'pembatalan_skorsing';
    case PembatalanIzin = 'pembatalan_izin';
    case PembatalanIzinTidakHadir = 'batal_izin_absen';

    /**
     * Baris bekas skorsing, izin, atau sakit yang dibatalkan: mengikuti
     * gerbang dan tidak pernah menjadi bolos.
     */
    public function tidakPernahBolos(): bool
    {
        return in_array($this, [self::PembatalanSkorsing, self::PembatalanIzin, self::PembatalanIzinTidakHadir], true);
    }
}
