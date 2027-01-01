<?php

namespace Tests\Feature\Domains\Attendance;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Skema permohonan presensi: tepat satu orang per baris, satu hari aktif per
 * siswa per tanggal, dan penjagaan restrictOnDelete.
 */
class SkemaPermohonanTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_permohonan_tanpa_orang_atau_dua_orang_ditolak_basis_data(): void
    {
        $siswa = Siswa::factory()->create();
        $ptk = Ptk::factory()->create();

        $this->assertThrows(fn () => PermohonanPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => null]), QueryException::class);
        $this->assertThrows(fn () => PermohonanPresensi::factory()->create(['siswa_id' => $siswa->id, 'ptk_id' => $ptk->id]), QueryException::class);
    }

    public function test_hari_permohonan_tanpa_orang_atau_dua_orang_ditolak_basis_data(): void
    {
        $permohonan = PermohonanPresensi::factory()->create();
        $ptk = Ptk::factory()->create();

        $this->assertThrows(fn () => PermohonanPresensiHari::factory()->for($permohonan, 'permohonan')->create(['siswa_id' => null]), QueryException::class);
        $this->assertThrows(fn () => PermohonanPresensiHari::factory()->for($permohonan, 'permohonan')->create(['siswa_id' => $permohonan->siswa_id, 'ptk_id' => $ptk->id]), QueryException::class);
    }

    #[DataProvider('statusAktif')]
    public function test_satu_siswa_hanya_punya_satu_hari_aktif_per_tanggal(StatusPermohonanHari $status): void
    {
        $siswa = Siswa::factory()->create();
        $pertama = PermohonanPresensi::factory()->create(['siswa_id' => $siswa->id]);
        $kedua = PermohonanPresensi::factory()->create(['siswa_id' => $siswa->id]);
        PermohonanPresensiHari::factory()->for($pertama, 'permohonan')->create(['siswa_id' => $siswa->id, 'status' => $status]);

        $this->expectException(UniqueConstraintViolationException::class);

        PermohonanPresensiHari::factory()->for($kedua, 'permohonan')->create(['siswa_id' => $siswa->id]);
    }

    /**
     * @return array<string, array{StatusPermohonanHari}>
     */
    public static function statusAktif(): array
    {
        return [
            'menunggu' => [StatusPermohonanHari::Menunggu],
            'diterapkan' => [StatusPermohonanHari::Diterapkan],
            'gagal' => [StatusPermohonanHari::Gagal],
        ];
    }

    public function test_hari_yang_dibatalkan_atau_dilewati_tidak_menghalangi_hari_baru(): void
    {
        $siswa = Siswa::factory()->create();

        foreach ([StatusPermohonanHari::Dibatalkan, StatusPermohonanHari::Dilewati, StatusPermohonanHari::Menunggu] as $status) {
            $permohonan = PermohonanPresensi::factory()->create(['siswa_id' => $siswa->id]);
            PermohonanPresensiHari::factory()->for($permohonan, 'permohonan')->create(['siswa_id' => $siswa->id, 'status' => $status]);
        }

        $this->assertSame(3, PermohonanPresensiHari::query()->where('siswa_id', $siswa->id)->count());
    }

    public function test_rombel_yang_dipakai_permohonan_tidak_bisa_dihapus(): void
    {
        $rombel = Rombel::factory()->create();
        PermohonanPresensi::factory()->create(['rombel_id' => $rombel->id, 'tahun_ajaran_id' => $rombel->tahun_ajaran_id]);

        $this->expectException(QueryException::class);

        DB::table('rombel')->where('id', $rombel->id)->delete();
    }

    public function test_tahun_ajaran_yang_dipakai_permohonan_tidak_bisa_dihapus(): void
    {
        $tahunAjaran = TahunAjaran::factory()->create();
        PermohonanPresensi::factory()->create(['tahun_ajaran_id' => $tahunAjaran->id]);

        $this->expectException(QueryException::class);

        DB::table('tahun_ajaran')->where('id', $tahunAjaran->id)->delete();
    }
}
