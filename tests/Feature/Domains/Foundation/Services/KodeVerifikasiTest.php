<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Models\PersetujuanDokumen;
use App\Domains\Foundation\Services\KodeVerifikasi;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Kode verifikasi persetujuan dokumen: 32 karakter huruf kecil a-z dan
 * angka 2-7, unik di database, diulang bila bentrok.
 */
class KodeVerifikasiTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_kode_acak_32_karakter_dari_alfabet_base32_huruf_kecil(): void
    {
        $kode = (new KodeVerifikasi)->acak();

        $this->assertMatchesRegularExpression('/\A[a-z2-7]{32}\z/', $kode);
    }

    public function test_dua_kode_berbeda(): void
    {
        $kodeVerifikasi = new KodeVerifikasi;

        $this->assertNotSame($kodeVerifikasi->acak(), $kodeVerifikasi->acak());
    }

    public function test_kode_baru_tidak_dipakai_persetujuan_lain(): void
    {
        $kode = (new KodeVerifikasi)->baru();

        $this->assertMatchesRegularExpression('/\A[a-z2-7]{32}\z/', $kode);
        $this->assertFalse(PersetujuanDokumen::query()->where('kode_verifikasi', $kode)->exists());
    }

    public function test_bentrok_dengan_kode_yang_sudah_ada_diulang(): void
    {
        $bentrok = str_repeat('a', 32);
        PersetujuanDokumen::factory()->create(['kode_verifikasi' => $bentrok]);
        $urutan = [$bentrok, $bentrok, str_repeat('b', 32)];

        $kode = (new KodeVerifikasi(function () use (&$urutan): string {
            return array_shift($urutan);
        }))->baru();

        $this->assertSame(str_repeat('b', 32), $kode);
        $this->assertSame([], $urutan);
    }

    public function test_menyerah_dengan_galat_jelas_bila_terus_bentrok(): void
    {
        $bentrok = str_repeat('a', 32);
        PersetujuanDokumen::factory()->create(['kode_verifikasi' => $bentrok]);

        $this->expectException(RuntimeException::class);

        (new KodeVerifikasi(fn (): string => $bentrok))->baru();
    }

    public function test_kode_verifikasi_unik_di_database(): void
    {
        PersetujuanDokumen::factory()->create(['kode_verifikasi' => str_repeat('c', 32)]);

        $this->expectException(QueryException::class);

        PersetujuanDokumen::factory()->create(['kode_verifikasi' => str_repeat('c', 32)]);
    }
}
