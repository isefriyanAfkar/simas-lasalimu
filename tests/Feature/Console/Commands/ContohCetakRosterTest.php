<?php

namespace Tests\Feature\Console\Commands;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * simas:contoh-cetak-roster: tiruan roster kertas sekolah Ganjil 2024/2025
 * (ContohRosterKertas) digambar lewat templat dan PdfRoster yang
 * sungguhan, ditulis ke folder contoh di disk local (storage/app/private);
 * tanpa menyentuh database; ditolak di production.
 */
class ContohCetakRosterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_menulis_pdf_f4_tegak_ke_folder_contoh_dan_mencetak_pathnya(): void
    {
        $path = Storage::disk('local')->path('contoh/roster-contoh-f4-tegak.pdf');

        $this->artisan('simas:contoh-cetak-roster')
            ->expectsOutputToContain($path)
            ->expectsOutputToContain('1 halaman')
            ->assertSuccessful();

        $this->assertStringStartsWith('%PDF-', (string) Storage::disk('local')->get('contoh/roster-contoh-f4-tegak.pdf'));
    }

    public function test_kertas_dipilih_lewat_opsi(): void
    {
        $this->artisan('simas:contoh-cetak-roster', ['--kertas' => 'a4-tegak'])->assertSuccessful();

        $isi = (string) Storage::disk('local')->get('contoh/roster-contoh-a4-tegak.pdf');
        $this->assertSame(1, preg_match('/\/MediaBox \[0(?:\.0+)? 0(?:\.0+)? ([\d.]+) ([\d.]+)\]/', $isi, $ukuran));
        $this->assertEqualsWithDelta(595.28, (float) $ukuran[1], 0.5);
        $this->assertEqualsWithDelta(841.89, (float) $ukuran[2], 0.5);
    }

    public function test_kertas_yang_tidak_dikenal_ditolak_dengan_pilihan_yang_sah(): void
    {
        $this->artisan('simas:contoh-cetak-roster', ['--kertas' => 'a3'])
            ->expectsOutputToContain('Kertas "a3" tidak dikenal. Pilih salah satu: f4-tegak, a4-tegak, f4-mendatar, a4-mendatar.')
            ->assertFailed();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_tidak_menyentuh_database(): void
    {
        $query = 0;
        DB::listen(function () use (&$query): void {
            $query++;
        });

        $this->artisan('simas:contoh-cetak-roster')->assertSuccessful();

        $this->assertSame(0, $query);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_ditolak_di_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('simas:contoh-cetak-roster')
            ->expectsOutputToContain('Perintah ini tidak boleh dijalankan di production.')
            ->assertFailed();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
