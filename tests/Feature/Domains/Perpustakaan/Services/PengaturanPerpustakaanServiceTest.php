<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Services\PengaturanPerpustakaanService;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * P-30 (petugas: PTK aktif, tanpa duplikat, boleh kosong) dan P-31 (batas
 * pinjam siswa 1 sampai 30 hari), hanya oleh yang punya
 * Update:PengaturanPerpustakaan.
 */
class PengaturanPerpustakaanServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_nilai_awal_petugas_kosong_dan_batas_tujuh_hari(): void
    {
        $this->assertSame([], app(PengaturanPerpustakaan::class)->petugas_ptk_ids);
        $this->assertSame(7, app(PengaturanPerpustakaan::class)->batas_pinjam_siswa_hari);
    }

    public function test_operator_menyimpan_petugas_guru_dan_tendik_serta_batas(): void
    {
        $guru = Ptk::factory()->create();
        $tendik = Ptk::factory()->tendik()->create();

        $hasil = $this->service()->simpan($this->operator(), [
            'petugas_ptk_ids' => [$tendik->getKey(), $guru->getKey()],
            'batas_pinjam_siswa_hari' => 5,
        ]);

        $this->assertSame([(int) $guru->getKey(), (int) $tendik->getKey()], $hasil->petugas_ptk_ids);
        $this->assertSame(5, $hasil->batas_pinjam_siswa_hari);
        $this->assertSame(5, app(PengaturanPerpustakaan::class)->batas_pinjam_siswa_hari);
    }

    public function test_petugas_boleh_kosong(): void
    {
        $guru = Ptk::factory()->create();
        $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [$guru->getKey()], 'batas_pinjam_siswa_hari' => 7]);

        $hasil = $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [], 'batas_pinjam_siswa_hari' => 7]);

        $this->assertSame([], $hasil->petugas_ptk_ids);
    }

    public function test_ptk_nonaktif_ditolak_sebagai_petugas_baru(): void
    {
        $pensiun = Ptk::factory()->tendik()->create();
        $pensiun->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        try {
            $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [$pensiun->getKey()], 'batas_pinjam_siswa_hari' => 7]);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('berstatus aktif', $e->errors()['petugas_ptk_ids.0'][0]);
        }

        $this->assertSame([], app(PengaturanPerpustakaan::class)->petugas_ptk_ids);
    }

    public function test_petugas_lama_yang_sudah_nonaktif_tidak_menghalangi_simpan_lain(): void
    {
        $petugas = Ptk::factory()->tendik()->create();
        $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [$petugas->getKey()], 'batas_pinjam_siswa_hari' => 7]);
        $petugas->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $hasil = $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [$petugas->getKey()], 'batas_pinjam_siswa_hari' => 10]);

        $this->assertSame(10, $hasil->batas_pinjam_siswa_hari);
    }

    public function test_petugas_ganda_ditolak(): void
    {
        $guru = Ptk::factory()->create();

        $this->expectException(ValidationException::class);

        $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [$guru->getKey(), $guru->getKey()], 'batas_pinjam_siswa_hari' => 7]);
    }

    public function test_batas_hari_di_luar_satu_sampai_tiga_puluh_ditolak(): void
    {
        foreach ([0, 31, -1] as $batas) {
            try {
                $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [], 'batas_pinjam_siswa_hari' => $batas]);
                $this->fail("Batas {$batas} seharusnya ditolak.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('batas_pinjam_siswa_hari', $e->errors());
            }
        }

        $this->assertSame(7, app(PengaturanPerpustakaan::class)->batas_pinjam_siswa_hari);

        $hasil = $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [], 'batas_pinjam_siswa_hari' => 30]);
        $this->assertSame(30, $hasil->batas_pinjam_siswa_hari);
    }

    public function test_pengguna_tanpa_izin_ditolak_dan_tidak_ada_perubahan(): void
    {
        $guru = Ptk::factory()->create();

        $this->expectException(AuthorizationException::class);

        try {
            $this->service()->simpan($guru->user, ['petugas_ptk_ids' => [$guru->getKey()], 'batas_pinjam_siswa_hari' => 5]);
        } finally {
            $this->assertSame([], app(PengaturanPerpustakaan::class)->petugas_ptk_ids);
        }
    }

    public function test_super_admin_boleh_menyimpan(): void
    {
        $hasil = $this->service()->simpan(User::factory()->superAdmin()->create(), ['petugas_ptk_ids' => [], 'batas_pinjam_siswa_hari' => 3]);

        $this->assertSame(3, $hasil->batas_pinjam_siswa_hari);
    }

    public function test_perubahan_dicatat_di_log_dan_simpan_tanpa_perubahan_tidak(): void
    {
        $guru = Ptk::factory()->create();
        $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [$guru->getKey()], 'batas_pinjam_siswa_hari' => 5]);

        $log = Activity::query()->where('event', AksiPerpustakaan::PengaturanDiubah->value)->get();
        $this->assertCount(1, $log);
        $this->assertSame('perpustakaan', $log[0]->log_name);

        $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [$guru->getKey()], 'batas_pinjam_siswa_hari' => 5]);

        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::PengaturanDiubah->value)->count());
    }

    public function test_pilihan_petugas_hanya_ptk_aktif_guru_dan_tendik(): void
    {
        $guru = Ptk::factory()->create();
        $tendik = Ptk::factory()->tendik()->create();
        $pensiun = Ptk::factory()->create();
        $pensiun->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $pilihan = $this->service()->pilihanPetugas();

        $this->assertArrayHasKey((int) $guru->getKey(), $pilihan);
        $this->assertArrayHasKey((int) $tendik->getKey(), $pilihan);
        $this->assertArrayNotHasKey((int) $pensiun->getKey(), $pilihan);
        $this->assertSame($guru->nama_lengkap, $pilihan[(int) $guru->getKey()]);
    }

    public function test_nama_petugas_tersimpan_memakai_nama_lengkap(): void
    {
        $guru = Ptk::factory()->create();
        $this->service()->simpan($this->operator(), ['petugas_ptk_ids' => [$guru->getKey()], 'batas_pinjam_siswa_hari' => 7]);

        $this->assertSame([$guru->nama_lengkap], $this->service()->namaPetugasTersimpan());
    }

    public function test_nilai_awal_denda(): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);

        $this->assertSame(1000, $pengaturan->denda_terlambat_per_hari);
        $this->assertSame(50000, $pengaturan->denda_hilang);
        $this->assertSame(15000, $pengaturan->denda_rusak);
        $this->assertNull($pengaturan->denda_mulai_berlaku);
    }

    public function test_operator_menyimpan_nominal_dan_tanggal_mulai_denda(): void
    {
        $this->travelTo('2026-12-21 08:00:00');

        $hasil = $this->service()->simpan($this->operator(), $this->dasar() + [
            'denda_terlambat_per_hari' => 2500,
            'denda_hilang' => 75000,
            'denda_rusak' => 20000,
            'denda_mulai_berlaku' => '2026-12-28',
        ]);

        $this->assertSame(2500, $hasil->denda_terlambat_per_hari);
        $this->assertSame(75000, $hasil->denda_hilang);
        $this->assertSame(20000, $hasil->denda_rusak);
        $this->assertSame('2026-12-28', $hasil->denda_mulai_berlaku);
        $this->assertSame(75000, app(PengaturanPerpustakaan::class)->denda_hilang);
    }

    public function test_nominal_nol_dan_sepuluh_juta_diterima_tetapi_di_luar_batas_ditolak(): void
    {
        foreach (['denda_terlambat_per_hari', 'denda_hilang', 'denda_rusak'] as $kunci) {
            $tarifNol = $kunci === 'denda_hilang' ? ['denda_terlambat_per_hari' => 0] : [];

            $hasil = $this->service()->simpan($this->operator(), $this->dasar() + $tarifNol + [$kunci => 0]);
            $this->assertSame(0, $hasil->{$kunci});

            $hasil = $this->service()->simpan($this->operator(), $this->dasar() + $tarifNol + [$kunci => 10_000_000]);
            $this->assertSame(10_000_000, $hasil->{$kunci});

            foreach ([-1, 10_000_001, 'abc', 1.5] as $buruk) {
                try {
                    $this->service()->simpan($this->operator(), $this->dasar() + $tarifNol + [$kunci => $buruk]);
                    $this->fail("Nominal {$kunci}={$buruk} seharusnya ditolak.");
                } catch (ValidationException $e) {
                    $this->assertArrayHasKey($kunci, $e->errors());
                }
            }

            $this->assertSame(10_000_000, app(PengaturanPerpustakaan::class)->{$kunci});
        }
    }

    public function test_denda_mulai_berlaku_tanggal_lampau_ditolak_hari_ini_dan_masa_depan_diterima(): void
    {
        $this->travelTo('2026-12-21 08:00:00');

        try {
            $this->service()->simpan($this->operator(), $this->dasar() + ['denda_mulai_berlaku' => '2026-12-20']);
            $this->fail('Tanggal lampau seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('denda_mulai_berlaku', $e->errors());
        }

        $this->assertNull(app(PengaturanPerpustakaan::class)->denda_mulai_berlaku);

        $hasil = $this->service()->simpan($this->operator(), $this->dasar() + ['denda_mulai_berlaku' => '2026-12-21']);
        $this->assertSame('2026-12-21', $hasil->denda_mulai_berlaku);

        $hasil = $this->service()->simpan($this->operator(), $this->dasar() + ['denda_mulai_berlaku' => '2027-01-04']);
        $this->assertSame('2027-01-04', $hasil->denda_mulai_berlaku);
    }

    public function test_denda_mulai_berlaku_format_salah_ditolak_dan_kosong_menghapus(): void
    {
        $this->travelTo('2026-12-21 08:00:00');

        try {
            $this->service()->simpan($this->operator(), $this->dasar() + ['denda_mulai_berlaku' => '21-12-2026']);
            $this->fail('Format salah seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('denda_mulai_berlaku', $e->errors());
        }

        $this->service()->simpan($this->operator(), $this->dasar() + ['denda_mulai_berlaku' => '2026-12-28']);
        $hasil = $this->service()->simpan($this->operator(), $this->dasar() + ['denda_mulai_berlaku' => null]);

        $this->assertNull($hasil->denda_mulai_berlaku);
    }

    public function test_tanggal_mulai_denda_yang_sudah_lewat_dipertahankan_saat_simpan_ulang(): void
    {
        $this->travelTo('2026-12-21 08:00:00');
        $this->service()->simpan($this->operator(), $this->dasar() + ['denda_mulai_berlaku' => '2026-12-21']);
        $this->travelTo('2026-12-30 08:00:00');

        $hasil = $this->service()->simpan($this->operator(), $this->dasar() + ['denda_mulai_berlaku' => '2026-12-21', 'denda_rusak' => 16000]);

        $this->assertSame('2026-12-21', $hasil->denda_mulai_berlaku);
        $this->assertSame(16000, $hasil->denda_rusak);
    }

    public function test_kunci_denda_yang_tidak_dikirim_tidak_mengubah_nilai_tersimpan(): void
    {
        $this->travelTo('2026-12-21 08:00:00');
        $this->service()->simpan($this->operator(), $this->dasar() + ['denda_hilang' => 80000, 'denda_mulai_berlaku' => '2026-12-28']);

        $hasil = $this->service()->simpan($this->operator(), $this->dasar());

        $this->assertSame(80000, $hasil->denda_hilang);
        $this->assertSame('2026-12-28', $hasil->denda_mulai_berlaku);
    }

    public function test_perubahan_denda_dicatat_di_log_dengan_nilai_lama_dan_baru(): void
    {
        $this->service()->simpan($this->operator(), $this->dasar() + ['denda_rusak' => 18000]);

        $log = Activity::query()->where('event', AksiPerpustakaan::PengaturanDiubah->value)->sole();
        $this->assertSame(18000, $log->attribute_changes['attributes']['denda_rusak']);
        $this->assertSame(15000, $log->attribute_changes['old']['denda_rusak']);
    }

    public function test_pengguna_tanpa_izin_tidak_bisa_mengubah_denda(): void
    {
        $guru = Ptk::factory()->create();

        try {
            $this->service()->simpan($guru->user, $this->dasar() + ['denda_hilang' => 1]);
            $this->fail('Seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->assertSame(50000, app(PengaturanPerpustakaan::class)->denda_hilang);
        }
    }

    public function test_denda_hilang_nol_ditolak_selama_denda_terlambat_lebih_dari_nol(): void
    {
        try {
            $this->service()->simpan($this->operator(), $this->dasar() + ['denda_terlambat_per_hari' => 1000, 'denda_hilang' => 0]);
            $this->fail('Denda hilang 0 seharusnya ditolak selama denda terlambat berlaku.');
        } catch (ValidationException $e) {
            $this->assertSame(
                ['Denda hilang harus lebih dari 0 selama denda terlambat berlaku, karena denda hilang menjadi batas atas denda terlambat.'],
                $e->errors()['denda_hilang'],
            );
        }

        $pengaturan = app(PengaturanPerpustakaan::class);
        $this->assertSame(50000, $pengaturan->denda_hilang);
        $this->assertSame(1000, $pengaturan->denda_terlambat_per_hari);
    }

    public function test_denda_hilang_nol_ditolak_walau_hanya_denda_hilang_yang_dikirim(): void
    {
        try {
            $this->service()->simpan($this->operator(), $this->dasar() + ['denda_hilang' => 0]);
            $this->fail('Denda hilang 0 dengan tarif tersimpan 1.000 seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('denda_hilang', $e->errors());
        }

        $this->assertSame(50000, app(PengaturanPerpustakaan::class)->denda_hilang);
    }

    public function test_denda_hilang_nol_diterima_bila_denda_terlambat_nol(): void
    {
        $hasil = $this->service()->simpan($this->operator(), $this->dasar() + ['denda_terlambat_per_hari' => 0, 'denda_hilang' => 0]);

        $this->assertSame(0, $hasil->denda_terlambat_per_hari);
        $this->assertSame(0, $hasil->denda_hilang);
    }

    public function test_menaikkan_denda_terlambat_ditolak_bila_denda_hilang_tersimpan_nol(): void
    {
        $this->service()->simpan($this->operator(), $this->dasar() + ['denda_terlambat_per_hari' => 0, 'denda_hilang' => 0]);

        try {
            $this->service()->simpan($this->operator(), $this->dasar() + ['denda_terlambat_per_hari' => 500]);
            $this->fail('Tarif terlambat > 0 dengan denda hilang tersimpan 0 seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('denda_hilang', $e->errors());
        }

        $this->assertSame(0, app(PengaturanPerpustakaan::class)->denda_terlambat_per_hari);
    }

    /**
     * @return array{petugas_ptk_ids: list<int>, batas_pinjam_siswa_hari: int}
     */
    private function dasar(): array
    {
        return ['petugas_ptk_ids' => [], 'batas_pinjam_siswa_hari' => 7];
    }

    private function operator(): User
    {
        return User::factory()->operator()->create();
    }

    private function service(): PengaturanPerpustakaanService
    {
        return new PengaturanPerpustakaanService;
    }
}
