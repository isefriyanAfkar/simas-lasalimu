<?php

namespace App\Domains\Academic\Services;

/**
 * Isi cetak satu versi roster tanpa HTML (DokumenRoster::untuk), digambar
 * templat cetak/roster lewat PdfRoster sebagai satu tabel seminggu. Huruf
 * besar dan gaya lain diatur di templat, bukan di sini.
 *
 * - kop: logo instansi (kiri) dan logo sekolah (kanan) sebagai path file
 *   atau null, baris kop instansi, nama sekolah, dan keterangan (alamat ·
 *   NPSN).
 * - tingkat: nama tingkat ("X") dan rombelnya, urut kolom; tanpa kolom
 *   Pilihan.
 * - minggu: per hari, baris pemisah (label dan pukul) atau jam (nomor
 *   Romawi, pukul, dan petak PetakRoster). Isi pelajaran "D3" (kode huruf
 *   cetak dan nomor guru), kelompok "BIO 2 (25)" (kode mapel, nomor
 *   kelompok, dan nomor guru), Kegiatan hanya kode mapel SIMAS-nya ("P5").
 * - kodeMapel: kode cetak => nama mapel; guru: nomor guru (ptk.kode) =>
 *   nama lengkap (nomor berupa angka menjadi kunci int di PHP).
 * - keterangan: jenis petak berwarna yang ada (kelompok dan kegiatan) per
 *   nomor tingkat, untuk keterangan di bawah tabel.
 *
 * @phpstan-import-type BarisPetak from PetakRoster
 */
final readonly class IsiCetakRoster
{
    /**
     * @param  array{logo_kiri: ?string, logo_kanan: ?string, baris: list<string>, nama_sekolah: string, keterangan: string}  $kop
     * @param  array<int|string, string>  $guru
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
        public array $guru,
        public array $tandaTangan,
        public array $tingkat,
        public array $minggu,
        public array $kodeMapel,
        public array $keterangan,
    ) {}
}
