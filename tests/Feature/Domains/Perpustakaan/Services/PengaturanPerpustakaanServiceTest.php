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

    private function operator(): User
    {
        return User::factory()->operator()->create();
    }

    private function service(): PengaturanPerpustakaanService
    {
        return new PengaturanPerpustakaanService;
    }
}
