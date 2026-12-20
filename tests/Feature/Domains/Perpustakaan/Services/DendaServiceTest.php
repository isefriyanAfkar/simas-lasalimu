<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\PengembalianService;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Tagihan denda otomatis (P-40 sampai P-42, P-44) lewat PengembalianService:
 * terlambat hanya pinjaman perorangan siswa, dihitung per hari kalender dari
 * max(jatuh_tempo + 1, denda_mulai_berlaku) sampai tanggal kembali inklusif,
 * dibatasi nominal hilang; hilang dan rusak untuk semua jenis pinjaman.
 * Nominal dan jumlah hari disalin saat tagihan dibuat. Nominal 0 tidak
 * ditagih. Hari ini dibekukan pada 21 Desember 2026.
 */
class DendaServiceTest extends TestCase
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
        $this->atur(['petugas_ptk_ids' => [(int) $tendik->getKey()], 'denda_mulai_berlaku' => '2026-01-01']);
        $this->petugas = $tendik->user;
    }

    public function test_hari_ke_nol_kembali_tepat_di_jatuh_tempo_tanpa_tagihan(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-21']);

        $this->kembalikan($pinjaman);

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_kembali_sebelum_jatuh_tempo_tanpa_tagihan(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-25']);

        $this->kembalikan($pinjaman);

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_hari_ke_satu_terlambat_satu_hari_seribu_rupiah(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-20']);

        $this->kembalikan($pinjaman);

        $denda = DendaPerpustakaan::query()->sole();
        $this->assertSame($pinjaman->getKey(), $denda->pinjaman_id);
        $this->assertSame(JenisDenda::Terlambat, $denda->jenis);
        $this->assertSame(1, $denda->jumlah_hari);
        $this->assertSame(1000, $denda->nominal);
        $this->assertSame(StatusDenda::BelumDibayar, $denda->status);
        $this->assertSame($this->petugas->getKey(), $denda->dibuat_oleh);
        $this->assertNull($denda->diselesaikan_pada);
    }

    public function test_terlambat_tujuh_hari_tujuh_ribu_rupiah(): void
    {
        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-14']));

        $denda = DendaPerpustakaan::query()->sole();
        $this->assertSame(7, $denda->jumlah_hari);
        $this->assertSame(7000, $denda->nominal);
    }

    public function test_tepat_di_batas_atas_lima_puluh_hari_lima_puluh_ribu(): void
    {
        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-11-01']));

        $denda = DendaPerpustakaan::query()->sole();
        $this->assertSame(50, $denda->jumlah_hari);
        $this->assertSame(50000, $denda->nominal);
    }

    public function test_di_atas_batas_atas_dipotong_nominal_hilang_tetapi_hari_tetap_apa_adanya(): void
    {
        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-10-22']));

        $denda = DendaPerpustakaan::query()->sole();
        $this->assertSame(60, $denda->jumlah_hari);
        $this->assertSame(50000, $denda->nominal);
    }

    public function test_batas_atas_mengikuti_nominal_hilang_yang_berlaku(): void
    {
        $this->atur(['denda_hilang' => 20000]);

        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-11-21']));

        $this->assertSame(20000, DendaPerpustakaan::query()->sole()->nominal);
    }

    public function test_tanpa_denda_mulai_berlaku_tidak_ada_tagihan_terlambat(): void
    {
        $this->atur(['denda_mulai_berlaku' => null]);

        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-14']));

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_denda_mulai_berlaku_di_tengah_rentang_menghitung_hari_dari_tanggal_itu(): void
    {
        $this->atur(['denda_mulai_berlaku' => '2026-12-18']);

        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-14']));

        $denda = DendaPerpustakaan::query()->sole();
        $this->assertSame(4, $denda->jumlah_hari);
        $this->assertSame(4000, $denda->nominal);
    }

    public function test_denda_mulai_berlaku_hari_ini_dan_terlambat_lama_hanya_satu_hari(): void
    {
        $this->atur(['denda_mulai_berlaku' => '2026-12-21']);

        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']));

        $this->assertSame(1, DendaPerpustakaan::query()->sole()->jumlah_hari);
    }

    public function test_denda_mulai_berlaku_sesudah_tanggal_kembali_tanpa_tagihan(): void
    {
        $this->atur(['denda_mulai_berlaku' => '2026-12-22']);

        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-14']));

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_pinjaman_massal_terlambat_tanpa_tagihan_terlambat_baik_perorangan_maupun_kelompok(): void
    {
        $kelompok = KelompokPinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);
        $massal = Pinjaman::factory()->for($kelompok->buku)->create([
            'jenis' => JenisPinjaman::SiswaMassal,
            'kelompok_pinjaman_id' => $kelompok->getKey(),
            'rombel_id' => $kelompok->rombel_id,
            'tahun_ajaran_id' => $kelompok->tahun_ajaran_id,
            'jatuh_tempo' => '2026-12-01',
        ]);

        $this->kembalikan($massal);

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_kembali_massal_terlambat_tanpa_tagihan(): void
    {
        $kelompok = KelompokPinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);
        Pinjaman::factory()->for($kelompok->buku)->count(2)->create([
            'jenis' => JenisPinjaman::SiswaMassal,
            'kelompok_pinjaman_id' => $kelompok->getKey(),
            'rombel_id' => $kelompok->rombel_id,
            'tahun_ajaran_id' => $kelompok->tahun_ajaran_id,
            'jatuh_tempo' => '2026-12-01',
        ]);

        $this->assertSame(2, app(PengembalianService::class)->kembalikanKelompok($this->petugas, $kelompok));

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_pinjaman_ptk_terlambat_tanpa_tagihan(): void
    {
        $this->kembalikan(Pinjaman::factory()->untukPtk()->create(['jatuh_tempo' => '2026-12-01']));

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_rusak_perorangan_tepat_waktu_hanya_tagihan_rusak(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-21']);

        $this->kembalikan($pinjaman, KondisiKembali::Rusak);

        $denda = DendaPerpustakaan::query()->sole();
        $this->assertSame(JenisDenda::Rusak, $denda->jenis);
        $this->assertNull($denda->jumlah_hari);
        $this->assertSame(15000, $denda->nominal);
    }

    public function test_rusak_massal_dan_ptk_mendapat_tagihan_rusak_tanpa_terlambat(): void
    {
        $kelompok = KelompokPinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);
        $massal = Pinjaman::factory()->for($kelompok->buku)->create([
            'jenis' => JenisPinjaman::SiswaMassal,
            'kelompok_pinjaman_id' => $kelompok->getKey(),
            'rombel_id' => $kelompok->rombel_id,
            'tahun_ajaran_id' => $kelompok->tahun_ajaran_id,
            'jatuh_tempo' => '2026-12-01',
        ]);
        $ptk = Pinjaman::factory()->untukPtk()->create(['jatuh_tempo' => '2026-12-01']);

        $this->kembalikan($massal, KondisiKembali::Rusak);
        $this->kembalikan($ptk, KondisiKembali::Rusak);

        $this->assertSame(2, DendaPerpustakaan::query()->where('jenis', JenisDenda::Rusak->value)->where('nominal', 15000)->count());
        $this->assertSame(2, DendaPerpustakaan::query()->count());
    }

    public function test_rusak_dan_terlambat_perorangan_menghasilkan_dua_tagihan(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-18']);

        $this->kembalikan($pinjaman, KondisiKembali::Rusak);

        $this->assertSame(2, DendaPerpustakaan::query()->count());
        $this->assertSame(3000, DendaPerpustakaan::query()->where('jenis', JenisDenda::Terlambat->value)->sole()->nominal);
        $this->assertSame(15000, DendaPerpustakaan::query()->where('jenis', JenisDenda::Rusak->value)->sole()->nominal);
    }

    public function test_kembali_baik_tepat_waktu_tanpa_tagihan_apa_pun(): void
    {
        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-28']));

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_hilang_semua_jenis_pinjaman_mendapat_tagihan_hilang_tanpa_terlambat(): void
    {
        $kelompok = KelompokPinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);
        $perorangan = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);
        $massal = Pinjaman::factory()->for($kelompok->buku)->create([
            'jenis' => JenisPinjaman::SiswaMassal,
            'kelompok_pinjaman_id' => $kelompok->getKey(),
            'rombel_id' => $kelompok->rombel_id,
            'tahun_ajaran_id' => $kelompok->tahun_ajaran_id,
            'jatuh_tempo' => '2026-12-01',
        ]);
        $ptk = Pinjaman::factory()->untukPtk()->create(['jatuh_tempo' => '2026-12-01']);

        foreach ([$perorangan, $massal, $ptk] as $pinjaman) {
            app(PengembalianService::class)->nyatakanHilang($this->petugas, $pinjaman);
        }

        $this->assertSame(3, DendaPerpustakaan::query()->count());
        $this->assertSame(3, DendaPerpustakaan::query()->where('jenis', JenisDenda::Hilang->value)->where('nominal', 50000)->whereNull('jumlah_hari')->count());
        $this->assertSame(0, DendaPerpustakaan::query()->where('jenis', JenisDenda::Terlambat->value)->count());
    }

    public function test_perubahan_pengaturan_sesudah_tagihan_dibuat_tidak_mengubah_nominal_lama(): void
    {
        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-18']), KondisiKembali::Rusak);
        $hilang = Pinjaman::factory()->create();
        app(PengembalianService::class)->nyatakanHilang($this->petugas, $hilang);

        $this->atur(['denda_terlambat_per_hari' => 5000, 'denda_rusak' => 99000, 'denda_hilang' => 120000]);

        $this->assertSame(3000, DendaPerpustakaan::query()->where('jenis', JenisDenda::Terlambat->value)->sole()->nominal);
        $this->assertSame(15000, DendaPerpustakaan::query()->where('jenis', JenisDenda::Rusak->value)->sole()->nominal);
        $this->assertSame(50000, DendaPerpustakaan::query()->where('jenis', JenisDenda::Hilang->value)->sole()->nominal);

        $baru = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-20']);
        $this->kembalikan($baru);

        $this->assertSame(5000, DendaPerpustakaan::query()->where('pinjaman_id', $baru->getKey())->sole()->nominal);
    }

    public function test_nominal_nol_tidak_menghasilkan_tagihan(): void
    {
        $this->atur(['denda_terlambat_per_hari' => 0, 'denda_rusak' => 0, 'denda_hilang' => 0]);

        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-18']), KondisiKembali::Rusak);
        app(PengembalianService::class)->nyatakanHilang($this->petugas, Pinjaman::factory()->create());

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_tarif_terlambat_nol_tidak_menagih_walau_nominal_hilang_ada(): void
    {
        $this->atur(['denda_terlambat_per_hari' => 0]);

        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-18']));

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_pembuatan_tagihan_dicatat_di_log_aktivitas(): void
    {
        $this->kembalikan(Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-18']), KondisiKembali::Rusak);

        $log = Activity::query()->where('event', AksiPerpustakaan::DendaDibuat->value)->get();
        $this->assertCount(2, $log);
        $this->assertSame('perpustakaan', $log[0]->log_name);
        $this->assertSame($this->petugas->getKey(), $log[0]->causer_id);
    }

    public function test_gagal_menutup_pinjaman_tidak_meninggalkan_tagihan(): void
    {
        $sudahKembali = Pinjaman::factory()->kembali('2026-12-20')->create(['jatuh_tempo' => '2026-12-01']);

        try {
            $this->kembalikan($sudahKembali, KondisiKembali::Rusak);
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    /**
     * @param  array<string, mixed>  $nilai
     */
    private function atur(array $nilai): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);

        foreach ($nilai as $kunci => $isi) {
            $pengaturan->{$kunci} = $isi;
        }

        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
    }

    private function kembalikan(Pinjaman $pinjaman, KondisiKembali $kondisi = KondisiKembali::Baik): void
    {
        app(PengembalianService::class)->kembalikan($this->petugas, $pinjaman, $kondisi);
    }
}
