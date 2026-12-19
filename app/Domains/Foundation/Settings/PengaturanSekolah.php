<?php

namespace App\Domains\Foundation\Settings;

use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\ZonaWaktu;
use Spatie\LaravelSettings\Settings;

/**
 * Identitas sekolah dan pengaturan cetak. Hanya ditulis lewat
 * PengaturanSekolahService.
 *
 * - zona_waktu bawaannya WITA dan diterapkan sebagai zona waktu aplikasi
 *   saat boot (PengaturanSekolahService::terapkanZonaWaktu).
 * - Isian lain null sampai pengaturan disimpan pertama kali; kop_instansi
 *   bawaannya daftar kosong.
 * - logo dan logo_instansi: path di disk public, masing-masing di
 *   foldernya sendiri (PengaturanSekolahService::LOGO_DIRECTORY dan
 *   LOGO_INSTANSI_DIRECTORY). Logo instansi tampil di kiri kop cetak.
 * - kepala_sekolah_ptk_id: PTK aktif yang menandatangani dokumen cetak;
 *   nama bergelar dan NIP dibaca lewat Ptk. Tidak ada tabel riwayat
 *   jabatan: pergantiannya tercatat di log pengaturan, dan dokumen resmi
 *   menyalin penanda tangan saat disetujui.
 * - pembina_kesiswaan_ptk_id: guru aktif yang menjadi Pembina Kesiswaan di
 *   E-POIN; hak E-POIN dibaca lewat PetugasKesiswaan. Kosong sampai diisi.
 * - petugas_persuratan_ptk_ids: id PTK aktif (guru atau tendik, satu atau
 *   lebih, tanpa duplikat) yang menjadi Petugas Persuratan; hak persuratan
 *   dibaca lewat App\Domains\Persuratan\Services\PetugasPersuratan.
 *   Daftar kosong sampai diisi.
 * - tempat_tanda_tangan: kota di atas tanda tangan ("Lasalimu, 7 Desember
 *   2026").
 * - kop_instansi: baris kop di atas nama sekolah, urut dari atas
 *   ("PEMERINTAH PROVINSI ...", "DINAS PENDIDIKAN ...").
 *
 * Docblock pada properti akan membuat spatie/laravel-settings berhenti
 * meng-cast menurut tipe properti (yang dibaca hanya @var di docblock),
 * jadi catatan ditulis di sini.
 */
class PengaturanSekolah extends Settings
{
    public ZonaWaktu $zona_waktu;

    public ?string $nama_sekolah;

    public ?string $npsn;

    public ?Jenjang $jenjang;

    public ?string $alamat;

    public ?string $telepon;

    public ?string $email;

    public ?string $logo;

    public ?int $kepala_sekolah_ptk_id;

    public ?int $pembina_kesiswaan_ptk_id;

    public array $petugas_persuratan_ptk_ids;

    public ?string $tempat_tanda_tangan;

    public array $kop_instansi;

    public ?string $logo_instansi;

    public static function group(): string
    {
        return 'sekolah';
    }
}
