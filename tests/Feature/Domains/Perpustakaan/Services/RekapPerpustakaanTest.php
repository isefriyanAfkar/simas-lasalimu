<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Kunjungan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Domains\Perpustakaan\Services\RekapPerpustakaan;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Rekap bulanan Perpustakaan. Satu data rekaan dipakai untuk November dan
 * Desember 2026 (hari ini dibekukan pada 21 Desember 2026), angka harapan
 * ditulis literal per bagian: koleksi, sirkulasi, belum kembali, denda.
 * Batas bulan inklusif: tanggal 1 dan tanggal terakhir masuk, tanggal 1
 * bulan berikutnya tidak.
 */
class RekapPerpustakaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Rombel $rombel;

    private User $pembaca;

    private Buku $alfa;

    private Buku $beta;

    private Buku $delta;

    private Siswa $s1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');
        $this->rombel = Rombel::factory()->create();
        $this->pembaca = User::factory()->operator()->create();
        $this->susunData();
    }

    public function test_koleksi_menghitung_judul_aktif_dan_eksemplar_per_jenis_tanpa_kolom_tersedia(): void
    {
        $koleksi = $this->rekap(2026, 11)['koleksi'];

        $this->assertSame(
            [
                'paket_siswa' => [1, 30],
                'buku_guru' => [1, 4],
                'umum' => [1, 10],
                'fiksi' => [0, 0],
                'referensi' => [0, 0],
            ],
            collect($koleksi['per_jenis'])->mapWithKeys(fn (array $baris): array => [$baris['jenis'] => [$baris['judul'], $baris['eksemplar']]])->all(),
        );
        $this->assertSame(3, $koleksi['total_judul']);
        $this->assertSame(44, $koleksi['total_eksemplar']);

        foreach ($koleksi['per_jenis'] as $baris) {
            $this->assertArrayNotHasKey('tersedia', $baris);
        }

        $this->assertArrayNotHasKey('total_tersedia', $koleksi);
        $this->assertArrayNotHasKey('label_tersedia', $koleksi);
    }

    public function test_bulan_berjalan_hanya_benar_untuk_bulan_ini(): void
    {
        $this->assertFalse($this->rekap(2026, 11)['bulan_berjalan']);
        $this->assertTrue($this->rekap(2026, 12)['bulan_berjalan']);
    }

    public function test_hilang_bulan_itu_menurut_tanggal_dinyatakan_hilang_dengan_batas_inklusif(): void
    {
        $this->assertSame(1, $this->rekap(2026, 11)['koleksi']['hilang_bulan_ini']);
        $this->assertSame(1, $this->rekap(2026, 12)['koleksi']['hilang_bulan_ini']);
        $this->assertSame(0, $this->rekap(2026, 10)['koleksi']['hilang_bulan_ini']);
    }

    public function test_sirkulasi_november_massal_dan_perorangan_tidak_dihitung_dua_kali(): void
    {
        $sirkulasi = $this->rekap(2026, 11)['sirkulasi'];

        $this->assertSame(5, $sirkulasi['perorangan']);
        $this->assertSame(1, $sirkulasi['massal_kelompok']);
        $this->assertSame(3, $sirkulasi['massal_eksemplar']);
        $this->assertSame(2, $sirkulasi['ptk']);
        $this->assertSame(10, $sirkulasi['total_eksemplar']);
        $this->assertSame(4, $sirkulasi['kembali']);
    }

    public function test_peminjam_berbeda_menghitung_siswa_yang_meminjam_berkali_kali_dan_massal_sekali(): void
    {
        $sirkulasi = $this->rekap(2026, 11)['sirkulasi'];

        $this->assertSame(6, $sirkulasi['peminjam_siswa']);
        $this->assertSame(1, $sirkulasi['peminjam_ptk']);
    }

    public function test_judul_terbanyak_urut_jumlah_lalu_judul_dan_maksimal_lima(): void
    {
        $this->assertSame(
            [['judul' => 'Buku Beta', 'jumlah' => 4], ['judul' => 'Buku Alfa', 'jumlah' => 3], ['judul' => 'Buku Delta', 'jumlah' => 3]],
            $this->rekap(2026, 11)['sirkulasi']['judul_terbanyak'],
        );

        foreach ([6, 5, 4, 3, 2, 1] as $urut => $jumlah) {
            $buku = Buku::factory()->create(['judul' => "Judul September {$urut}"]);
            for ($i = 0; $i < $jumlah; $i++) {
                $this->pinjaman($buku, '2026-09-15', '2026-09-22');
            }
        }

        $this->assertSame(
            [
                ['judul' => 'Judul September 0', 'jumlah' => 6],
                ['judul' => 'Judul September 1', 'jumlah' => 5],
                ['judul' => 'Judul September 2', 'jumlah' => 4],
                ['judul' => 'Judul September 3', 'jumlah' => 3],
                ['judul' => 'Judul September 4', 'jumlah' => 2],
            ],
            $this->rekap(2026, 9)['sirkulasi']['judul_terbanyak'],
        );
    }

    public function test_pinjaman_tanggal_satu_bulan_berikut_tidak_masuk_dan_tanggal_satu_dan_terakhir_masuk(): void
    {
        $desember = $this->rekap(2026, 12)['sirkulasi'];

        $this->assertSame(1, $desember['perorangan']);
        $this->assertSame(0, $desember['massal_eksemplar']);
        $this->assertSame(0, $desember['ptk']);
        $this->assertSame(1, $desember['total_eksemplar']);
        $this->assertSame(1, $desember['kembali']);
        $this->assertSame(1, $desember['peminjam_siswa']);
    }

    public function test_belum_kembali_akhir_bulan_lampau_dengan_batas_jatuh_tempo_tepat_di_tanggal_acuan(): void
    {
        $rekap = $this->rekap(2026, 11);

        $this->assertSame('2026-11-30', $rekap['tanggal_acuan']);
        $this->assertSame(6, $rekap['belum_kembali']['jumlah']);
        $this->assertSame(2, $rekap['belum_kembali']['lewat_jatuh_tempo']);
    }

    public function test_belum_kembali_bulan_berjalan_memakai_hari_ini_sebagai_acuan(): void
    {
        $rekap = $this->rekap(2026, 12);

        $this->assertSame('2026-12-21', $rekap['tanggal_acuan']);
        $this->assertSame('2026-12-31', $rekap['akhir']);
        $this->assertSame(5, $rekap['belum_kembali']['jumlah']);
        $this->assertSame(3, $rekap['belum_kembali']['lewat_jatuh_tempo']);
    }

    public function test_denda_november_ditagih_lunas_dibebaskan_dan_belum_dibayar_menurut_tanggal_acuan_masing_masing(): void
    {
        $denda = $this->rekap(2026, 11)['denda'];

        $this->assertSame(['jumlah' => 1, 'nominal' => 3000], $denda['ditagih_per_jenis'][JenisDenda::Terlambat->value]);
        $this->assertSame(['jumlah' => 1, 'nominal' => 50000], $denda['ditagih_per_jenis'][JenisDenda::Hilang->value]);
        $this->assertSame(['jumlah' => 2, 'nominal' => 30000], $denda['ditagih_per_jenis'][JenisDenda::Rusak->value]);
        $this->assertSame(['jumlah' => 4, 'nominal' => 83000], $denda['ditagih']);
        $this->assertSame(['jumlah' => 2, 'nominal' => 100000], $denda['lunas']);
        $this->assertSame(['jumlah' => 1, 'nominal' => 15000], $denda['dibebaskan']);
        $this->assertSame(['jumlah' => 2, 'nominal' => 18000], $denda['belum_dibayar']);
    }

    public function test_denda_dibuat_di_satu_bulan_dan_dilunasi_bulan_berikutnya_ditagih_sekali(): void
    {
        $desember = $this->rekap(2026, 12)['denda'];

        $this->assertSame(['jumlah' => 1, 'nominal' => 2000], $desember['ditagih_per_jenis'][JenisDenda::Terlambat->value]);
        $this->assertSame(['jumlah' => 0, 'nominal' => 0], $desember['ditagih_per_jenis'][JenisDenda::Hilang->value]);
        $this->assertSame(['jumlah' => 0, 'nominal' => 0], $desember['ditagih_per_jenis'][JenisDenda::Rusak->value]);
        $this->assertSame(['jumlah' => 1, 'nominal' => 2000], $desember['ditagih']);
        $this->assertSame(['jumlah' => 0, 'nominal' => 0], $desember['lunas']);
        $this->assertSame(['jumlah' => 1, 'nominal' => 15000], $desember['dibebaskan']);
        $this->assertSame(['jumlah' => 2, 'nominal' => 5000], $desember['belum_dibayar']);
    }

    public function test_kunjungan_menghitung_catatan_dan_orang_berbeda_tanpa_yang_dibatalkan(): void
    {
        $siswaA = Siswa::factory()->create();
        $siswaB = Siswa::factory()->create();
        $ptk = Ptk::factory()->create();
        Kunjungan::factory()->create(['siswa_id' => $siswaA->getKey(), 'rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-11-01', 'waktu' => '2026-11-01 07:00:00']);
        Kunjungan::factory()->create(['siswa_id' => $siswaA->getKey(), 'rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-11-30', 'waktu' => '2026-11-30 23:59:00']);
        Kunjungan::factory()->create(['siswa_id' => $siswaB->getKey(), 'rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-11-12', 'waktu' => '2026-11-12 09:00:00']);
        Kunjungan::factory()->untukPtk()->create(['ptk_id' => $ptk->getKey(), 'tanggal' => '2026-11-12', 'waktu' => '2026-11-12 10:00:00']);
        Kunjungan::factory()->dibatalkan()->create(['tanggal' => '2026-11-12', 'waktu' => '2026-11-12 11:00:00']);
        Kunjungan::factory()->create(['siswa_id' => $siswaB->getKey(), 'rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-12-01', 'waktu' => '2026-12-01 08:00:00']);

        $this->assertSame(['dicatat' => true, 'jumlah' => 4, 'orang' => 3], $this->rekap(2026, 11)['kunjungan']);
        $this->assertSame(['dicatat' => true, 'jumlah' => 1, 'orang' => 1], $this->rekap(2026, 12)['kunjungan']);
    }

    public function test_bulan_sebelum_kunjungan_pertama_belum_dicatat_dan_bulan_kosong_sesudahnya_nol(): void
    {
        Kunjungan::factory()->create(['rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-10-05', 'waktu' => '2026-10-05 08:00:00']);

        $sebelum = $this->rekap(2026, 9)['kunjungan'];
        $this->assertSame(['dicatat' => false, 'jumlah' => 0, 'orang' => 0], $sebelum);
        $this->assertSame(['dicatat' => true, 'jumlah' => 1, 'orang' => 1], $this->rekap(2026, 10)['kunjungan']);
        $this->assertSame(['dicatat' => true, 'jumlah' => 0, 'orang' => 0], $this->rekap(2026, 11)['kunjungan']);
    }

    public function test_satu_satunya_kunjungan_yang_dibatalkan_membuat_bulan_itu_belum_dicatat(): void
    {
        Kunjungan::factory()->dibatalkan()->create(['rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-11-10', 'waktu' => '2026-11-10 08:00:00']);

        $this->assertSame(['dicatat' => false, 'jumlah' => 0, 'orang' => 0], $this->rekap(2026, 11)['kunjungan']);
        $this->assertSame(['dicatat' => false, 'jumlah' => 0, 'orang' => 0], $this->rekap(2026, 12)['kunjungan']);
    }

    public function test_kunjungan_pertama_yang_dibatalkan_tidak_menggeser_awal_pencatatan(): void
    {
        Kunjungan::factory()->dibatalkan()->create(['rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-10-05', 'waktu' => '2026-10-05 08:00:00']);
        Kunjungan::factory()->create(['rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-11-10', 'waktu' => '2026-11-10 08:00:00']);

        $this->assertSame(['dicatat' => false, 'jumlah' => 0, 'orang' => 0], $this->rekap(2026, 10)['kunjungan']);
        $this->assertSame(['dicatat' => true, 'jumlah' => 1, 'orang' => 1], $this->rekap(2026, 11)['kunjungan']);
    }

    public function test_tanpa_satu_pun_kunjungan_semua_bulan_belum_dicatat(): void
    {
        $this->assertSame(['dicatat' => false, 'jumlah' => 0, 'orang' => 0], $this->rekap(2026, 11)['kunjungan']);
        $this->assertSame(['dicatat' => false, 'jumlah' => 0, 'orang' => 0], $this->rekap(2026, 12)['kunjungan']);
    }

    public function test_rekap_tidak_memuat_nama_siswa(): void
    {
        $this->s1->user->update(['name' => 'Rahasia Siswa Satu']);

        $this->assertStringNotContainsString('Rahasia Siswa Satu', (string) json_encode($this->rekap(2026, 11)));
    }

    public function test_bulan_sesudah_bulan_berjalan_dan_bulan_tidak_sah_ditolak(): void
    {
        foreach ([[2027, 1], [2026, 13], [2026, 0]] as [$tahun, $bulan]) {
            try {
                $this->rekap($tahun, $bulan);
                $this->fail("Bulan {$tahun}-{$bulan} seharusnya ditolak.");
            } catch (InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_hak_lihat_petugas_guru_tendik_kepala_sekolah_operator_dan_super_admin(): void
    {
        $guruPetugas = Ptk::factory()->create();
        $tendikPetugas = Ptk::factory()->tendik()->create();
        $kepala = Ptk::factory()->create();
        $this->aturPetugas([$guruPetugas, $tendikPetugas]);
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $kepala->getKey();
        $sekolah->save();

        foreach ([$guruPetugas->user, $tendikPetugas->user, $kepala->user, User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $this->assertTrue(app(PetugasPerpustakaan::class)->bolehMelihatRekap($akun));
            $this->assertSame('2026-11', app(RekapPerpustakaan::class)->bulan($akun, 2026, 11)['bulan']);
            $this->assertSame(10, app(RekapPerpustakaan::class)->bulan($akun, 2026, 11)['sirkulasi']['total_eksemplar']);
        }

        $this->assertTrue(app(PetugasPerpustakaan::class)->akunPetugasAtauKepalaSekolah($kepala->user));
        $this->assertTrue(app(PetugasPerpustakaan::class)->akunPetugasAtauKepalaSekolah($guruPetugas->user));
        $this->assertFalse(app(PetugasPerpustakaan::class)->akunPetugasAtauKepalaSekolah(User::factory()->operator()->create()));
    }

    public function test_guru_biasa_tendik_biasa_petugas_persuratan_dan_siswa_ditolak(): void
    {
        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();

        foreach ([Ptk::factory()->create()->user, Ptk::factory()->tendik()->create()->user, $petugasSurat->user, Siswa::factory()->create()->user, User::factory()->create()] as $akun) {
            $this->assertFalse(app(PetugasPerpustakaan::class)->bolehMelihatRekap($akun));

            try {
                app(RekapPerpustakaan::class)->bulan($akun, 2026, 11);
                $this->fail('Rekap seharusnya ditolak.');
            } catch (AuthorizationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rekap(int $tahun, int $bulan): array
    {
        return app(RekapPerpustakaan::class)->bulan($this->pembaca, $tahun, $bulan);
    }

    /**
     * @param  list<Ptk>  $petugas
     */
    private function aturPetugas(array $petugas): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = array_map(fn (Ptk $ptk): int => (int) $ptk->getKey(), $petugas);
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
    }

    /**
     * @param  array<string, mixed>  $atribut
     */
    private function pinjaman(Buku $buku, string $pinjam, string $jatuhTempo, ?Siswa $siswa = null, array $atribut = []): Pinjaman
    {
        return Pinjaman::factory()->create([
            'buku_id' => $buku->getKey(),
            'siswa_id' => ($siswa ?? Siswa::factory()->create())->getKey(),
            'rombel_id' => $this->rombel->getKey(),
            'tahun_ajaran_id' => $this->rombel->tahun_ajaran_id,
            'tanggal_pinjam' => $pinjam,
            'jatuh_tempo' => $jatuhTempo,
            ...$atribut,
        ]);
    }

    private function susunData(): void
    {
        $this->alfa = Buku::factory()->paketSiswa()->total(30)->create(['judul' => 'Buku Alfa']);
        $this->beta = Buku::factory()->total(10)->create(['judul' => 'Buku Beta']);
        $this->delta = Buku::factory()->bukuGuru()->total(4)->create(['judul' => 'Buku Delta']);
        Buku::factory()->nonaktif()->total(5)->create(['judul' => 'Buku Nonaktif']);
        $this->s1 = Siswa::factory()->create();

        $p1 = $this->pinjaman($this->beta, '2026-11-01', '2026-11-08', $this->s1, ['status' => 'kembali', 'tanggal_kembali' => '2026-11-05', 'kondisi_kembali' => 'baik']);
        $p2 = $this->pinjaman($this->beta, '2026-11-30', '2026-12-07', $this->s1);
        $this->pinjaman($this->alfa, '2026-12-01', '2026-12-08');
        $p4 = $this->pinjaman($this->beta, '2026-10-30', '2026-11-06', null, ['status' => 'kembali', 'tanggal_kembali' => '2026-11-10', 'kondisi_kembali' => 'baik']);
        $this->pinjaman($this->delta, '2026-11-25', '2026-11-30', null, ['status' => 'kembali', 'tanggal_kembali' => '2026-12-02', 'kondisi_kembali' => 'baik']);

        $kelompok = KelompokPinjaman::factory()->create([
            'buku_id' => $this->alfa->getKey(),
            'rombel_id' => $this->rombel->getKey(),
            'tahun_ajaran_id' => $this->rombel->tahun_ajaran_id,
            'tanggal_pinjam' => '2026-11-10',
            'jatuh_tempo' => '2026-11-10',
        ]);
        foreach ([[$this->s1, true], [null, true], [null, false]] as [$siswa, $kembali]) {
            $this->pinjaman($this->alfa, '2026-11-10', '2026-11-10', $siswa, [
                'jenis' => JenisPinjaman::SiswaMassal,
                'kelompok_pinjaman_id' => $kelompok->getKey(),
                ...($kembali ? ['status' => 'kembali', 'tanggal_kembali' => '2026-11-12', 'kondisi_kembali' => 'baik'] : []),
            ]);
        }

        $guru = Ptk::factory()->create();
        foreach (['2026-11-15', '2026-11-20'] as $tanggal) {
            Pinjaman::factory()->untukPtk()->create([
                'buku_id' => $this->delta->getKey(),
                'ptk_id' => $guru->getKey(),
                'tahun_ajaran_id' => $this->rombel->tahun_ajaran_id,
                'tanggal_pinjam' => $tanggal,
                'jatuh_tempo' => '2027-06-26',
            ]);
        }

        $this->pinjaman($this->beta, '2026-11-02', '2026-11-09', null, ['status' => 'hilang', 'dinyatakan_hilang_pada' => '2026-11-20 10:00:00', 'revisi_total_saat_hilang' => 0]);
        $this->pinjaman($this->beta, '2026-11-03', '2026-11-10', null, ['status' => 'hilang', 'dinyatakan_hilang_pada' => '2026-12-01 00:00:00', 'revisi_total_saat_hilang' => 0]);

        $this->denda($p1, JenisDenda::Terlambat, 3000, '2026-11-05 09:00:00');
        $this->denda($p2, JenisDenda::Hilang, 50000, '2026-11-20 09:00:00', StatusDenda::Lunas, '2026-11-25 10:00:00');
        $this->denda($p1, JenisDenda::Rusak, 15000, '2026-11-30 23:30:00', StatusDenda::Dibebaskan, '2026-12-01 00:10:00');
        $this->denda($p4, JenisDenda::Hilang, 50000, '2026-10-31 23:59:59', StatusDenda::Lunas, '2026-11-01 00:00:00');
        $this->denda($p4, JenisDenda::Terlambat, 2000, '2026-12-01 00:00:00');
        $this->denda($p2, JenisDenda::Rusak, 15000, '2026-11-12 09:00:00', StatusDenda::Dibebaskan, '2026-11-15 09:00:00');
    }

    private function denda(Pinjaman $pinjaman, JenisDenda $jenis, int $nominal, string $dibuat, StatusDenda $status = StatusDenda::BelumDibayar, ?string $selesai = null): DendaPerpustakaan
    {
        return DendaPerpustakaan::factory()->create([
            'pinjaman_id' => $pinjaman->getKey(),
            'jenis' => $jenis,
            'nominal' => $nominal,
            'status' => $status,
            'alasan_dibebaskan' => $status === StatusDenda::Dibebaskan ? 'Keringanan' : null,
            'diselesaikan_pada' => $selesai,
            'created_at' => $dibuat,
        ]);
    }
}
