<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Services\PilihanAturanPoin;
use Database\Seeders\AturanPoinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Pilihan aturan untuk layar BK: hanya pelanggaran yang aktif, tanpa saldo
 * awal dan tanpa prestasi, urut menurut sub-bab lalu urutan aturan.
 */
class PilihanAturanPoinTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AturanPoinSeeder::class);
    }

    public function test_it_lists_the_40_manual_violation_rules_in_the_order_of_the_regulation(): void
    {
        $kode = app(PilihanAturanPoin::class)->pelanggaran()->pluck('kode')->all();

        $this->assertCount(40, $kode);
        $this->assertSame(['I.A.1', 'I.A.2', 'I.A.3'], array_slice($kode, 0, 3));
        $this->assertSame(['I.A.8', 'I.B.1'], array_slice($kode, 7, 2));
        $this->assertSame(['II.A.2', 'II.B.2', 'II.B.3'], array_slice($kode, 22, 3));
        $this->assertSame('III.B.3', $kode[39]);
    }

    public function test_it_lists_the_8_achievement_rules_in_order(): void
    {
        $kode = app(PilihanAturanPoin::class)->prestasi()->pluck('kode')->all();

        $this->assertSame(['P.1', 'P.2', 'P.3', 'P.4', 'P.5', 'P.6', 'P.7', 'P.8'], $kode);
    }

    public function test_a_deactivated_achievement_is_not_offered(): void
    {
        AturanPoin::query()->where('kode', 'P.1')->update(['dinonaktifkan_pada' => now()]);

        $kode = app(PilihanAturanPoin::class)->prestasi()->pluck('kode')->all();

        $this->assertCount(7, $kode);
        $this->assertNotContains('P.1', $kode);
    }

    public function test_it_leaves_out_the_opening_balance_and_the_achievements(): void
    {
        $kode = app(PilihanAturanPoin::class)->pelanggaran()->pluck('kode')->all();

        $this->assertNotContains('SALDO-AWAL', $kode);
        $this->assertNotContains('P.1', $kode);
    }

    public function test_a_deactivated_rule_is_not_offered_but_the_others_are(): void
    {
        AturanPoin::query()->where('kode', 'I.A.1')->update(['dinonaktifkan_pada' => now()]);

        $kode = app(PilihanAturanPoin::class)->pelanggaran()->pluck('kode')->all();

        $this->assertCount(39, $kode);
        $this->assertNotContains('I.A.1', $kode);
        $this->assertContains('I.A.2', $kode);
    }

    public function test_a_rule_with_an_attendance_trigger_is_not_offered(): void
    {
        $kode = app(PilihanAturanPoin::class)->pelanggaran()->pluck('kode')->all();

        $this->assertNotContains('II.A.1', $kode);
        $this->assertNotContains('II.B.1', $kode);
        $this->assertNotContains('II.B.4', $kode);
    }

    public function test_each_rule_comes_with_its_sub_chapter(): void
    {
        $aturan = app(PilihanAturanPoin::class)->pelanggaran()->firstWhere('kode', 'I.B.1');

        $this->assertSame('ROKOK. MINUMAN KERAS DAN NARKOBA', $aturan?->kategori->nama);
        $this->assertTrue($aturan?->kategori->rahasia);
    }
}
