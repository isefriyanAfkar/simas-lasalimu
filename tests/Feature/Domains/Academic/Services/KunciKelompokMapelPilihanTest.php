<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\TestCase;
use Throwable;

/**
 * Two real sessions: while one adds the last member to a group (holding the
 * group's row), a second session adding to the same group waits for it
 * (here: until its 1 second lock wait timeout), so the capacity can never
 * be passed by two saves at once.
 *
 * Whether a save into another group waits too depends on the query plan
 * (on a table this small MariaDB scans every member row, the first
 * session's new uncommitted row included), so it is not asserted.
 */
class KunciKelompokMapelPilihanTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }

    private const string BERJALAN = 'berjalan';

    private const string MENUNGGU = 'menunggu kunci';

    /**
     * @var array<string, string>
     */
    private array $hasil = [];

    private ?Jenjang $jenjangSemula = null;

    /**
     * The settings table is not emptied between committed tests (its rows
     * come from migrations), so the school level set here is put back.
     */
    protected function tearDown(): void
    {
        if (isset($this->app)) {
            DB::connection()->rollBack(0);
            $pengaturan = app(PengaturanSekolah::class);
            $pengaturan->jenjang = $this->jenjangSemula;
            $pengaturan->save();
        }

        $this->tearDownTerkomit();
    }

    public function test_a_second_join_of_the_same_group_waits_for_the_first(): void
    {
        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanSekolah::class);
        $this->jenjangSemula = $pengaturan->jenjang;
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();
        $operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $xia = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 11, 'penanda' => 'A']);
        $biologi = MataPelajaran::factory()->pilihan()->create(['kode' => 'BIO', 'nama' => 'Biologi']);
        $guru = Ptk::factory()->create();
        $service = app(KelompokMapelPilihanService::class);
        $bio1 = $service->buat($operator, ['semester_id' => $ganjil->id, 'tingkat' => 11, 'mata_pelajaran_id' => $biologi->id, 'nama' => 'BIO 1', 'ptk_id' => $guru->id, 'jp' => 4, 'kapasitas' => 1]);
        [$budi, $citra] = array_map(function (string $nama) use ($operator, $xia): Siswa {
            $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
            app(PenempatanRombelService::class)->tempatkan($operator, $siswa, $xia);

            return $siswa;
        }, ['Budi', 'Citra']);
        $kedua = $this->koneksiKedua();

        AnggotaKelompokMapelPilihan::created(function (AnggotaKelompokMapelPilihan $anggota) use ($kedua, $service, $operator, $bio1, $citra, $budi): void {
            if ($anggota->siswa_id !== $budi->id || $this->hasil !== []) {
                return;
            }

            $this->coba('kelompok yang sama', $kedua, fn () => $service->tambahAnggota($operator, KelompokMapelPilihan::query()->findOrFail($bio1->id), Siswa::query()->findOrFail($citra->id)));
        });

        $service->tambahAnggota($operator, $bio1, $budi);

        $this->assertSame(['kelompok yang sama' => self::MENUNGGU], $this->hasil);
        $this->assertSame([$budi->id], AnggotaKelompokMapelPilihan::query()->where('kelompok_id', $bio1->id)->pluck('siswa_id')->all());
    }

    /**
     * Run $aksi on the second session, as the default connection, and note
     * whether it went through or ran into the lock wait timeout (1205).
     */
    private function coba(string $nama, string $koneksi, Closure $aksi): void
    {
        $semula = DB::getDefaultConnection();
        DB::setDefaultConnection($koneksi);

        try {
            $aksi();
            $this->hasil[$nama] = self::BERJALAN;
        } catch (Throwable $exception) {
            $this->hasil[$nama] = str_contains($exception->getMessage(), '1205') ? self::MENUNGGU : 'galat: '.$exception->getMessage();
        } finally {
            if (DB::connection($koneksi)->transactionLevel() > 0) {
                DB::connection($koneksi)->rollBack(0);
            }

            DB::setDefaultConnection($semula);
        }
    }
}
