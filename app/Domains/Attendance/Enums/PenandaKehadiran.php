<?php

namespace App\Domains\Attendance\Enums;

/**
 * Tanda otomatis pada seorang peserta, dibaca dari presensi gerbang hari
 * itu: sakit, izin, atau dispensasi di presensi harian (status awalnya
 * ikut sama), atau belum tercatat masuk gerbang (status awalnya tetap
 * hadir, guru diminta mengecek), atau sedang diskors (status awalnya
 * skorsing, mendahului catatan gerbang).
 */
enum PenandaKehadiran: string
{
    case Sakit = 'sakit';
    case Izin = 'izin';
    case Dispensasi = 'dispensasi';
    case BelumMasukGerbang = 'belum_masuk';
    case Skorsing = 'skorsing';

    public function keterangan(): string
    {
        return match ($this) {
            self::Skorsing => 'Sedang diskors',
            self::Sakit => 'Sakit di presensi harian',
            self::Izin => 'Izin di presensi harian',
            self::Dispensasi => 'Dispensasi di presensi harian',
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
            self::Dispensasi => StatusKehadiranKelas::Dispensasi,
            self::BelumMasukGerbang => StatusKehadiranKelas::Hadir,
            self::Skorsing => StatusKehadiranKelas::Skorsing,
        };
    }
}
