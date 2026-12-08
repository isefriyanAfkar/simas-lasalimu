<?php

namespace App\Domains\Academic\Services;

/**
 * Isi cetak satu versi roster tanpa HTML (DokumenRoster::untuk), digambar
 * templat cetak/roster lewat PdfRoster. Huruf besar dan gaya lain diatur di
 * templat, bukan di sini.
 *
 * - kop: logo instansi (kiri) dan logo sekolah (kanan) sebagai path file
 *   atau null, baris kop instansi, nama sekolah, dan keterangan (alamat ·
 *   NPSN).
 * - kolom: per tingkat, rombel lalu "Pilihan X" kalau tingkat itu punya
 *   kelompok mapel pilihan.
 * - hari: hari yang punya pola di jadwal mingguan; baris "pemisah"
 *   (upacara, istirahat, dan sejenisnya) atau "jam" dengan satu sel per
 *   kolom. Sel berisi baris "MTK 3" (kode mapel, nomor guru) atau
 *   "PJOK 1·7" (kelompok, nomor guru); mc berarti siswa rombel itu di
 *   kelompok mapel pilihan pada jam itu.
 * - mapel: kode => nama; guru: nomor guru (ptk.kode) => nama lengkap.
 */
final readonly class IsiCetakRoster
{
    /**
     * @param  array{logo_kiri: ?string, logo_kanan: ?string, baris: list<string>, nama_sekolah: string, keterangan: string}  $kop
     * @param  list<array{tingkat: string, kolom: list<string>}>  $kolom
     * @param  list<array{nama: string, baris: list<array{jenis: string, teks?: string, jam?: string, waktu?: string, sel?: list<array{isi: list<string>, mc: bool}>}>}>  $hari
     * @param  array<string, string>  $mapel
     * @param  array<string, string>  $guru
     * @param  array{tempat: string, tanggal: string, jabatan: string, nama: string, nip: ?string}  $tandaTangan
     */
    public function __construct(
        public array $kop,
        public string $judul,
        public string $subjudul,
        public array $kolom,
        public array $hari,
        public array $mapel,
        public array $guru,
        public array $tandaTangan,
    ) {}
}
