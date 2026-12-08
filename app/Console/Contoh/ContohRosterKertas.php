<?php

namespace App\Console\Contoh;

use App\Domains\Academic\Services\IsiCetakRoster;
use App\Domains\Academic\Services\PetakRoster;

/**
 * Tiruan roster kertas sekolah Ganjil 2024/2025 sebagai isi cetak
 * (IsiCetakRoster), tanpa database: 9 rombel (X, XI, XII masing-masing
 * tiga), 6 hari dengan pola Senin, Reguler, dan Jumat, moving class XI dan
 * XII (tiga kelompok per jam) pada Rabu, Kamis, dan Sabtu, P5 hari Sabtu,
 * 25 guru bernama rekaan, dan 21 mapel dengan urutan seperti di kertas
 * (kode huruf A sampai U) ditambah P5. Petak disusun PetakRoster yang
 * sungguhan. Dipakai simas:contoh-cetak-roster dan test PdfRoster, supaya
 * tiruannya hanya satu.
 */
final readonly class ContohRosterKertas
{
    /**
     * Nama guru rekaan (bukan nama asli), panjangnya bervariasi seperti di
     * kertas, sebagian panjang dan bergelar ganda.
     */
    private const array GURU = [
        'Dra. Wa Ode Nurhayati Lasaeba, M.Pd.',
        'Hasrul, S.Pd.',
        'La Ode Muhammad Syaiful Akbar, S.Pd., Gr.',
        'Nirwana, S.Pd.',
        'Sitti Rahmawati Bakoro, S.Pd., Gr.',
        'Abdul Gafur, S.Ag.',
        'Muhammad Ilham Saputra Wonggo, S.Kom., Gr.',
        'Rasmi, S.Pd.',
        'Wa Ode Fitriani Sulaiman, S.Pd., M.Pd.',
        'Jumardin, S.Pd., Gr.',
        'Andi Nurul Fadhilah Ramadhani, S.Pd.',
        'Sahrun, S.Pd.',
        'Hj. Siti Aminah Lasalewo, S.Pd., Gr.',
        'Yusran Hamid, S.Si.',
        'Nur Aisyah, S.Pd.',
        'La Ode Abdul Rahman Kaimuddin, S.Pd., Gr.',
        'Mardiana, S.E.',
        'Ahmad Fauzan Ridwansyah Putra, S.Pd.',
        'Sumarni, S.Pd., Gr.',
        'Wa Ode Sitti Hasnawati Mbaru, S.Pd.',
        'Darwis, S.Pd.',
        'Ilyas Mustafa, S.Sos.',
        'Rosmiati Ningsih Wulandari, S.Pd., Gr.',
        'Haerul Anwar, S.Or.',
        'Fitri Handayani, S.Pd.I.',
    ];

    /**
     * Mapel pelajaran urut seperti di kertas; kode hurufnya A, B, dan
     * seterusnya.
     */
    private const array MAPEL = ['Pendidikan Agama', 'PKn', 'Bahasa Indonesia', 'Matematika', 'Bahasa Inggris', 'Matematika (Minat)', 'Fisika', 'Biologi', 'Kimia', 'Sejarah', 'Sejarah Indonesia', 'Geografi', 'Ekonomi', 'Sosiologi', 'Seni Budaya', 'Prakarya dan Kewirausahaan', 'Penjas Orkes', 'Informatika', 'Muatan Lokal', 'BP/BK', 'Perpustakaan'];

    public function __construct(private PetakRoster $petakRoster) {}

    /**
     * $ulangBaris menggandakan baris setiap hari (roster yang tidak muat
     * satu halaman); $ulangKolom menggandakan rombel setiap tingkat (roster
     * yang terlalu lebar); $jumlahGuru di atas 25 menambah guru "Nama Guru
     * Ke-N, S.Pd."; $kelompokPanjang mengganti label kelompok pertama XI
     * (JER 1 (2)); $logoKiri dan $logoKanan path file logo atau null.
     */
    public function isi(int $ulangBaris = 1, int $ulangKolom = 1, int $jumlahGuru = 25, ?string $logoKiri = null, ?string $logoKanan = null, string $kelompokPanjang = 'JER 1 (2)'): IsiCetakRoster
    {
        $mc = fn (string ...$label): array => $label;
        $xiA = $mc($kelompokPanjang, 'BIO 2 (25)', 'FIS (14)');
        $xiiA = $mc('GEO 1 (13)', 'EKO 2 (6)', 'BIO 3 (17)');
        $xiB = $mc('BIO 1 (25)', 'JER 2 (2)', 'INDO (9)');
        $xiiB = $mc('FIS 1 (14)', 'KIM (18)', 'SOS (23)');
        $xiC = $mc('EKO (23)', 'SOS (4)', 'BIO 3 (25)');
        $xiiC = $mc('EKO 1 (6)', 'PRA 2 (10)', 'FIS 2 (14)');
        $semuaMc = 'mc mc mc mc mc mc';

        $hari = [
            'Senin' => [
                ['Upacara Bendera', '07.00–08.00'],
                ['I', '08.00–08.45', 'D20 H17 C19 A25 Q1 A8 T S24 D21'],
                ['II', '08.45–09.30', 'D20 H17 C19 A25 Q1 A8 E11 T D21'],
                ['III', '09.30–10.15', 'D20 G14 C19 T J3 O7 E11 Q1 D21'],
                ['Istirahat', '10.15–10.30'],
                ['IV', '10.30–11.15', 'S22 G14 M10 B5 J3 O7 E11 Q1 C9'],
                ['V', '11.15–12.00', 'S22 D20 M10 B5 C19 Q1 S24 E11 C9'],
                ['VI', '12.00–12.45', 'M10 D20 G14 O7 C19 Q1 J3 E11 C9'],
                ['VII', '12.45–13.30', 'M10 D20 G14 O7 C19 T J3 E11 S24'],
                ['Apel Siang', '13.30–13.45'],
            ],
            'Selasa' => [
                ['Apel Pagi', '07.00–07.15'],
                ['I', '07.15–08.00', 'R18 S22 I16 Q1 O7 B5 A8 J3 E11'],
                ['II', '08.00–08.45', 'R18 S22 I16 Q1 O7 B5 A8 J3 E11'],
                ['III', '08.45–09.30', 'I16 O7 A15 C19 B5 D21 C9 A8 E11'],
                ['IV', '09.30–10.15', 'I16 O7 A15 C19 B5 D21 C9 A8 T'],
                ['Istirahat', '10.15–10.30'],
                ['V', '10.30–11.15', 'O7 I16 S22 C19 E24 D21 C9 B5 Q1'],
                ['VI', '11.15–12.00', 'O7 I16 S22 D20 E24 C19 D21 B5 Q1'],
                ['VII', '12.00–12.45', 'L13 R18 B5 D20 E24 C19 D21 O7 J3'],
                ['VIII', '12.45–13.30', 'L13 R18 B5 D20 T C19 D21 O7 J3'],
                ['Apel Siang', '13.30–13.45'],
            ],
            'Rabu' => [
                ['Apel Pagi', '07.00–07.15'],
                ['I', '07.15–08.00', "N23 C19 D20 {$semuaMc}", [1 => $xiA, 2 => $xiiA]],
                ['II', '08.00–08.45', "N23 C19 D20 {$semuaMc}", [1 => $xiA, 2 => $xiiA]],
                ['III', '08.45–09.30', "Q1 C19 D20 {$semuaMc}", [1 => $xiA, 2 => $xiiA]],
                ['IV', '09.30–10.15', "Q1 T L13 {$semuaMc}", [1 => $xiB, 2 => $xiiB]],
                ['Istirahat', '10.15–10.30'],
                ['V', '10.30–11.15', "C19 J3 L13 {$semuaMc}", [1 => $xiB, 2 => $xiiB]],
                ['VI', '11.15–12.00', "C19 J3 T {$semuaMc}", [1 => $xiB, 2 => $xiiB]],
                ['VII', '12.00–12.45', "C19 L13 R18 {$semuaMc}", [1 => $xiC, 2 => $xiiC]],
                ['VIII', '12.45–13.30', "U L13 R18 {$semuaMc}", [1 => $xiC, 2 => $xiiC]],
                ['Apel Siang', '13.30–13.45'],
            ],
            'Kamis' => [
                ['Apel Pagi', '07.00–07.15'],
                ['I', '07.15–08.00', "E11 N23 Q1 {$semuaMc}", [1 => $xiC, 2 => $xiiA]],
                ['II', '08.00–08.45', "E11 N23 Q1 {$semuaMc}", [1 => $xiC, 2 => $xiiA]],
                ['III', '08.45–09.30', "E11 A15 O7 {$semuaMc}", [1 => $xiC, 2 => $xiiA]],
                ['IV', '09.30–10.15', "T A15 O7 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['Istirahat', '10.15–10.30'],
                ['V', '10.30–11.15', "B5 U J3 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['VI', '11.15–12.00', "B5 E11 J3 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['VII', '12.00–12.45', "J3 E11 N23 {$semuaMc}", [1 => $xiB, 2 => $xiiC]],
                ['VIII', '12.45–13.30', "J3 E11 N23 {$semuaMc}", [1 => $xiB, 2 => $xiiC]],
                ['Apel Siang', '13.30–13.45'],
            ],
            'Jumat' => [
                ['Apel Pagi', '06.45–07.00'],
                ['I', '07.00–07.45', 'H17 B5 E11 J3 S15 E24 Q1 D21 A8'],
                ['II', '07.45–08.30', 'H17 B5 E11 J3 A25 E24 Q1 D21 A8'],
                ['III', '08.30–09.15', 'G14 Q1 E11 S15 A25 E24 B5 D21 O7'],
                ['Istirahat', '09.15–09.30'],
                ['IV', '09.30–10.15', 'G14 Q1 U E24 D21 S15 B5 C9 O7'],
                ['V', '10.15–11.00', 'A15 M10 H17 E24 D21 J3 O7 C9 B5'],
                ['VI', '11.00–11.45', 'A15 M10 H17 E24 D21 J3 O7 C9 B5'],
                ['Apel Siang', '11.45–12.00'],
            ],
            'Sabtu' => [
                ['Apel Pagi', '07.00–07.15'],
                ['I', '07.15–08.00', "P5 P5 P5 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['II', '08.00–08.45', "P5 P5 P5 {$semuaMc}", [1 => $xiA, 2 => $xiiB]],
                ['III', '08.45–09.30', "P5 P5 P5 {$semuaMc}", [1 => $xiB, 2 => $xiiA]],
                ['IV', '09.30–10.15', "P5 P5 P5 {$semuaMc}", [1 => $xiB, 2 => $xiiA]],
                ['Istirahat', '10.15–10.30'],
                ['V', '10.30–11.15', 'P5 P5 P5 P5 P5 P5 mc mc mc', [2 => $xiiC]],
                ['VI', '11.15–12.00', 'P5 P5 P5 P5 P5 P5 mc mc mc', [2 => $xiiC]],
                ['VII', '12.00–12.45', 'P5 P5 P5 P5 P5 P5 P5 P5 P5'],
                ['VIII', '12.45–13.30', 'P5 P5 P5 P5 P5 P5 P5 P5 P5'],
                ['Apel Siang', '13.30–13.45'],
            ],
        ];

        $tingkatKolom = [];
        $tingkat = [];

        foreach (['X', 'XI', 'XII'] as $nomor => $nama) {
            $rombel = [];

            for ($r = 0; $r < 3 * $ulangKolom; $r++) {
                $rombel[] = "{$nama}-".chr(65 + $r);
                $tingkatKolom[] = $nomor;
            }

            $tingkat[] = ['nama' => $nama, 'rombel' => $rombel];
        }

        $minggu = [];

        foreach ($hari as $namaHari => $daftarBaris) {
            $isiHari = [];

            for ($u = 0; $u < $ulangBaris; $u++) {
                foreach ($daftarBaris as $baris) {
                    if (count($baris) === 2) {
                        $isiHari[] = ['jenis' => 'pemisah', 'label' => $baris[0], 'pukul' => $baris[1]];

                        continue;
                    }

                    $token = explode(' ', $baris[2]);
                    $sel = [];

                    foreach ([0, 1, 2] as $t) {
                        for ($k = 0; $k < 3 * $ulangKolom; $k++) {
                            $satu = $token[$t * 3 + $k % 3];
                            $sel[] = match ($satu) {
                                'mc' => ['pelajaran' => [], 'kegiatan' => null, 'mc' => true],
                                'P5' => ['pelajaran' => [], 'kegiatan' => 'P5', 'mc' => false],
                                default => ['pelajaran' => [$satu], 'kegiatan' => null, 'mc' => false],
                            };
                        }
                    }

                    $isiHari[] = ['jenis' => 'jam', 'jam' => $baris[0], 'pukul' => $baris[1], 'sel' => $sel, 'kelompok' => $baris[3] ?? []];
                }
            }

            $minggu[] = ['nama' => $namaHari, 'baris' => $this->petakRoster->hari($tingkatKolom, $isiHari)];
        }

        $kodeMapel = [];

        foreach (self::MAPEL as $nomor => $nama) {
            $kodeMapel[PetakRoster::huruf($nomor + 1)] = $nama;
        }

        $kodeMapel['P5'] = 'Projek Penguatan Profil Pelajar Pancasila';
        $guru = [];

        for ($g = 1; $g <= $jumlahGuru; $g++) {
            $guru[$g] = self::GURU[$g - 1] ?? "Nama Guru Ke-{$g}, S.Pd.";
        }

        return new IsiCetakRoster(
            kop: [
                'logo_kiri' => $logoKiri,
                'logo_kanan' => $logoKanan,
                'baris' => ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'],
                'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
                'keterangan' => 'Jl. Pendidikan No. 1 · NPSN 40201234',
            ],
            judul: 'ROSTER PELAJARAN SEMESTER GANJIL TAHUN AJARAN 2024/2025',
            subjudul: 'Berlaku mulai 15 Juli 2024',
            guru: $guru,
            tandaTangan: ['tempat' => 'Lasalimu', 'tanggal' => '15 Juli 2024', 'jabatan' => 'Kepala Sekolah', 'nama' => 'Dra. Hafida, S.Pd.', 'nip' => '197001011995122001'],
            tingkat: $tingkat,
            minggu: $minggu,
            kodeMapel: $kodeMapel,
            keterangan: [
                ['jenis' => 'kelompok', 'tingkat' => 1],
                ['jenis' => 'kelompok', 'tingkat' => 2],
                ['jenis' => 'kegiatan', 'tingkat' => 0],
                ['jenis' => 'kegiatan', 'tingkat' => 1],
                ['jenis' => 'kegiatan', 'tingkat' => 2],
            ],
        );
    }
}
