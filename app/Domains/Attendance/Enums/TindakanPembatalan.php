<?php

namespace App\Domains\Attendance\Enums;

/**
 * Apa yang terjadi pada satu tanggal bila permohonan dibatalkan.
 */
enum TindakanPembatalan: string
{
    case BelumBerlaku = 'belum_berlaku';
    case Ditarik = 'ditarik';
    case Alpa = 'alpa';
    case Hadir = 'hadir';
    case HadirTanpaMasuk = 'hadir_tanpa_masuk';
    case SudahDiubah = 'sudah_diubah';
    case TidakWajib = 'tidak_wajib';
    case CatatanHilang = 'catatan_hilang';
    case LewatBatas = 'lewat_batas';
    case SemesterBerakhir = 'semester_berakhir';

    /**
     * Apakah tanggal itu lepas dari permohonan. Tanggal yang tetap berlaku
     * tidak diubah sama sekali.
     */
    public function membatalkanHari(): bool
    {
        return ! in_array($this, [self::LewatBatas, self::SemesterBerakhir], true);
    }
}
