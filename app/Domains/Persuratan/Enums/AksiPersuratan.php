<?php

namespace App\Domains\Persuratan\Enums;

/**
 * Aksi Persuratan yang dicatat eksplisit di log aktivitas (kolom `event`).
 */
enum AksiPersuratan: string
{
    case KodeSuratDitambah = 'kode_surat_ditambah';
    case KodeSuratNamaDiubah = 'kode_surat_nama_diubah';
    case KodeSuratKodeDiubah = 'kode_surat_kode_diubah';
    case KodeSuratDiaktifkan = 'kode_surat_diaktifkan';
    case KodeSuratDinonaktifkan = 'kode_surat_dinonaktifkan';
    case KodeSuratDihapus = 'kode_surat_dihapus';
    case SuratKeluarDinomori = 'surat_keluar_dinomori';
    case SuratKeluarDisalin = 'surat_keluar_disalin';
    case SuratMasukDicatat = 'surat_masuk_dicatat';
    case SuratMasukDikoreksi = 'surat_masuk_dikoreksi';
    case SuratMasukPindaianDiganti = 'surat_masuk_pindaian_diganti';
    case SuratMasukDibatalkan = 'surat_masuk_dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::KodeSuratDitambah => 'Kode surat ditambah',
            self::KodeSuratNamaDiubah => 'Nama kode surat diubah',
            self::KodeSuratKodeDiubah => 'Kode surat diubah',
            self::KodeSuratDiaktifkan => 'Kode surat diaktifkan',
            self::KodeSuratDinonaktifkan => 'Kode surat dinonaktifkan',
            self::KodeSuratDihapus => 'Kode surat dihapus',
            self::SuratKeluarDinomori => 'Surat keluar diberi nomor',
            self::SuratKeluarDisalin => 'Surat keluar disalin ke draf baru',
            self::SuratMasukDicatat => 'Surat masuk dicatat',
            self::SuratMasukDikoreksi => 'Surat masuk dikoreksi',
            self::SuratMasukPindaianDiganti => 'Pindaian surat masuk diganti',
            self::SuratMasukDibatalkan => 'Surat masuk dibatalkan',
        };
    }
}
