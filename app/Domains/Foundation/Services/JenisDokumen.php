<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Kontrak satu jenis dokumen resmi (roster semester, surat tindak lanjut,
 * dan seterusnya). Foundation memegang mesin status dan persetujuannya
 * (DokumenResmiService); domain pemilik jenis mengisi kontrak ini dan
 * mendaftarkannya di DaftarJenisDokumen lewat AppServiceProvider, sehingga
 * Foundation tidak bergantung pada domain lain. Kertas, orientasi, dan
 * templat ditetapkan di kode per jenis, bukan di tabel.
 *
 * Semua isi yang dikembalikan (isian, isiSaatIni) adalah pohon skalar:
 * hanya teks, bilangan bulat, ya/tidak, kosong, dan larik; tanpa float,
 * objek, dan logo, karena akan dibekukan sebagai salinan JSON kanonik.
 */
interface JenisDokumen
{
    /**
     * Kunci unik jenis, disimpan di kolom dokumen_resmi.jenis (paling
     * banyak 40 karakter), misalnya 'roster-semester'.
     */
    public function kunci(): string;

    /**
     * Nama jenis untuk layar, misalnya "Roster pelajaran semester".
     */
    public function label(): string;

    /**
     * Apakah akun ini boleh menyusun dan mengajukan dokumen untuk sumber
     * itu.
     */
    public function bolehMenyusun(User $pelaku, int $sumberId): bool;

    /**
     * Apakah akun ini boleh melihat isi dan PDF dokumen untuk sumber itu
     * (selain kepala sekolah, yang dicek DokumenResmiPolicy).
     */
    public function bolehMelihat(User $pelaku, int $sumberId): bool;

    /**
     * Memeriksa isian masukan penyusun untuk sumber itu dan mengembalikan
     * isian yang sudah dirapikan (pohon skalar) untuk disimpan.
     *
     * @param  array<string, mixed>  $isian
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validasiIsian(int $sumberId, array $isian): array;

    /**
     * Isi dokumen saat ini, dibaca dari sumbernya dan digabung dengan
     * isian: inilah yang dibekukan sebagai salinan saat disetujui. Pohon
     * skalar.
     *
     * @param  array<string, mixed>  $isian
     * @return array<string, mixed>
     *
     * @throws ValidationException bila dokumen belum bisa disusun atau tidak lagi boleh disetujui
     */
    public function isiSaatIni(int $sumberId, array $isian): array;

    /**
     * Isi file PDF dari pratinjau atau salinan (bentuk salinan: versi_salinan,
     * jenis, isi, penanda_tangan, dan disetujui_pada kalau sudah disetujui).
     * $qrPng berisi gambar QR (PNG) hanya untuk dokumen yang sudah
     * disetujui; $draf menandai pratinjau "DRAF — belum disetujui" tanpa QR.
     *
     * @param  array<string, mixed>  $salinanAtauPratinjau
     */
    public function pdf(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): string;

    /**
     * Kolom yang boleh tampil di halaman verifikasi publik, label =>
     * nilai. Tidak boleh memuat data pribadi.
     *
     * @param  array<string, mixed>  $salinan
     * @return array<string, string>
     */
    public function kolomPublik(array $salinan): array;

    /**
     * Nama file PDF, berakhiran .pdf.
     *
     * @param  array<string, mixed>  $salinan
     */
    public function namaFile(array $salinan, bool $draf): string;
}
