<?php

namespace Database\Seeders;

use App\Domains\Perpustakaan\Enums\JenisBuku;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Ebook;
use Illuminate\Database\Seeder;

/**
 * Data rekaan (bukan data asli) untuk mencoba modul Perpustakaan di dev:
 * delapan judul dari kelima jenis buku dan tiga e-book berawalan "Contoh: ".
 * Jangan dijalankan di produksi dan tidak dipanggil scripts/perbarui.sh
 * maupun DatabaseSeeder; jalankan dengan tangan:
 *
 *     php artisan db:seed --class=PerpustakaanContohSeeder
 *
 * Aman dijalankan berulang: judul yang sudah ada tidak ditimpa, jadi
 * perubahan petugas (jumlah total, status aktif) tidak hilang. Buku dan
 * e-book hanya ditulis lewat BukuService dan EbookService di layar; seeder
 * ini langsung menulis model karena hanya mengisi data rekaan tanpa log.
 */
class PerpustakaanContohSeeder extends Seeder
{
    /**
     * @var list<array{judul: string, pengarang: ?string, penerbit: ?string, tahun_terbit: ?int, jenis: JenisBuku, jumlah_total: int}>
     */
    private const array BUKU = [
        ['judul' => 'Contoh: Matematika Paket Kelas X', 'pengarang' => 'Penulis Rekaan', 'penerbit' => 'Penerbit Rekaan', 'tahun_terbit' => 2022, 'jenis' => JenisBuku::PaketSiswa, 'jumlah_total' => 40],
        ['judul' => 'Contoh: Bahasa Indonesia Paket Kelas X', 'pengarang' => 'Penulis Rekaan', 'penerbit' => 'Penerbit Rekaan', 'tahun_terbit' => 2022, 'jenis' => JenisBuku::PaketSiswa, 'jumlah_total' => 35],
        ['judul' => 'Contoh: Fisika Paket Kelas XI', 'pengarang' => 'Penulis Rekaan', 'penerbit' => 'Penerbit Rekaan', 'tahun_terbit' => 2023, 'jenis' => JenisBuku::PaketSiswa, 'jumlah_total' => 30],
        ['judul' => 'Contoh: Buku Pegangan Guru Matematika', 'pengarang' => 'Penulis Rekaan', 'penerbit' => 'Penerbit Rekaan', 'tahun_terbit' => 2022, 'jenis' => JenisBuku::BukuGuru, 'jumlah_total' => 3],
        ['judul' => 'Contoh: Pengetahuan Umum Nusantara', 'pengarang' => null, 'penerbit' => 'Penerbit Rekaan', 'tahun_terbit' => 2019, 'jenis' => JenisBuku::Umum, 'jumlah_total' => 5],
        ['judul' => 'Contoh: Novel Perantau', 'pengarang' => 'Penulis Rekaan', 'penerbit' => null, 'tahun_terbit' => 2018, 'jenis' => JenisBuku::Fiksi, 'jumlah_total' => 4],
        ['judul' => 'Contoh: Kumpulan Cerpen Pesisir', 'pengarang' => 'Penulis Rekaan', 'penerbit' => null, 'tahun_terbit' => 2020, 'jenis' => JenisBuku::Fiksi, 'jumlah_total' => 2],
        ['judul' => 'Contoh: Kamus Besar Bahasa Indonesia', 'pengarang' => null, 'penerbit' => 'Penerbit Rekaan', 'tahun_terbit' => 2016, 'jenis' => JenisBuku::Referensi, 'jumlah_total' => 2],
    ];

    /**
     * @var array<string, string> judul => tautan
     */
    private const array EBOOK = [
        'Contoh: Matematika Dasar (tautan rekaan)' => 'https://contoh.test/ebook/matematika-dasar',
        'Contoh: Sejarah Nusantara (tautan rekaan)' => 'https://contoh.test/ebook/sejarah-nusantara',
        'Contoh: Panduan Menulis Karya Ilmiah (tautan rekaan)' => 'https://contoh.test/ebook/menulis-karya-ilmiah',
    ];

    public function run(): void
    {
        foreach (self::BUKU as $baris) {
            Buku::query()->firstOrCreate(
                ['judul' => $baris['judul']],
                [
                    'pengarang' => $baris['pengarang'],
                    'penerbit' => $baris['penerbit'],
                    'tahun_terbit' => $baris['tahun_terbit'],
                    'jenis' => $baris['jenis'],
                    'jumlah_total' => $baris['jumlah_total'],
                    'revisi_total' => 0,
                    'total_dicatat_pada' => now(),
                    'aktif' => true,
                ],
            );
        }

        foreach (self::EBOOK as $judul => $url) {
            Ebook::query()->firstOrCreate(
                ['judul' => $judul],
                ['url' => $url, 'aktif' => true],
            );
        }
    }
}
