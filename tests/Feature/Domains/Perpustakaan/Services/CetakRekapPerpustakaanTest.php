<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\Kunjungan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\CetakRekapPerpustakaan;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Cetakan PDF rekap bulanan Perpustakaan: HTML (isi dan tanda tangan) dan
 * PDF (satu halaman A4). Angkanya dibaca dari RekapPerpustakaan dan diuji
 * di RekapPerpustakaanTest; di sini diuji bahwa cetakan memuat angka itu
 * apa adanya, tanpa nama siswa, tanpa QR, dengan blok tanda tangan basah.
 * Hari ini dibekukan pada 21 Desember 2026.
 */
class CetakRekapPerpustakaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $kepala;

    private Ptk $petugas;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->travelTo('2026-12-21 08:00:00');

        $this->kepala = Ptk::factory()->create(['nip' => '196501011990031001']);
        $this->petugas = Ptk::factory()->create(['nip' => '198001012005011002']);
        $this->operator = User::factory()->operator()->create();

        $perpustakaan = app(PengaturanPerpustakaan::class);
        $perpustakaan->petugas_ptk_ids = [(int) $this->petugas->getKey()];
        $perpustakaan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $this->kepala->getKey();
        $sekolah->nama_sekolah = 'SMA Negeri 1 Lasalimu';
        $sekolah->tempat_tanda_tangan = 'Lasalimu';
        $sekolah->kop_instansi = ['PEMERINTAH PROVINSI SULAWESI TENGGARA'];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->susunData();
    }

    public function test_html_memuat_angka_literal_dari_data_rekaan_per_bagian(): void
    {
        $teks = $this->teks($this->html($this->operator, 2026, 11));

        $this->assertStringContainsString('Perorangan siswa 7', $teks);
        $this->assertStringContainsString('Massal per rombel (0 kelompok) 0', $teks);
        $this->assertStringContainsString('PTK 2', $teks);
        $this->assertStringContainsString('Jumlah dipinjam 9', $teks);
        $this->assertStringContainsString('Siswa peminjam (perorangan dan massal, tiap siswa sekali) 6', $teks);
        $this->assertStringContainsString('PTK peminjam (tiap PTK sekali) 1', $teks);
        $this->assertStringContainsString('Buku Beta 4 Buku Delta 2 Buku Alfa 1 Buku Epsilon 1 Buku Gamma 1', $teks);
        $this->assertStringContainsString('Umum 3 20 Fiksi', $teks);
        $this->assertStringContainsString('Jumlah 5 54 Judul aktif dan eksemplar adalah keadaan saat ini', $teks);
        $this->assertStringContainsString('Eksemplar belum kembali 9', $teks);
        $this->assertStringContainsString('Di antaranya lewat jatuh tempo 0', $teks);
        $this->assertStringContainsString('Ditagih bulan ini: '.JenisDenda::Terlambat->label().' 1 Rp3.000', $teks);
        $this->assertStringContainsString('Ditagih bulan ini: '.JenisDenda::Hilang->label().' 1 Rp50.000', $teks);
        $this->assertStringContainsString('Ditagih bulan ini (jumlah) 2 Rp53.000', $teks);
        $this->assertStringContainsString('Lunas bulan ini 1 Rp50.000', $teks);
        $this->assertStringContainsString('Dibebaskan bulan ini 0 Rp0', $teks);
        $this->assertStringContainsString('Belum dibayar pada 30 November 2026 1 Rp3.000', $teks);
        $this->assertStringContainsString('Rekap Perpustakaan Bulan November 2026', $teks);
    }

    public function test_html_memuat_kunjungan_dan_menulis_belum_dicatat_untuk_bulan_sebelum_kunjungan_pertama(): void
    {
        $november = $this->teks($this->html($this->operator, 2026, 11));
        $oktober = $this->teks($this->html($this->operator, 2026, 10));

        $this->assertStringContainsString('Kunjungan perpustakaan', $november);
        $this->assertStringContainsString('Jumlah kunjungan 3', $november);
        $this->assertStringContainsString('Orang berbeda (siswa dan guru atau staf, tiap orang sekali) 2', $november);
        $this->assertStringContainsString('Jumlah kunjungan Belum dicatat', $oktober);
        $this->assertStringContainsString('tiap orang sekali) Belum dicatat', $oktober);
        $this->assertStringNotContainsString('Jumlah kunjungan 0', $oktober);
    }

    public function test_koleksi_tanpa_kolom_dan_label_tersedia_di_bulan_lampau_maupun_berjalan(): void
    {
        foreach ([[2026, 11], [2026, 12]] as [$tahun, $bulan]) {
            $teks = $this->teks($this->html($this->operator, $tahun, $bulan));

            $this->assertStringContainsString('Koleksi', $teks);
            $this->assertStringContainsString('Judul aktif', $teks);
            $this->assertStringNotContainsString('Tersedia', $teks);
            $this->assertStringNotContainsString('bukan akhir bulan', $teks);
        }
    }

    public function test_html_tanpa_nama_siswa_dan_tanpa_qr_atau_gambar(): void
    {
        $html = $this->html($this->operator, 2026, 11);

        $this->assertStringNotContainsString('Nama Siswa Rahasia', $html);
        $this->assertStringNotContainsString('data-penanda="qr"', $html);
        $this->assertStringNotContainsString('Pindai untuk memeriksa', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('data:image', $html);
    }

    public function test_html_memuat_kop_dan_blok_tanda_tangan_basah_dua_kolom(): void
    {
        $html = $this->html($this->operator, 2026, 11);
        $teks = $this->teks($html);

        $this->assertStringContainsString('PEMERINTAH PROVINSI SULAWESI TENGGARA', $html);
        $this->assertStringContainsString('SMA Negeri 1 Lasalimu', $teks);
        $this->assertStringContainsString('Mengetahui,', $teks);
        $this->assertStringContainsString('Kepala Sekolah', $teks);
        $this->assertStringContainsString('Petugas Perpustakaan', $teks);
        $this->assertStringContainsString($this->kepala->nama_lengkap, $teks);
        $this->assertStringContainsString('NIP. 196501011990031001', $teks);
        $this->assertStringContainsString('Lasalimu, 21 Desember 2026', $teks);
        $this->assertSame(2, preg_match_all('/<td class="kolom-tanda-tangan">/', $html));
    }

    public function test_petugas_yang_mencetak_dicantumkan_dan_selain_petugas_dikosongkan_untuk_diisi_tangan(): void
    {
        $olehPetugas = $this->teks($this->html($this->petugas->user, 2026, 11));
        $this->assertStringContainsString($this->petugas->nama_lengkap, $olehPetugas);
        $this->assertStringContainsString('NIP. 198001012005011002', $olehPetugas);

        $olehOperator = $this->teks($this->html($this->operator, 2026, 11));
        $this->assertStringNotContainsString($this->petugas->nama_lengkap, $olehOperator);
        $this->assertStringNotContainsString('198001012005011002', $olehOperator);
        $this->assertStringContainsString('NIP. ......', $olehOperator);

        $olehKepala = $this->teks($this->html($this->kepala->user, 2026, 11));
        $this->assertStringNotContainsString($this->petugas->nama_lengkap, $olehKepala);
    }

    public function test_kepala_sekolah_belum_diatur_menyisakan_baris_kosong_tanpa_galat(): void
    {
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = null;
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $teks = $this->teks($this->html($this->operator, 2026, 11));

        $this->assertStringContainsString('Mengetahui,', $teks);
        $this->assertStringNotContainsString($this->kepala->nama_lengkap, $teks);
    }

    public function test_pdf_adalah_satu_halaman_a4_untuk_data_biasa(): void
    {
        $pdf = app(CetakRekapPerpustakaan::class)->pdfDari($this->operator, 2026, 11);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdf));
        $this->assertStringContainsString('595.28', $pdf);
    }

    public function test_pdf_bulan_berjalan_juga_satu_halaman(): void
    {
        $pdf = app(CetakRekapPerpustakaan::class)->pdfDari($this->petugas->user, 2026, 12);

        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdf));
    }

    public function test_nama_file_memuat_tahun_dan_bulan(): void
    {
        $this->assertSame('rekap-perpustakaan-2026-11.pdf', app(CetakRekapPerpustakaan::class)->namaFile(2026, 11));
        $this->assertSame('rekap-perpustakaan-2026-01.pdf', app(CetakRekapPerpustakaan::class)->namaFile(2026, 1));
    }

    public function test_yang_tidak_berhak_ditolak_sebelum_apa_pun_digambar(): void
    {
        $akunDitolak = [Ptk::factory()->create()->user, Ptk::factory()->tendik()->create()->user, Siswa::factory()->create()->user];

        foreach ($akunDitolak as $akun) {
            try {
                $this->html($akun, 2026, 11);
                $this->fail('Cetakan seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_bulan_masa_depan_dan_bulan_tidak_sah_ditolak(): void
    {
        foreach ([[2027, 1], [2026, 13], [2026, 0]] as [$tahun, $bulan]) {
            try {
                $this->html($this->operator, $tahun, $bulan);
                $this->fail("Bulan {$tahun}-{$bulan} seharusnya ditolak.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function html(User $pelaku, int $tahun, int $bulan): string
    {
        return app(CetakRekapPerpustakaan::class)->htmlDari($pelaku, $tahun, $bulan);
    }

    private function teks(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('>', '> ', $html)), ENT_QUOTES)));
    }

    private function susunData(): void
    {
        $rombel = Rombel::factory()->create();
        Buku::factory()->paketSiswa()->total(30)->create(['judul' => 'Buku Alfa']);
        $beta = Buku::factory()->total(10)->create(['judul' => 'Buku Beta']);
        $delta = Buku::factory()->bukuGuru()->total(4)->create(['judul' => 'Buku Delta']);
        $s1 = Siswa::factory()->create();
        $s1->user->update(['name' => 'Nama Siswa Rahasia']);

        $pinjamBeta = [];
        foreach ([$s1, $s1, null, null] as $urut => $siswa) {
            $pinjamBeta[] = Pinjaman::factory()->create([
                'buku_id' => $beta->getKey(),
                'siswa_id' => ($siswa ?? Siswa::factory()->create())->getKey(),
                'rombel_id' => $rombel->getKey(),
                'tahun_ajaran_id' => $rombel->tahun_ajaran_id,
                'tanggal_pinjam' => '2026-11-0'.($urut + 1),
                'jatuh_tempo' => '2026-12-31',
            ]);
        }

        $guru = Ptk::factory()->create();
        foreach (['2026-11-15', '2026-11-20'] as $tanggal) {
            Pinjaman::factory()->untukPtk()->create([
                'buku_id' => $delta->getKey(),
                'ptk_id' => $guru->getKey(),
                'tahun_ajaran_id' => $rombel->tahun_ajaran_id,
                'tanggal_pinjam' => $tanggal,
                'jatuh_tempo' => '2027-06-26',
            ]);
        }

        foreach (['Buku Alfa' => null, 'Buku Gamma' => 5, 'Buku Epsilon' => 5] as $judul => $total) {
            $buku = $total === null ? Buku::query()->where('judul', $judul)->firstOrFail() : Buku::factory()->total($total)->create(['judul' => $judul]);
            Pinjaman::factory()->create([
                'buku_id' => $buku->getKey(),
                'siswa_id' => Siswa::factory()->create()->getKey(),
                'rombel_id' => $rombel->getKey(),
                'tahun_ajaran_id' => $rombel->tahun_ajaran_id,
                'tanggal_pinjam' => '2026-11-10',
                'jatuh_tempo' => '2026-12-31',
            ]);
        }

        foreach (['2026-11-03', '2026-11-17'] as $tanggal) {
            Kunjungan::factory()->create(['siswa_id' => $s1->getKey(), 'rombel_id' => $rombel->getKey(), 'tanggal' => $tanggal, 'waktu' => $tanggal.' 08:00:00']);
        }
        Kunjungan::factory()->untukPtk()->create(['ptk_id' => $guru->getKey(), 'tanggal' => '2026-11-17', 'waktu' => '2026-11-17 09:00:00']);

        $this->denda($pinjamBeta[0], JenisDenda::Terlambat, 3000, '2026-11-05 09:00:00', StatusDenda::BelumDibayar, null);
        $this->denda($pinjamBeta[1], JenisDenda::Hilang, 50000, '2026-11-20 09:00:00', StatusDenda::Lunas, '2026-11-25 10:00:00');
    }

    private function denda(Pinjaman $pinjaman, JenisDenda $jenis, int $nominal, string $dibuat, StatusDenda $status, ?string $selesai): void
    {
        DendaPerpustakaan::factory()->create([
            'pinjaman_id' => $pinjaman->getKey(),
            'jenis' => $jenis,
            'nominal' => $nominal,
            'status' => $status,
            'diselesaikan_pada' => $selesai,
            'created_at' => $dibuat,
        ]);
    }
}
