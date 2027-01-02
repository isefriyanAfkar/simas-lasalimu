<?php

namespace Tests\Feature\Domains\HalamanDepan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\HalamanDepan\Services\StatistikSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Models\Buku;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

/**
 * Angka halaman depan: rumusnya, nol yang dibuang, disimpan satu jam, dan
 * gagal menghitung berarti kosong tanpa galat.
 */
class StatistikSekolahTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_rumus_dan_yang_tidak_dihitung(): void
    {
        $aktif = TahunAjaran::factory()->create(['status_aktif' => true]);
        Rombel::factory()->count(2)->create(['tahun_ajaran_id' => $aktif->getKey()]);
        Rombel::factory()->create();

        Siswa::factory()->count(3)->create();

        foreach ([StatusSiswa::Lulus, StatusSiswa::MutasiKeluar, StatusSiswa::Keluar] as $status) {
            Siswa::factory()->create(['status' => $status]);
        }

        Ptk::factory()->count(2)->create();
        Ptk::factory()->tendik()->create();
        Ptk::factory()->create(['status' => StatusPtk::Pensiun]);

        Buku::factory()->total(10)->create();
        Buku::factory()->paketSiswa()->total(5)->create();
        Buku::factory()->nonaktif()->total(100)->create();

        $this->assertSame(['Siswa' => 3, 'Guru' => 2, 'Rombel' => 2, 'Buku perpustakaan' => 15], $this->angka());
    }

    public function test_angka_nol_tidak_ditampilkan(): void
    {
        $this->assertSame([], $this->angka());

        $this->travel(StatistikSekolah::MASA_SIMPAN_DETIK + 1)->seconds();
        Siswa::factory()->create();

        $this->assertSame(['Siswa' => 1], $this->angka());
    }

    public function test_disimpan_satu_jam_dan_tidak_dihitung_ulang_di_setiap_kunjungan(): void
    {
        Siswa::factory()->create();
        $this->assertSame(['Siswa' => 1], $this->angka());
        Siswa::factory()->create();

        $kueri = [];
        DB::listen(function ($kejadian) use (&$kueri): void {
            $kueri[] = $kejadian->sql;
        });

        $this->travel(StatistikSekolah::MASA_SIMPAN_DETIK - 1)->seconds();
        $this->assertSame(['Siswa' => 1], $this->angka());
        $this->assertSame([], preg_grep('/`(siswa|ptk|rombel|buku|tahun_ajaran)`/', $kueri));

        $this->travel(2)->seconds();
        $this->assertSame(['Siswa' => 2], $this->angka());
    }

    public function test_gagal_menghitung_berarti_kosong_dilaporkan_dan_tidak_disimpan(): void
    {
        Exceptions::fake();
        Siswa::factory()->create();
        $this->mock(RombelSiswa::class)->shouldReceive('opsiRombelTahunAjaranAktif')->andThrow(new RuntimeException('database mati'));

        $this->assertSame([], $this->angka());
        Exceptions::assertReported(RuntimeException::class);

        $this->app->forgetInstance(RombelSiswa::class);
        $this->assertSame(['Siswa' => 1], $this->angka());
    }

    /**
     * @return array<string, int>
     */
    private function angka(): array
    {
        return app(StatistikSekolah::class)->angka();
    }
}
