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
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\DendaService;
use App\Domains\Perpustakaan\Services\PengembalianService;
use App\Domains\Perpustakaan\Services\TagihanDenda;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Penyelesaian tagihan denda (P-43: Lunas, atau Dibebaskan dengan alasan
 * wajib, keduanya final) dan denda terlambat yang masih berjalan (P-45:
 * hanya dihitung untuk tampilan, tidak disimpan). Hari ini dibekukan pada
 * 21 Desember 2026.
 */
class DendaPenyelesaianServiceTest extends TestCase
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

    public function test_lunasi_mengubah_belum_dibayar_menjadi_lunas_dengan_waktu_dan_petugas(): void
    {
        $denda = DendaPerpustakaan::factory()->create();

        $hasil = app(DendaService::class)->lunasi($this->petugas, $denda);

        $this->assertSame(StatusDenda::Lunas, $hasil->status);
        $segar = DendaPerpustakaan::query()->findOrFail($denda->getKey());
        $this->assertSame(StatusDenda::Lunas, $segar->status);
        $this->assertSame('2026-12-21 08:00:00', $segar->diselesaikan_pada?->format('Y-m-d H:i:s'));
        $this->assertSame($this->petugas->getKey(), $segar->diselesaikan_oleh);
        $this->assertNull($segar->alasan_dibebaskan);
        $this->assertSame(15000, $segar->nominal);
    }

    public function test_lunasi_dicatat_di_log_aktivitas(): void
    {
        $denda = DendaPerpustakaan::factory()->create();

        app(DendaService::class)->lunasi($this->petugas, $denda);

        $log = Activity::query()->where('event', AksiPerpustakaan::DendaDilunasi->value)->sole();
        $this->assertSame('perpustakaan', $log->log_name);
        $this->assertSame($this->petugas->getKey(), $log->causer_id);
        $this->assertSame($denda->getKey(), $log->subject_id);
    }

    public function test_bebaskan_dengan_alasan_menyimpan_alasan_yang_dipangkas(): void
    {
        $denda = DendaPerpustakaan::factory()->create();

        $hasil = app(DendaService::class)->bebaskan($this->petugas, $denda, "  Buku dimakan banjir  \n");

        $this->assertSame(StatusDenda::Dibebaskan, $hasil->status);
        $segar = DendaPerpustakaan::query()->findOrFail($denda->getKey());
        $this->assertSame(StatusDenda::Dibebaskan, $segar->status);
        $this->assertSame('Buku dimakan banjir', $segar->alasan_dibebaskan);
        $this->assertSame('2026-12-21 08:00:00', $segar->diselesaikan_pada?->format('Y-m-d H:i:s'));
        $this->assertSame($this->petugas->getKey(), $segar->diselesaikan_oleh);

        $log = Activity::query()->where('event', AksiPerpustakaan::DendaDibebaskan->value)->sole();
        $this->assertSame($denda->getKey(), $log->subject_id);
    }

    public function test_bebaskan_tanpa_alasan_atau_alasan_spasi_ditolak_dan_status_tetap(): void
    {
        $denda = DendaPerpustakaan::factory()->create();

        foreach (['', '   ', "\n\t "] as $alasan) {
            try {
                app(DendaService::class)->bebaskan($this->petugas, $denda, $alasan);
                $this->fail('Pembebasan tanpa alasan seharusnya ditolak.');
            } catch (ValidationException $exception) {
                $this->assertSame('Alasan pembebasan wajib diisi.', $exception->errors()['alasan'][0]);
            }
        }

        $this->assertSame(StatusDenda::BelumDibayar, DendaPerpustakaan::query()->findOrFail($denda->getKey())->status);
        $this->assertSame(0, Activity::query()->where('event', AksiPerpustakaan::DendaDibebaskan->value)->count());
    }

    public function test_bebaskan_dengan_alasan_hanya_spasi_unicode_ditolak_dan_status_tetap(): void
    {
        $denda = DendaPerpustakaan::factory()->create();

        foreach (["\u{00A0}\u{00A0}", "\u{200B}", " \u{00A0}\u{200B}\u{3000} "] as $alasan) {
            try {
                app(DendaService::class)->bebaskan($this->petugas, $denda, $alasan);
                $this->fail('Pembebasan dengan alasan spasi Unicode seharusnya ditolak.');
            } catch (ValidationException $exception) {
                $this->assertSame('Alasan pembebasan wajib diisi.', $exception->errors()['alasan'][0]);
            }
        }

        $this->assertSame(StatusDenda::BelumDibayar, DendaPerpustakaan::query()->findOrFail($denda->getKey())->status);
        $this->assertSame(0, Activity::query()->where('event', AksiPerpustakaan::DendaDibebaskan->value)->count());
    }

    public function test_alasan_lima_ratus_karakter_diterima_dan_lima_ratus_satu_ditolak(): void
    {
        $diterima = DendaPerpustakaan::factory()->create();
        $ditolak = DendaPerpustakaan::factory()->create(['pinjaman_id' => Pinjaman::factory()]);

        app(DendaService::class)->bebaskan($this->petugas, $diterima, str_repeat('a', 500));
        $this->assertSame(500, mb_strlen((string) DendaPerpustakaan::query()->findOrFail($diterima->getKey())->alasan_dibebaskan));

        try {
            app(DendaService::class)->bebaskan($this->petugas, $ditolak, str_repeat('a', 501));
            $this->fail('Alasan 501 karakter seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame('Alasan pembebasan paling banyak 500 karakter.', $exception->errors()['alasan'][0]);
        }

        $this->assertSame(StatusDenda::BelumDibayar, DendaPerpustakaan::query()->findOrFail($ditolak->getKey())->status);
    }

    public function test_lunas_dan_dibebaskan_final(): void
    {
        $lunas = DendaPerpustakaan::factory()->create();
        $bebas = DendaPerpustakaan::factory()->create(['pinjaman_id' => Pinjaman::factory()]);
        app(DendaService::class)->lunasi($this->petugas, $lunas);
        app(DendaService::class)->bebaskan($this->petugas, $bebas, 'Siswa tidak mampu');

        $this->assertGalat('Tagihan ini sudah berstatus Lunas dan tidak bisa diubah lagi.', fn () => app(DendaService::class)->lunasi($this->petugas, $lunas));
        $this->assertGalat('Tagihan ini sudah berstatus Lunas dan tidak bisa diubah lagi.', fn () => app(DendaService::class)->bebaskan($this->petugas, $lunas, 'Alasan'));
        $this->assertGalat('Tagihan ini sudah berstatus Dibebaskan dan tidak bisa diubah lagi.', fn () => app(DendaService::class)->lunasi($this->petugas, $bebas));
        $this->assertGalat('Tagihan ini sudah berstatus Dibebaskan dan tidak bisa diubah lagi.', fn () => app(DendaService::class)->bebaskan($this->petugas, $bebas, 'Alasan lain'));

        $this->assertSame('Siswa tidak mampu', DendaPerpustakaan::query()->findOrFail($bebas->getKey())->alasan_dibebaskan);
    }

    public function test_status_dibaca_dari_baris_terkunci_bukan_dari_objek_yang_basi(): void
    {
        $denda = DendaPerpustakaan::factory()->create();
        $basi = DendaPerpustakaan::query()->findOrFail($denda->getKey());

        app(DendaService::class)->lunasi($this->petugas, $denda);

        $this->assertGalat('Tagihan ini sudah berstatus Lunas dan tidak bisa diubah lagi.', fn () => app(DendaService::class)->bebaskan($this->petugas, $basi, 'Alasan'));
        $this->assertSame(StatusDenda::Lunas, DendaPerpustakaan::query()->findOrFail($denda->getKey())->status);
    }

    public function test_bukan_petugas_ditolak_di_service(): void
    {
        $denda = DendaPerpustakaan::factory()->create();
        $guruBiasa = Ptk::factory()->create()->user;
        $siswa = User::factory()->create();

        foreach ([$guruBiasa, $siswa] as $pelaku) {
            try {
                app(DendaService::class)->lunasi($pelaku, $denda);
                $this->fail('Lunasi oleh bukan petugas seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }

            try {
                app(DendaService::class)->bebaskan($pelaku, $denda, 'Alasan');
                $this->fail('Bebaskan oleh bukan petugas seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(StatusDenda::BelumDibayar, DendaPerpustakaan::query()->findOrFail($denda->getKey())->status);
    }

    public function test_terlambat_berjalan_hari_ke_nol_jatuh_tempo_hari_ini(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-21']);

        $this->assertSame(['hari' => 0, 'nominal' => 0], app(DendaService::class)->terlambatBerjalan($pinjaman));
    }

    public function test_terlambat_berjalan_hari_ke_satu_seribu_rupiah(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-20']);

        $this->assertSame(['hari' => 1, 'nominal' => 1000], app(DendaService::class)->terlambatBerjalan($pinjaman));
    }

    public function test_terlambat_berjalan_sama_dengan_tagihan_bila_dikembalikan_hari_ini(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-14']);

        $this->assertSame(['hari' => 7, 'nominal' => 7000], app(DendaService::class)->terlambatBerjalan($pinjaman));

        app(PengembalianService::class)->kembalikan($this->petugas, $pinjaman);
        $denda = DendaPerpustakaan::query()->sole();
        $this->assertSame(7, $denda->jumlah_hari);
        $this->assertSame(7000, $denda->nominal);
    }

    public function test_terlambat_berjalan_dibatasi_nominal_hilang(): void
    {
        $tepat = Pinjaman::factory()->create(['jatuh_tempo' => '2026-11-01']);
        $lewat = Pinjaman::factory()->create(['jatuh_tempo' => '2026-10-22']);

        $this->assertSame(['hari' => 50, 'nominal' => 50000], app(DendaService::class)->terlambatBerjalan($tepat));
        $this->assertSame(['hari' => 60, 'nominal' => 50000], app(DendaService::class)->terlambatBerjalan($lewat));
    }

    public function test_terlambat_berjalan_mulai_dari_tanggal_berlaku_bila_lebih_akhir(): void
    {
        $this->atur(['denda_mulai_berlaku' => '2026-12-19']);
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);

        $this->assertSame(['hari' => 3, 'nominal' => 3000], app(DendaService::class)->terlambatBerjalan($pinjaman));
    }

    public function test_terlambat_berjalan_nol_selama_tanggal_mulai_berlaku_kosong_atau_belum_tiba(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);

        $this->atur(['denda_mulai_berlaku' => null]);
        $this->assertSame(['hari' => 0, 'nominal' => 0], app(DendaService::class)->terlambatBerjalan($pinjaman));

        $this->atur(['denda_mulai_berlaku' => '2026-12-22']);
        $this->assertSame(['hari' => 0, 'nominal' => 0], app(DendaService::class)->terlambatBerjalan($pinjaman));
    }

    public function test_terlambat_berjalan_nol_untuk_pinjaman_ptk_dan_massal(): void
    {
        $ptk = Pinjaman::factory()->untukPtk()->create(['jatuh_tempo' => '2026-12-01']);
        $kelompok = KelompokPinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);
        $massal = Pinjaman::factory()->for($kelompok->buku)->create([
            'jenis' => JenisPinjaman::SiswaMassal,
            'kelompok_pinjaman_id' => $kelompok->getKey(),
            'rombel_id' => $kelompok->rombel_id,
            'tahun_ajaran_id' => $kelompok->tahun_ajaran_id,
            'jatuh_tempo' => '2026-12-01',
        ]);

        $this->assertSame(['hari' => 0, 'nominal' => 0], app(DendaService::class)->terlambatBerjalan($ptk));
        $this->assertSame(['hari' => 0, 'nominal' => 0], app(DendaService::class)->terlambatBerjalan($massal));
    }

    public function test_terlambat_berjalan_nol_untuk_pinjaman_yang_sudah_selesai(): void
    {
        $kembali = Pinjaman::factory()->kembali('2026-12-10')->create(['jatuh_tempo' => '2026-12-01']);
        $hilang = Pinjaman::factory()->hilang()->create(['jatuh_tempo' => '2026-12-01']);

        $this->assertSame(['hari' => 0, 'nominal' => 0], app(DendaService::class)->terlambatBerjalan($kembali));
        $this->assertSame(['hari' => 0, 'nominal' => 0], app(DendaService::class)->terlambatBerjalan($hilang));
    }

    public function test_terlambat_berjalan_tidak_menyimpan_baris_denda(): void
    {
        $pinjaman = Pinjaman::factory()->create(['jatuh_tempo' => '2026-12-01']);

        app(DendaService::class)->terlambatBerjalan($pinjaman);

        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_pembaca_tagihan_hanya_untuk_petugas_dan_memuat_semua_status(): void
    {
        $belum = DendaPerpustakaan::factory()->create();
        $lunas = DendaPerpustakaan::factory()->create(['pinjaman_id' => Pinjaman::factory(), 'jenis' => JenisDenda::Hilang, 'status' => StatusDenda::Lunas]);

        $ids = app(TagihanDenda::class)->query($this->petugas)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$belum->getKey(), $lunas->getKey()], $ids);

        $this->expectException(AuthorizationException::class);
        app(TagihanDenda::class)->query(Ptk::factory()->create()->user);
    }

    private function assertGalat(string $pesan, callable $aksi): void
    {
        try {
            $aksi();
            $this->fail('Seharusnya ditolak: '.$pesan);
        } catch (ValidationException $exception) {
            $this->assertSame($pesan, collect($exception->errors())->flatten()->first());
        }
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
}
