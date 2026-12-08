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
 *
 * Untuk cetak tegak (satu tabel seminggu):
 * - tingkat: nama tingkat ("X") dan rombelnya, urut kolom; tanpa kolom
 *   Pilihan.
 * - minggu: per hari, baris pemisah (label dan pukul) atau jam (nomor
 *   Romawi, pukul, dan petak PetakRoster). Isi pelajaran "D3" (kode huruf
 *   cetak dan nomor guru), kelompok "PJOK 1 (7)" (nama kelompok dan nomor
 *   guru), Kegiatan hanya kode hurufnya.
 * - kodeMapel: kode huruf cetak => nama mapel.
 * - keterangan: jenis petak berwarna yang ada (kelompok dan kegiatan) per
 *   nomor tingkat, untuk keterangan di bawah tabel.
 *
 * @phpstan-import-type BarisPetak from PetakRoster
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
     * @param  list<array{nama: string, rombel: list<string>}>  $tingkat
     * @param  list<array{nama: string, baris: list<BarisPetak>}>  $minggu
     * @param  array<string, string>  $kodeMapel
     * @param  list<array{jenis: 'kelompok'|'kegiatan', tingkat: int}>  $keterangan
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
        public array $tingkat = [],
        public array $minggu = [],
        public array $kodeMapel = [],
        public array $keterangan = [],
    ) {}
}
