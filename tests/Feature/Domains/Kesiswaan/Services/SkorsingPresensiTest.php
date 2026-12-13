<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Attendance\Services\SkorsingPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\SkorsingPresensiDariKesiswaan;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Kontrak SkorsingPresensi (Attendance) yang diisi Kesiswaan: hanya
 * skorsing aktif, rentang tanggal termasuk kedua ujung. Skorsing contoh:
 * 23 sampai 27 November 2026.
 */
class SkorsingPresensiTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_kontrak_diikat_ke_implementasi_kesiswaan(): void
    {
        $this->assertInstanceOf(SkorsingPresensiDariKesiswaan::class, app(SkorsingPresensi::class));
    }

    public function test_diskors_pada_hari_pertama_dan_terakhir_tetapi_tidak_di_luarnya(): void
    {
        $siswa = Siswa::factory()->create();
        SkorsingSiswa::factory()->create(['siswa_id' => $siswa->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27']);

        $this->assertFalse($this->kontrak()->diskorsPada($siswa->id, '2026-11-22'));
        $this->assertTrue($this->kontrak()->diskorsPada($siswa->id, '2026-11-23'));
        $this->assertTrue($this->kontrak()->diskorsPada($siswa->id, '2026-11-25'));
        $this->assertTrue($this->kontrak()->diskorsPada($siswa->id, '2026-11-27'));
        $this->assertFalse($this->kontrak()->diskorsPada($siswa->id, '2026-11-28'));
    }

    public function test_skorsing_yang_dibatalkan_tidak_dihitung(): void
    {
        $siswa = Siswa::factory()->create();
        SkorsingSiswa::factory()->dibatalkan()->create(['siswa_id' => $siswa->id]);

        $this->assertFalse($this->kontrak()->diskorsPada($siswa->id, '2026-11-25'));
        $this->assertSame([], $this->kontrak()->siswaDiskorsPada('2026-11-25'));
        $this->assertSame([], $this->kontrak()->rentang([$siswa->id], '2026-11-01', '2026-11-30'));
    }

    public function test_siswa_diskors_pada_terurut_dengan_dan_tanpa_filter(): void
    {
        $a = Siswa::factory()->create();
        $b = Siswa::factory()->create();
        $c = Siswa::factory()->create();
        $tidak = Siswa::factory()->create();
        SkorsingSiswa::factory()->create(['siswa_id' => $c->id]);
        SkorsingSiswa::factory()->create(['siswa_id' => $a->id]);
        SkorsingSiswa::factory()->create(['siswa_id' => $b->id, 'tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-02']);

        $urut = [$a->id, $c->id];
        sort($urut);

        $this->assertSame($urut, $this->kontrak()->siswaDiskorsPada('2026-11-24'));
        $this->assertSame([$c->id], $this->kontrak()->siswaDiskorsPada('2026-11-24', [$c->id, $tidak->id, $b->id]));
        $this->assertSame([], $this->kontrak()->siswaDiskorsPada('2026-11-24', []));
        $this->assertSame([$b->id], $this->kontrak()->siswaDiskorsPada('2026-12-02'));
    }

    public function test_rentang_mengembalikan_skorsing_aktif_yang_beririsan(): void
    {
        $a = Siswa::factory()->create();
        $b = Siswa::factory()->create();
        $pertama = SkorsingSiswa::factory()->create(['siswa_id' => $a->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27']);
        $kedua = SkorsingSiswa::factory()->create(['siswa_id' => $a->id, 'tanggal_mulai' => '2026-12-14', 'tanggal_selesai' => '2026-12-15']);
        $ketiga = SkorsingSiswa::factory()->create(['siswa_id' => $b->id, 'tanggal_mulai' => '2026-11-30', 'tanggal_selesai' => '2026-12-04']);

        $this->assertSame(
            [['siswa_id' => $a->id, 'rombel_id' => $pertama->rombel_id, 'mulai' => '2026-11-23', 'selesai' => '2026-11-27']],
            $this->kontrak()->rentang([$a->id, $b->id], '2026-11-27', '2026-11-29'),
        );
        $this->assertSame([], $this->kontrak()->rentang([$a->id], '2026-11-28', '2026-12-13'));
        $this->assertSame([], $this->kontrak()->rentang([], '2026-11-01', '2026-12-31'));
        $this->assertSame(
            [
                ['siswa_id' => $a->id, 'rombel_id' => $pertama->rombel_id, 'mulai' => '2026-11-23', 'selesai' => '2026-11-27'],
                ['siswa_id' => $a->id, 'rombel_id' => $kedua->rombel_id, 'mulai' => '2026-12-14', 'selesai' => '2026-12-15'],
            ],
            $this->kontrak()->rentang([$a->id], '2026-11-01', '2026-12-31'),
        );
        $this->assertSame(
            [
                ['siswa_id' => $a->id, 'rombel_id' => $pertama->rombel_id, 'mulai' => '2026-11-23', 'selesai' => '2026-11-27'],
                ['siswa_id' => $b->id, 'rombel_id' => $ketiga->rombel_id, 'mulai' => '2026-11-30', 'selesai' => '2026-12-04'],
            ],
            $this->kontrak()->rentang(null, '2026-11-01', '2026-12-04'),
        );
    }

    public function test_pembacaan_untuk_penulis_presensi_memakai_kunci_bersama(): void
    {
        $siswa = Siswa::factory()->create();
        SkorsingSiswa::factory()->create(['siswa_id' => $siswa->id]);
        $kueri = [];
        DB::listen(function ($sql) use (&$kueri): void {
            $kueri[] = $sql->sql;
        });

        DB::transaction(function () use ($siswa): void {
            $this->kontrak()->diskorsPada($siswa->id, '2026-11-24');
            $this->kontrak()->siswaDiskorsPada('2026-11-24');
        });
        $kunci = array_filter($kueri, fn (string $sql): bool => str_contains($sql, 'skorsing_siswa') && str_contains($sql, 'lock in share mode'));

        $this->assertCount(2, $kunci);

        $kueri = [];
        $this->kontrak()->rentang([$siswa->id], '2026-11-01', '2026-11-30');
        $this->assertSame([], array_filter($kueri, fn (string $sql): bool => str_contains($sql, 'lock in share mode')));
    }

    private function kontrak(): SkorsingPresensi
    {
        return app(SkorsingPresensi::class);
    }
}
