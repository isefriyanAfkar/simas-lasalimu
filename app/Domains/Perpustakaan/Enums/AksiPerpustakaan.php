<?php

namespace App\Domains\Perpustakaan\Enums;

/**
 * Aksi Perpustakaan yang dicatat eksplisit di log aktivitas (kolom `event`,
 * log "perpustakaan").
 */
enum AksiPerpustakaan: string
{
    case PengaturanDiubah = 'pengaturan_perpustakaan_diubah';
    case BukuDitambah = 'buku_ditambah';
    case BukuDiubah = 'buku_diubah';
    case BukuTotalDicatatUlang = 'buku_total_dicatat_ulang';
    case BukuDiaktifkan = 'buku_diaktifkan';
    case BukuDinonaktifkan = 'buku_dinonaktifkan';
    case BukuDihapus = 'buku_dihapus';
    case EbookDitambah = 'ebook_ditambah';
    case EbookDiubah = 'ebook_diubah';
    case EbookDiaktifkan = 'ebook_diaktifkan';
    case EbookDinonaktifkan = 'ebook_dinonaktifkan';
    case EbookDihapus = 'ebook_dihapus';
    case PinjamanDicatat = 'pinjaman_dicatat';
    case PinjamanMassalDicatat = 'pinjaman_massal_dicatat';
    case PinjamanMassalDikembalikan = 'pinjaman_massal_dikembalikan';
    case PinjamanDikembalikan = 'pinjaman_dikembalikan';
    case PinjamanHilang = 'pinjaman_hilang';
    case PengembalianDibatalkan = 'pengembalian_dibatalkan';
    case DendaDibuat = 'denda_dibuat';
    case DendaDilunasi = 'denda_dilunasi';
    case DendaDibebaskan = 'denda_dibebaskan';
    case KunjunganDicatat = 'kunjungan_dicatat';
    case KunjunganDibatalkan = 'kunjungan_dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::PengaturanDiubah => 'Pengaturan perpustakaan diubah',
            self::BukuDitambah => 'Buku ditambah',
            self::BukuDiubah => 'Buku diubah',
            self::BukuTotalDicatatUlang => 'Total buku dicatat ulang',
            self::BukuDiaktifkan => 'Buku diaktifkan',
            self::BukuDinonaktifkan => 'Buku dinonaktifkan',
            self::BukuDihapus => 'Buku dihapus',
            self::EbookDitambah => 'E-book ditambah',
            self::EbookDiubah => 'E-book diubah',
            self::EbookDiaktifkan => 'E-book diaktifkan',
            self::EbookDinonaktifkan => 'E-book dinonaktifkan',
            self::EbookDihapus => 'E-book dihapus',
            self::PinjamanDicatat => 'Pinjaman dicatat',
            self::PinjamanMassalDicatat => 'Pinjaman massal dicatat',
            self::PinjamanMassalDikembalikan => 'Pinjaman massal dikembalikan',
            self::PinjamanDikembalikan => 'Pinjaman dikembalikan',
            self::PinjamanHilang => 'Buku dinyatakan hilang',
            self::PengembalianDibatalkan => 'Pengembalian dibatalkan',
            self::DendaDibuat => 'Denda dibuat',
            self::DendaDilunasi => 'Denda dilunasi',
            self::DendaDibebaskan => 'Denda dibebaskan',
            self::KunjunganDicatat => 'Kunjungan dicatat',
            self::KunjunganDibatalkan => 'Kunjungan dibatalkan',
        };
    }
}
