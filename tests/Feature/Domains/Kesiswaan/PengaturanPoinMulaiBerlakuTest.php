<?php

namespace Tests\Feature\Domains\Kesiswaan;

use App\Domains\Attendance\Services\PengaturanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Pengaturan poin_mulai_berlaku (tanggal pertama poin otomatis berlaku)
 * lewat PengaturanPresensiService. Hari ini 1 Desember 2026.
 */
class PengaturanPoinMulaiBerlakuTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_poin_otomatis_belum_berlaku_sebelum_tanggal_diisi(): void
    {
        $this->assertNull($this->segar()->poin_mulai_berlaku);
    }

    public function test_poin_mulai_berlaku_disimpan_dan_tercatat_di_log(): void
    {
        $operator = User::factory()->operator()->create();

        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'poin_mulai_berlaku' => '2026-12-07']);

        $this->assertSame('2026-12-07', $this->segar()->poin_mulai_berlaku);
        $activity = Activity::query()->where('event', 'pengaturan_presensi_diubah')->sole();
        $this->assertSame(['poin_mulai_berlaku' => '2026-12-07'], $activity->attribute_changes['attributes']);
        $this->assertSame(['poin_mulai_berlaku' => null], $activity->attribute_changes['old']);
    }

    public function test_format_tanggal_salah_ditolak(): void
    {
        try {
            $this->service()->simpan(User::factory()->operator()->create(), ['mulai_berlaku' => null, 'poin_mulai_berlaku' => '07-12-2026']);
            $this->fail('Tanggal yang salah format tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['poin_mulai_berlaku'], array_keys($exception->errors()));
        }

        $this->assertNull($this->segar()->poin_mulai_berlaku);
    }

    public function test_poin_mulai_berlaku_tidak_boleh_sebelum_hari_ini_tetapi_yang_sudah_lewat_dipertahankan(): void
    {
        $operator = User::factory()->operator()->create();

        try {
            $this->service()->simpan($operator, ['mulai_berlaku' => null, 'poin_mulai_berlaku' => '2026-11-30']);
            $this->fail('Tanggal sebelum hari ini tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['poin_mulai_berlaku' => ['Poin otomatis berlaku mulai tidak boleh sebelum hari ini (2026-12-01).']], $exception->errors());
        }

        $this->assertNull($this->segar()->poin_mulai_berlaku);

        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->poin_mulai_berlaku = '2026-11-02';
        $pengaturan->save();

        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'poin_mulai_berlaku' => '2026-11-02']);
        $this->assertSame('2026-11-02', $this->segar()->poin_mulai_berlaku);
    }

    public function test_hari_ini_boleh_dan_dikosongkan_kembali_boleh(): void
    {
        $operator = User::factory()->operator()->create();

        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'poin_mulai_berlaku' => '2026-12-01']);
        $this->assertSame('2026-12-01', $this->segar()->poin_mulai_berlaku);

        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'poin_mulai_berlaku' => null]);
        $this->assertNull($this->segar()->poin_mulai_berlaku);
    }

    private function segar(): PengaturanPresensi
    {
        app()->forgetInstance(PengaturanPresensi::class);

        return app(PengaturanPresensi::class);
    }

    private function service(): PengaturanPresensiService
    {
        return app(PengaturanPresensiService::class);
    }
}
