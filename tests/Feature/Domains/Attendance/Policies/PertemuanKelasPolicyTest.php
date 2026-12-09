<?php

namespace Tests\Feature\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Layar Jurnal Mengajar: operator dan petugas presensi (piket) melihat
 * jurnal dan mengisi alasan jam tidak terisi; hanya operator (dan super
 * admin) yang membuka kunci.
 */
class PertemuanKelasPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_operator_melihat_mengisi_alasan_jam_tidak_terisi_dan_membuka_kunci(): void
    {
        $operator = User::factory()->operator()->create();
        $tidakTerisi = PertemuanKelas::factory()->create(['status' => 'tidak_terisi']);
        $terlaksana = PertemuanKelas::factory()->create();

        $this->assertTrue($operator->can('viewAny', PertemuanKelas::class));
        $this->assertTrue($operator->can('isiAlasan', $tidakTerisi));
        $this->assertFalse($operator->can('isiAlasan', $terlaksana));
        $this->assertTrue($operator->can('bukaKunci', $tidakTerisi));
        $this->assertTrue($operator->can('bukaKunci', $terlaksana));
    }

    public function test_piket_melihat_dan_mengisi_alasan_tetapi_tidak_membuka_kunci(): void
    {
        $piket = User::factory()->create();
        $piket->assignRole(Peran::PetugasPresensi->value);
        $tidakTerisi = PertemuanKelas::factory()->create(['status' => 'tidak_terisi']);

        $this->assertTrue($piket->can('viewAny', PertemuanKelas::class));
        $this->assertTrue($piket->can('isiAlasan', $tidakTerisi));
        $this->assertFalse($piket->can('bukaKunci', $tidakTerisi));
    }

    /**
     * @return array<string, array{Peran|null}>
     */
    public static function bukanPengelola(): array
    {
        return [
            'perangkat presensi' => [Peran::PerangkatPresensi],
            'guru' => [Peran::Guru],
            'tanpa role' => [null],
        ];
    }

    #[DataProvider('bukanPengelola')]
    public function test_perangkat_guru_dan_pengguna_tanpa_role_tidak_membuka_layar(?Peran $peran): void
    {
        $user = User::factory()->create();

        if ($peran !== null) {
            $user->assignRole($peran->value);
        }

        $tidakTerisi = PertemuanKelas::factory()->create(['status' => 'tidak_terisi']);

        $this->assertFalse($user->can('viewAny', PertemuanKelas::class));
        $this->assertFalse($user->can('isiAlasan', $tidakTerisi));
        $this->assertFalse($user->can('bukaKunci', $tidakTerisi));
    }

    public function test_akun_nonaktif_tidak_mengisi_alasan_atau_membuka_kunci(): void
    {
        $operator = User::factory()->operator()->create(['status_aktif' => false]);
        $tidakTerisi = PertemuanKelas::factory()->create(['status' => 'tidak_terisi']);

        $this->assertFalse($operator->can('isiAlasan', $tidakTerisi));
        $this->assertFalse($operator->can('bukaKunci', $tidakTerisi));
    }
}
