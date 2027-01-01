<?php

namespace App\Domains\Attendance\Enums;

/**
 * Aksi presensi yang dicatat eksplisit di log aktivitas (kolom `event`, log
 * "presensi").
 */
enum AksiPresensi: string
{
    case PengaturanDiubah = 'pengaturan_presensi_diubah';
    case KartuDinonaktifkan = 'kartu_dinonaktifkan';
    case KartuDiganti = 'kartu_diganti';
    case KartuDilepas = 'kartu_dilepas';
    case KartuDipindahkan = 'kartu_dipindahkan';
    case HariWajibPtkDiubah = 'hari_wajib_ptk_diubah';
    case PresensiManual = 'presensi_manual';
    case PresensiDikoreksi = 'presensi_dikoreksi';
    case AlpaOtomatisDihapus = 'alpa_otomatis_dihapus';
    case HariTertutupDibuka = 'hari_tertutup_dibuka';
    case GuruPenggantiDitunjuk = 'guru_pengganti_ditunjuk';
    case GuruPenggantiDibatalkan = 'guru_pengganti_dibatalkan';
    case JamDitukar = 'jam_ditukar';
    case KunciJurnalDibuka = 'kunci_jurnal_dibuka';
    case AlasanTidakTerisiDiisi = 'alasan_tidak_terisi_diisi';
    case KehadiranKelasDisesuaikan = 'kehadiran_kelas_disesuaikan';
    case AlasanJurnalOtomatisDihapus = 'alasan_jurnal_otomatis_dihapus';
    case AlasanJurnalOtomatisDisetel = 'alasan_jurnal_otomatis_disetel';
    case AlpaOtomatisDipulihkan = 'alpa_otomatis_dipulihkan';
    case KehadiranKelasDisesuaikanSkorsing = 'kehadiran_kelas_disesuaikan_skorsing';
    case KehadiranKelasDibetulkanIzin = 'kehadiran_kelas_dibetulkan_izin';
    case CatatanIzinDitarik = 'catatan_izin_ditarik';
    case PresensiDikembalikan = 'presensi_dikembalikan';
    case PermohonanDicatat = 'permohonan_dicatat';
    case PermohonanDibatalkan = 'permohonan_dibatalkan';
    case PermohonanDipendekkan = 'permohonan_dipendekkan';
    case PermohonanDikonfirmasi = 'permohonan_dikonfirmasi';
    case PermohonanDitolak = 'permohonan_ditolak';

    public function label(): string
    {
        return match ($this) {
            self::PengaturanDiubah => 'Pengaturan presensi diubah',
            self::KartuDinonaktifkan => 'Kartu presensi dinonaktifkan',
            self::KartuDiganti => 'Kartu presensi diganti',
            self::KartuDilepas => 'Kartu presensi dilepas',
            self::KartuDipindahkan => 'Kartu presensi dipindahkan',
            self::HariWajibPtkDiubah => 'Hari wajib presensi diubah',
            self::PresensiManual => 'Presensi dicatat manual',
            self::PresensiDikoreksi => 'Presensi dikoreksi',
            self::AlpaOtomatisDihapus => 'Alpa otomatis dihapus',
            self::HariTertutupDibuka => 'Hari tertutup dibuka tanpa alpa otomatis',
            self::GuruPenggantiDitunjuk => 'Guru pengganti ditunjuk',
            self::GuruPenggantiDibatalkan => 'Penunjukan guru pengganti dibatalkan',
            self::JamDitukar => 'Jam mengajar ditukar',
            self::KunciJurnalDibuka => 'Kunci jurnal dibuka',
            self::AlasanTidakTerisiDiisi => 'Alasan jam tidak terisi diisi',
            self::KehadiranKelasDisesuaikan => 'Kehadiran kelas disesuaikan dengan gerbang',
            self::AlasanJurnalOtomatisDihapus => 'Alasan jurnal otomatis dihapus',
            self::AlasanJurnalOtomatisDisetel => 'Alasan jurnal otomatis disetel',
            self::AlpaOtomatisDipulihkan => 'Alpa otomatis dipulihkan karena skorsing dibatalkan',
            self::KehadiranKelasDisesuaikanSkorsing => 'Kehadiran kelas disesuaikan dengan skorsing',
            self::KehadiranKelasDibetulkanIzin => 'Kehadiran kelas dibetulkan karena izin dibatalkan',
            self::CatatanIzinDitarik => 'Catatan izin ditarik',
            self::PresensiDikembalikan => 'Presensi dikembalikan karena izin dibatalkan',
            self::PermohonanDicatat => 'Permohonan izin dicatat',
            self::PermohonanDibatalkan => 'Permohonan izin dibatalkan',
            self::PermohonanDipendekkan => 'Permohonan izin dipendekkan',
            self::PermohonanDikonfirmasi => 'Permohonan izin dikonfirmasi',
            self::PermohonanDitolak => 'Permohonan izin ditolak',
        };
    }
}
