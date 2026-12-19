<?php

namespace Tests\Feature\Domains\Persuratan\Services;

use App\Domains\Persuratan\Services\PenghitungNomorSurat;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PenghitungNomorSurat: satu baris per jenis per tahun; nomor berikutnya
 * diambil di dalam transaksi lewat kunci primary key baris itu.
 */
class PenghitungNomorSuratTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_pastikan_baris_membuat_satu_baris_dan_aman_dipanggil_berulang(): void
    {
        $this->service()->pastikanBaris('keluar', 2026);
        $this->service()->pastikanBaris('keluar', 2026);

        $this->assertSame(1, DB::table('penghitung_nomor_surat')->where('jenis', 'keluar')->where('tahun', 2026)->count());
        $this->assertSame(0, (int) DB::table('penghitung_nomor_surat')->value('terakhir'));
    }

    public function test_berikutnya_menaikkan_satu_per_satu_dari_satu(): void
    {
        $this->service()->pastikanBaris('keluar', 2026);

        $hasil = DB::transaction(fn (): array => [
            $this->service()->berikutnya('keluar', 2026),
            $this->service()->berikutnya('keluar', 2026),
            $this->service()->berikutnya('keluar', 2026),
        ]);

        $this->assertSame([1, 2, 3], $hasil);
        $this->assertSame(3, (int) DB::table('penghitung_nomor_surat')->value('terakhir'));
    }

    public function test_urutan_terpisah_per_tahun_dan_per_jenis(): void
    {
        foreach ([['keluar', 2026], ['keluar', 2027], ['masuk', 2026]] as [$jenis, $tahun]) {
            $this->service()->pastikanBaris($jenis, $tahun);
        }

        DB::transaction(function (): void {
            $this->assertSame(1, $this->service()->berikutnya('keluar', 2026));
            $this->assertSame(2, $this->service()->berikutnya('keluar', 2026));
            $this->assertSame(1, $this->service()->berikutnya('keluar', 2027));
            $this->assertSame(1, $this->service()->berikutnya('masuk', 2026));
        });
    }

    public function test_berikutnya_membuat_baris_sendiri_bila_pergantian_tahun_jatuh_di_antara_dua_langkah(): void
    {
        $hasil = DB::transaction(fn (): int => $this->service()->berikutnya('keluar', 2027));

        $this->assertSame(1, $hasil);
        $this->assertSame(1, DB::table('penghitung_nomor_surat')->where('jenis', 'keluar')->where('tahun', 2027)->count());
    }

    public function test_baris_jenis_dan_tahun_yang_sama_tidak_bisa_ganda(): void
    {
        $this->service()->pastikanBaris('keluar', 2026);

        $this->expectException(QueryException::class);
        DB::table('penghitung_nomor_surat')->insert(['jenis' => 'keluar', 'tahun' => 2026, 'terakhir' => 0]);
    }

    private function service(): PenghitungNomorSurat
    {
        return app(PenghitungNomorSurat::class);
    }
}
