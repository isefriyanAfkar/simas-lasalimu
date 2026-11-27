<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\QueryException;
use PDOException;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\TestCase;

/**
 * Two "Salin" into the same empty semester can deadlock on their inserts;
 * salin() then runs again instead of ending in an error. Laravel retries
 * only the outermost transaction, so this runs on committed data, with no
 * test transaction around it.
 */
class SalinPenugasanCobaUlangTest extends TestCase
{
    use DatabaseTerkomit;

    public function test_a_copy_that_hits_a_deadlock_is_tried_again(): void
    {
        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $genap = $tahunAjaran->semester()->where('jenis', 'genap')->sole();
        $xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        PenugasanMengajar::factory()->create(['semester_id' => $ganjil->id, 'rombel_id' => $xa->id]);
        $service = app(PenugasanMengajarService::class);
        $pratinjau = $service->pratinjauSalin($genap);
        $percobaan = 0;

        PenugasanMengajar::creating(function () use (&$percobaan): void {
            if (++$percobaan === 1) {
                $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
                $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

                throw new QueryException('mariadb', 'insert into penugasan_mengajar', [], $pdo);
            }
        });

        $this->assertSame(1, $service->salin($operator, $genap, $pratinjau['sidik']));
        $this->assertSame(2, $percobaan);
        $this->assertSame(1, PenugasanMengajar::query()->where('semester_id', $genap->id)->count());
    }
}
