<?php

namespace App\Domains\Attendance\Enums;

/**
 * Tanda otomatis pada seorang peserta, dibaca dari presensi gerbang hari
 * itu: sakit atau izin di presensi harian (status awalnya ikut sakit atau
 * izin), atau belum tercatat masuk gerbang (status awalnya tetap hadir,
 * guru diminta mengecek).
 */
enum PenandaKehadiran: string
{
    case Sakit = 'sakit';
    case Izin = 'izin';
    case BelumMasukGerbang = 'belum_masuk';

    public function keterangan(): string
    {
        return match ($this) {
            self::Sakit => 'Sakit di presensi harian',
            self::Izin => 'Izin di presensi harian',
            self::BelumMasukGerbang => 'Belum tercatat masuk gerbang, mohon dicek',
        };
    }

    /**
     * Status awal peserta bertanda ini, sebelum guru mengubahnya.
     */
    public function statusAwal(): StatusKehadiranKelas
    {
        return match ($this) {
            self::Sakit => StatusKehadiranKelas::Sakit,
            self::Izin => StatusKehadiranKelas::Izin,
            self::BelumMasukGerbang => StatusKehadiranKelas::Hadir,
        };
    }
}
