<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\BukuService;
use App\Domains\Perpustakaan\Services\PengembalianService;
use App\Domains\Perpustakaan\Services\StokBuku;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * P-13 (kembali perorangan, baik atau rusak), P-15 (hilang, final), P-16
 * (batal kembali hanya pada hari yang sama) dan P-17 (baris tidak pernah
 * dihapus). Buku nonaktif tetap bisa dikembalikan (P-22). Hari ini
 * dibekukan pada 21 Desember 2026.
 */
class PengembalianServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');

        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        Rombel::factory()->create(['tahun_ajaran_id' => $tahunAjaran->getKey()]);

        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $this->petugas = $tendik->user;
    }

    public function test_kembali_baik_mengisi_tanggal_kondisi_dan_penutup_serta_menaikkan_stok(): void
    {
        $buku = Buku::factory()->total(10)->create();
        $pinjaman = Pinjaman::factory()->for($buku)->create();
        $this->assertSame(9, app(StokBuku::class)->tersedia($buku));

        $hasil = $this->service()->kembalikan($this->petugas, $pinjaman);

        $this->assertSame(StatusPinjaman::Kembali, $hasil->status);
        $this->assertSame('2026-12-21', $hasil->tanggal_kembali->toDateString());
        $this->assertSame(KondisiKembali::Baik, $hasil->kondisi_kembali);
        $this->assertSame($this->petugas->getKey(), $hasil->ditutup_oleh);
        $this->assertSame(10, app(StokBuku::class)->tersedia($buku));
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::PinjamanDikembalikan->value)->count());
    }

    public function test_kembali_rusak_mencatat_kondisi_rusak(): void
    {
        $pinjaman = Pinjaman::factory()->create();

        $hasil = $this->service()->kembalikan($this->petugas, $pinjaman, KondisiKembali::Rusak);

        $this->assertSame(KondisiKembali::Rusak, $hasil->kondisi_kembali);
        $this->assertSame(StatusPinjaman::Kembali, $hasil->status);
    }

    public function test_kembali_pinjaman_ptk_dan_buku_nonaktif_tetap_bisa(): void
    {
        $buku = Buku::factory()->nonaktif()->create();
        $pinjaman = Pinjaman::factory()->untukPtk()->for($buku)->create();

        $this->assertSame(StatusPinjaman::Kembali, $this->service()->kembalikan($this->petugas, $pinjaman)->status);
    }

    public function test_pinjaman_yang_bukan_dipinjam_tidak_bisa_dikembalikan_lagi(): void
    {
        $sudahKembali = Pinjaman::factory()->kembali('2026-12-20')->create();
        $hilang = Pinjaman::factory()->hilang()->create();

        foreach ([$sudahKembali, $hilang] as $pinjaman) {
            $this->assertGalat('pinjaman', fn () => $this->service()->kembalikan($this->petugas, $pinjaman));
        }

        $this->assertSame('2026-12-20', $sudahKembali->refresh()->tanggal_kembali->toDateString());
        $this->assertSame(StatusPinjaman::Hilang, $hilang->refresh()->status);
    }

    public function test_hilang_menyalin_revisi_total_buku_dan_mengurangi_tersedia(): void
    {
        $buku = Buku::factory()->total(10)->create();
        app(BukuService::class)->catatUlangTotal($this->petugas, $buku, 10);
        $buku->refresh();
        $pinjaman = Pinjaman::factory()->for($buku)->create();

        $hasil = $this->service()->nyatakanHilang($this->petugas, $pinjaman);

        $this->assertSame(StatusPinjaman::Hilang, $hasil->status);
        $this->assertSame(1, $hasil->revisi_total_saat_hilang);
        $this->assertSame('2026-12-21 08:00:00', $hasil->dinyatakan_hilang_pada->format('Y-m-d H:i:s'));
        $this->assertSame($this->petugas->getKey(), $hasil->ditutup_oleh);
        $this->assertNull($hasil->tanggal_kembali);
        $this->assertSame(9, app(StokBuku::class)->tersedia($buku));
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::PinjamanHilang->value)->count());
    }

    public function test_hilang_tidak_dipotong_lagi_sesudah_total_dicatat_ulang(): void
    {
        $buku = Buku::factory()->total(10)->create();
        $this->service()->nyatakanHilang($this->petugas, Pinjaman::factory()->for($buku)->create());
        $this->assertSame(9, app(StokBuku::class)->tersedia($buku));

        app(BukuService::class)->catatUlangTotal($this->petugas, $buku, 9);

        $this->assertSame(9, app(StokBuku::class)->tersedia($buku->refresh()));
    }

    public function test_hilang_yang_dicatat_sesudah_catat_ulang_total_memotong_lagi(): void
    {
        $buku = Buku::factory()->total(10)->create();
        app(BukuService::class)->catatUlangTotal($this->petugas, $buku, 10);
        $this->service()->nyatakanHilang($this->petugas, Pinjaman::factory()->for($buku->refresh())->create());

        $this->assertSame(9, app(StokBuku::class)->tersedia($buku));
    }

    public function test_hilang_final_tidak_bisa_diubah_lagi(): void
    {
        $hilang = Pinjaman::factory()->hilang()->create();
        $kembali = Pinjaman::factory()->kembali()->create();

        $this->assertGalat('pinjaman', fn () => $this->service()->nyatakanHilang($this->petugas, $hilang));
        $this->assertGalat('pinjaman', fn () => $this->service()->nyatakanHilang($this->petugas, $kembali));
        $this->assertGalat('pinjaman', fn () => $this->service()->batalkanPengembalian($this->petugas, $hilang));
    }

    public function test_batal_kembali_hanya_pada_hari_yang_sama(): void
    {
        $kemarin = Pinjaman::factory()->kembali('2026-12-20', KondisiKembali::Rusak)->create();
        $hariIni = Pinjaman::factory()->kembali('2026-12-21', KondisiKembali::Rusak)->create(['ditutup_oleh' => $this->petugas->getKey()]);

        $this->assertGalat('pinjaman', fn () => $this->service()->batalkanPengembalian($this->petugas, $kemarin));
        $this->assertSame(StatusPinjaman::Kembali, $kemarin->refresh()->status);

        $hasil = $this->service()->batalkanPengembalian($this->petugas, $hariIni);

        $this->assertSame(StatusPinjaman::Dipinjam, $hasil->status);
        $this->assertNull($hasil->tanggal_kembali);
        $this->assertNull($hasil->kondisi_kembali);
        $this->assertNull($hasil->ditutup_oleh);
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::PengembalianDibatalkan->value)->count());
    }

    public function test_batal_kembali_ditolak_bila_pinjaman_sudah_punya_tagihan_apa_pun_statusnya(): void
    {
        foreach ([StatusDenda::BelumDibayar, StatusDenda::Lunas, StatusDenda::Dibebaskan] as $status) {
            $pinjaman = Pinjaman::factory()->kembali('2026-12-21', KondisiKembali::Rusak)->create(['ditutup_oleh' => $this->petugas->getKey()]);
            DendaPerpustakaan::factory()->for($pinjaman)->create(['status' => $status]);

            $this->assertGalatPesan('pinjaman', 'Pengembalian ini sudah punya tagihan denda dan tidak bisa dibatalkan.', fn () => $this->service()->batalkanPengembalian($this->petugas, $pinjaman));

            $this->assertSame(StatusPinjaman::Kembali, $pinjaman->refresh()->status);
            $this->assertSame(1, DendaPerpustakaan::query()->where('pinjaman_id', $pinjaman->getKey())->count());
        }

        $this->assertSame(0, Activity::query()->where('event', AksiPerpustakaan::PengembalianDibatalkan->value)->count());
    }

    public function test_batal_kembali_tetap_boleh_bila_pinjaman_tanpa_tagihan(): void
    {
        $pinjaman = Pinjaman::factory()->kembali('2026-12-21')->create(['ditutup_oleh' => $this->petugas->getKey()]);
        DendaPerpustakaan::factory()->create();

        $hasil = $this->service()->batalkanPengembalian($this->petugas, $pinjaman);

        $this->assertSame(StatusPinjaman::Dipinjam, $hasil->status);
    }

    public function test_batal_kembali_sesudah_kembali_terlambat_yang_menagih_ditolak_dan_tagihan_utuh(): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->denda_mulai_berlaku = '2026-01-01';
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-18']);

        $this->service()->kembalikan($this->petugas, $pinjaman);
        $this->assertSame(3000, DendaPerpustakaan::query()->sole()->nominal);

        $this->assertGalat('pinjaman', fn () => $this->service()->batalkanPengembalian($this->petugas, $pinjaman));

        $this->assertSame(StatusPinjaman::Kembali, $pinjaman->refresh()->status);
        $this->assertSame(1, DendaPerpustakaan::query()->count());
    }

    public function test_batal_kembali_ditolak_bila_siswa_sudah_meminjam_judul_yang_sama_lagi_perorangan(): void
    {
        $siswa = Siswa::factory()->create();
        $buku = Buku::factory()->total(10)->create();
        $pagi = Pinjaman::factory()->for($siswa)->for($buku)->kembali('2026-12-21')->create();
        Pinjaman::factory()->for($siswa)->for($buku)->create();

        $this->assertGalatPesan('pinjaman', 'masih memegang', fn () => $this->service()->batalkanPengembalian($this->petugas, $pagi));

        $this->assertSame(StatusPinjaman::Kembali, $pagi->refresh()->status);
        $this->assertSame(0, Activity::query()->where('event', AksiPerpustakaan::PengembalianDibatalkan->value)->count());
    }

    public function test_batal_kembali_ditolak_bila_siswa_sudah_dipinjami_judul_yang_sama_lewat_pinjam_massal_baru(): void
    {
        $siswa = Siswa::factory()->create();
        $buku = Buku::factory()->total(10)->create();
        $kelompokLama = KelompokPinjaman::factory()->for($buku)->create();
        $kelompokBaru = KelompokPinjaman::factory()->for($buku)->create(['rombel_id' => $kelompokLama->rombel_id, 'tahun_ajaran_id' => $kelompokLama->tahun_ajaran_id]);
        $lama = Pinjaman::factory()->for($siswa)->for($buku)->kembali('2026-12-21')->create(['kelompok_pinjaman_id' => $kelompokLama->getKey(), 'jenis' => JenisPinjaman::SiswaMassal]);
        Pinjaman::factory()->for($siswa)->for($buku)->create(['kelompok_pinjaman_id' => $kelompokBaru->getKey(), 'jenis' => JenisPinjaman::SiswaMassal]);

        $this->assertGalatPesan('pinjaman', 'masih memegang', fn () => $this->service()->batalkanPengembalian($this->petugas, $lama));

        $this->assertSame(StatusPinjaman::Kembali, $lama->refresh()->status);
    }

    public function test_batal_kembali_ditolak_bila_ptk_sudah_meminjam_judul_yang_sama_lagi(): void
    {
        $ptk = Ptk::factory()->create();
        $buku = Buku::factory()->total(10)->create();
        $pagi = Pinjaman::factory()->untukPtk()->for($buku)->kembali('2026-12-21')->create(['ptk_id' => $ptk->getKey()]);
        Pinjaman::factory()->untukPtk()->for($buku)->create(['ptk_id' => $ptk->getKey()]);

        $this->assertGalatPesan('pinjaman', 'masih memegang', fn () => $this->service()->batalkanPengembalian($this->petugas, $pagi));
    }

    public function test_batal_kembali_tidak_terhalang_pinjaman_judul_lain_atau_orang_lain(): void
    {
        $siswa = Siswa::factory()->create();
        $buku = Buku::factory()->total(10)->create();
        $pagi = Pinjaman::factory()->for($siswa)->for($buku)->kembali('2026-12-21')->create();
        Pinjaman::factory()->for($siswa)->create();
        Pinjaman::factory()->for($buku)->create();
        Pinjaman::factory()->for($siswa)->for($buku)->hilang()->create();

        $hasil = $this->service()->batalkanPengembalian($this->petugas, $pagi);

        $this->assertSame(StatusPinjaman::Dipinjam, $hasil->status);
    }

    public function test_batal_kembali_pinjaman_yang_masih_dipinjam_ditolak(): void
    {
        $this->assertGalat('pinjaman', fn () => $this->service()->batalkanPengembalian($this->petugas, Pinjaman::factory()->create()));
    }

    public function test_baris_pinjaman_tidak_pernah_dihapus(): void
    {
        $pinjaman = Pinjaman::factory()->create();

        $this->service()->kembalikan($this->petugas, $pinjaman);
        $this->service()->batalkanPengembalian($this->petugas, $pinjaman);
        $this->service()->nyatakanHilang($this->petugas, $pinjaman);

        $this->assertSame(1, Pinjaman::query()->count());
    }

    public function test_bukan_petugas_ditolak_di_semua_aksi(): void
    {
        $dipinjam = Pinjaman::factory()->create();
        $kembali = Pinjaman::factory()->kembali('2026-12-21')->create();
        $biasa = Ptk::factory()->create()->user;
        $operator = User::factory()->create()->assignRole('operator');

        foreach ([$biasa, $operator] as $pelaku) {
            foreach ([
                fn () => $this->service()->kembalikan($pelaku, $dipinjam),
                fn () => $this->service()->nyatakanHilang($pelaku, $dipinjam),
                fn () => $this->service()->batalkanPengembalian($pelaku, $kembali),
            ] as $aksi) {
                try {
                    $aksi();
                    $this->fail('Aksi seharusnya ditolak.');
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        $this->assertSame(StatusPinjaman::Dipinjam, $dipinjam->refresh()->status);
        $this->assertSame(StatusPinjaman::Kembali, $kembali->refresh()->status);
    }

    private function service(): PengembalianService
    {
        return app(PengembalianService::class);
    }

    private function assertGalatPesan(string $kolom, string $potongan, callable $aksi): void
    {
        try {
            $aksi();
            $this->fail("Seharusnya ditolak di kolom {$kolom}.");
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($potongan, (string) ($exception->errors()[$kolom][0] ?? ''));
        }
    }

    private function assertGalat(string $kolom, callable $aksi): void
    {
        try {
            $aksi();
            $this->fail("Seharusnya ditolak di kolom {$kolom}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($kolom, $exception->errors());
        }
    }
}
