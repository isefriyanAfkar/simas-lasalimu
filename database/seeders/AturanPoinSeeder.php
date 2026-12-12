<?php

namespace Database\Seeders;

use App\Domains\Kesiswaan\Enums\BabPoin;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\KategoriPoin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Data acuan tata tertib poin SMAN 1 Lasalimu: 43 butir pelanggaran di 10
 * sub-bab (Bab I Ketertiban, II Kerajinan, III Kerapian), 8 butir prestasi,
 * dan satu butir saldo awal untuk memindahkan poin dari aplikasi lama.
 * Teks uraian disalin persis dari tata tertib, termasuk ejaannya.
 *
 * Aman dijalankan berulang: kategori dicocokkan lewat (jenis, bab, kode) dan
 * butir lewat kode; yang sudah ada tidak ditimpa, jadi bobot yang diubah
 * operator tidak hilang. Hanya butir dan kategori yang belum ada yang dibuat.
 */
class AturanPoinSeeder extends Seeder
{
    /**
     * Sub-bab pelanggaran. Tiap butir: [uraian, poin, pemicu otomatis]. Kode
     * butir adalah bab, kode sub-bab, dan nomor urut, misalnya "I.A.1".
     *
     * @var list<array{bab: BabPoin, kode: string, nama: string, rahasia: bool, aturan: list<array{string, int, 2?: PemicuPoin}>}>
     */
    private const array PELANGGARAN = [
        [
            'bab' => BabPoin::Ketertiban, 'kode' => 'A', 'nama' => 'KEPRIBADIAN', 'rahasia' => false,
            'aturan' => [
                ['Membuat keributan/kegaduhan dalam kelas pada saat berlangsungnya pelajaran', 10],
                ['Mengotori (mencorat-coret) dinding, meja, dan peralatan milik sekolah lainnya', 10],
                ['Merusak, mencuri barang milik sekolah/guru/karyawan/teman', 20],
                ['Makan dan minum dalam kelas saat berlangsung proses belajar', 5],
                ['Membuang sampah tidak pada tempatnya', 5],
                ['Bertengkar dengan teman sehingga mengganggu kenyamanan kelas', 10],
                ['Meminta uang, barang atau yang lainnya disertai pemaksaan atau ancaman', 15],
                ['Menutup-nutupi kesalahan/pelanggaran orang lain', 5],
            ],
        ],
        [
            'bab' => BabPoin::Ketertiban, 'kode' => 'B', 'nama' => 'ROKOK. MINUMAN KERAS DAN NARKOBA', 'rahasia' => true,
            'aturan' => [
                ['Membawa, menghisap rokok', 20],
                ['Membawa minum minuman keras', 50],
                ['Menjual, mengedarkan dan memakai narkoba', 100],
            ],
        ],
        [
            'bab' => BabPoin::Ketertiban, 'kode' => 'C', 'nama' => 'MAJALAH, GAMBAR DAN VIDEO PORNO', 'rahasia' => true,
            'aturan' => [
                ['Membawa, menyimpan buku, majalah, vcd, dvd, video, lukisan atau gambar porno (handphone)', 50],
                ['Memperjualbelikan, mengedarkan buku, majalah, vcd, dvd, video, lukisan atau gambar porno', 50],
            ],
        ],
        [
            'bab' => BabPoin::Ketertiban, 'kode' => 'D', 'nama' => 'SENJATA TAJAM DAN PERKELAHIAN', 'rahasia' => false,
            'aturan' => [
                ['Perkelahian dengan pihak luar lingkungan sekolah', 75],
                ['Perkelahian antara siswa', 75],
                ['Membawa senjata tajam tanpa ijin', 75],
            ],
        ],
        [
            'bab' => BabPoin::Ketertiban, 'kode' => 'E', 'nama' => 'PELANGGARAN TERHADAP KEPALA SEKOLAH, GURU DAN KARYAWAN', 'rahasia' => true,
            'aturan' => [
                ['Disertai ancaman, penghinaan, pelecehan secara verbal', 75],
                ['Disertai pemukulan', 100],
            ],
        ],
        [
            'bab' => BabPoin::Ketertiban, 'kode' => 'F', 'nama' => 'TINDAKAN ASUSILA', 'rahasia' => true,
            'aturan' => [
                ['Bercumbu/bermesraan di lingkungan sekolah', 75],
                ['Berhubungan intim di lingkungan sekolah', 100],
                ['Memperlihatkan anggota tubuh yang terlarang dengan sengaja', 75],
                ['Kawin/menikah/hamil', 100],
            ],
        ],
        [
            'bab' => BabPoin::Kerajinan, 'kode' => 'A', 'nama' => 'KETERLAMBATAN', 'rahasia' => false,
            'aturan' => [
                ['Terlambat masuk sekolah', 2, PemicuPoin::Terlambat],
                ['Terlambat masuk setelah ijin keluar dengan alasan dibuat-buat ketika kegiatan belajar', 2],
            ],
        ],
        [
            'bab' => BabPoin::Kerajinan, 'kode' => 'B', 'nama' => 'KEHADIRAN', 'rahasia' => false,
            'aturan' => [
                ['Alpa/Tidak Hadir Tanpa Keterangan', 5, PemicuPoin::Alpa],
                ['Tidak mengikuti Upacara Hari Besar Nasional', 5],
                ['Tidak mengikuti Upacara Bendera Hari Senin', 2],
                ['Tidak mengikuti kegiatan belajar (membolos)', 5, PemicuPoin::Bolos],
                ['Tidak hadir dengan membuat keterangan palsu', 5],
                ['Keluar kelas saat kegiatan belajar mengajar tanpa ijin', 3],
                ['Meninggalkan lingkungan sekolah tanpa izin piket', 5],
                ['Masuk Keluar Sekolah tidak melalui pintu resmi (lompat pagar)', 5],
            ],
        ],
        [
            'bab' => BabPoin::Kerapian, 'kode' => 'A', 'nama' => 'PAKAIAN', 'rahasia' => false,
            'aturan' => [
                ['Memakai seragam tidak rapi/tidak dimasukkan', 2],
                ['Pakaian seragam tidak sesuai ketentuan hari yang ditentukan', 3],
                ['Tidak menggunakan atribut', 3],
                ['Tidak menggunakan sepatu hitam dan Kaos kaki putih pada hari senin sampai dengan hari kamis', 2],
                ['Menggunakan sabuk (tali pinggang) berbentuk berlebihan/sabuk tidak berwarna hitam', 2],
                ['Tidak memakai topi, dasi, atribut (bet) sekolah lengkap pada saat upacara bendera', 2],
                ['Memakai asesoris (gelang, kalung) berlebihan', 2],
                ['Tidak mengenakan pakaian olah raga pada saat pelajaran olah raga', 2],
            ],
        ],
        [
            'bab' => BabPoin::Kerapian, 'kode' => 'B', 'nama' => 'RAMBUT', 'rahasia' => false,
            'aturan' => [
                ['Panjang melebihi batas ketentuan bagi siswa putra', 3],
                ['Dicukur pendek tidak rapih', 3],
                ['Di cat warna-warni', 3],
            ],
        ],
    ];

    /**
     * Butir prestasi, berurutan: kode "P.1" sampai "P.8".
     *
     * @var list<array{string, int}>
     */
    private const array PRESTASI = [
        ['Mampu menghafal 3 surah pendek', 5],
        ['Membersihkan WC', 2],
        ['Menemukan barang yang hilang', 2],
        ['Mengikuti kegiatan Porseni antar sekolah', 5],
        ['Mengikuti kejuaraan tingkat Kabupaten Buton', 10],
        ['Mengikuti kejuaraan/lomba tingkat Provinsi Sulawesi Tenggara', 15],
        ['Mengikuti lomba/pertandingan tingkat nasional', 20],
        ['Mengikuti upacara hari besar nasional tingkat kecamatan', 5],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $urutan = 0;

            foreach (self::PELANGGARAN as $sub) {
                $kategori = $this->kategori(JenisPoin::Pelanggaran, $sub['bab'], $sub['kode'], $sub['nama'], $sub['rahasia'], ++$urutan);

                foreach ($sub['aturan'] as $nomor => $butir) {
                    $this->aturan($kategori, "{$sub['bab']->value}.{$sub['kode']}.".($nomor + 1), $butir[0], $butir[1], $butir[2] ?? null, $nomor + 1);
                }
            }

            $prestasi = $this->kategori(JenisPoin::Prestasi, null, KategoriPoin::KODE_PRESTASI, 'Prestasi', false, ++$urutan);

            foreach (self::PRESTASI as $nomor => $butir) {
                $this->aturan($prestasi, 'P.'.($nomor + 1), $butir[0], $butir[1], null, $nomor + 1);
            }

            $saldoAwal = $this->kategori(JenisPoin::Pelanggaran, null, KategoriPoin::KODE_SALDO_AWAL, 'Saldo awal', false, ++$urutan);
            $this->aturan($saldoAwal, AturanPoin::KODE_SALDO_AWAL, 'Saldo awal poin dari aplikasi lama', 0, null, 1);
        });
    }

    private function kategori(JenisPoin $jenis, ?BabPoin $bab, string $kode, string $nama, bool $rahasia, int $urutan): KategoriPoin
    {
        return KategoriPoin::query()->firstOrCreate(
            ['jenis' => $jenis->value, 'bab' => $bab->value ?? '', 'kode' => $kode],
            ['nama' => $nama, 'rahasia' => $rahasia, 'urutan' => $urutan],
        );
    }

    private function aturan(KategoriPoin $kategori, string $kode, string $uraian, int $poin, ?PemicuPoin $pemicu, int $urutan): AturanPoin
    {
        return AturanPoin::query()->firstOrCreate(
            ['kode' => $kode],
            ['kategori_poin_id' => $kategori->getKey(), 'uraian' => $uraian, 'poin' => $poin, 'pemicu_otomatis' => $pemicu, 'urutan' => $urutan],
        );
    }
}
