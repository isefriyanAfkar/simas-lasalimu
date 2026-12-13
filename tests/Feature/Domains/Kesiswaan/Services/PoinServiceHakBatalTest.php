<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Hak membatalkan dan mencatat poin ditegakkan di PoinService sendiri,
 * dipanggil langsung tanpa layar.
 */
class PoinServiceHakBatalTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
    }

    private function akunPembina(): User
    {
        $pembina = $this->akunGuru();
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->pembina_kesiswaan_ptk_id = $pembina->ptk->id;
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);

        return $pembina;
    }

    private function assertBatalDitolak(User $pelaku, CatatanPoin $catatan): void
    {
        $totalSebelum = $this->ringkasan()->total_pelanggaran;

        try {
            $this->service()->batal($pelaku, $catatan, 'Salah catat');
            $this->fail('Pembatalan seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('alasan', $e->errors());
        }

        $this->assertNull($catatan->fresh()->dibatalkan_pada);
        $this->assertSame($totalSebelum, $this->ringkasan()->total_pelanggaran);
    }

    private function ringkasan(): RingkasanPoin
    {
        return RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->firstOrFail();
    }

    public function test_a_user_who_is_not_bk_cannot_cancel_a_violation(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->akunGuruBk(), $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);

        $this->assertBatalDitolak(User::factory()->operator()->create(), $catatan);
        $this->assertBatalDitolak(User::factory()->create(), $catatan);
        $this->assertSame(0, Activity::query()->where('event', 'catatan_dibatalkan')->count());
    }

    public function test_the_pembina_cannot_cancel_a_violation(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->akunGuruBk(), $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);

        $this->assertBatalDitolak($this->akunPembina(), $catatan);
    }

    public function test_the_bk_teacher_can_cancel_a_violation(): void
    {
        $bk = $this->akunGuruBk();
        $catatan = $this->service()->catatPelanggaran($bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);

        $this->service()->batal($bk, $catatan, 'Salah orang');

        $this->assertTrue($catatan->fresh()->dibatalkan());
        $this->assertSame(0, $this->ringkasan()->total_pelanggaran);
    }

    public function test_a_user_without_the_opening_balance_permission_cannot_cancel_an_opening_balance(): void
    {
        $operator = User::factory()->operator()->create();
        $saldo = $this->service()->catatSaldoAwal($operator, $this->siswa, 30, 'Dari aplikasi lama');

        $this->assertBatalDitolak($this->akunGuruBk(), $saldo);
        $this->assertBatalDitolak($this->akunPembina(), $saldo);
        $this->assertBatalDitolak(User::factory()->create(), $saldo);
        $this->assertSame(30, $this->ringkasan()->total_pelanggaran);
    }

    public function test_an_operator_with_the_permission_can_cancel_an_opening_balance_and_it_is_logged_as_such(): void
    {
        $operator = User::factory()->operator()->create();
        $saldo = $this->service()->catatSaldoAwal($operator, $this->siswa, 30, 'Dari aplikasi lama');

        $this->service()->batal($operator, $saldo, 'Salah angka');

        $this->assertTrue($saldo->fresh()->dibatalkan());
        $this->assertSame(0, $this->ringkasan()->total_pelanggaran);

        $log = Activity::query()->where('event', 'saldo_awal_dibatalkan')->sole();
        $this->assertSame('Saldo awal poin dibatalkan', $log->description);
        $this->assertSame('kesiswaan', $log->log_name);
        $this->assertTrue($log->causer->is($operator));
        $this->assertTrue($log->subject->is($this->siswa));
        $this->assertSame('Salah angka', $log->properties['alasan_batal']);
        $this->assertSame(AturanPoin::KODE_SALDO_AWAL, $log->properties['kode']);
        $this->assertSame($saldo->id, $log->properties['catatan_poin_id']);
        $this->assertFalse($log->properties['rahasia']);
        $this->assertSame(0, Activity::query()->where('event', 'catatan_dibatalkan')->count());
        $this->assertSame(1, Activity::query()->where('event', 'saldo_awal_dicatat')->count());
    }

    public function test_cancelling_an_achievement_is_unchanged_for_any_user(): void
    {
        $prestasi = $this->service()->catatPrestasi(User::factory()->create(), $this->siswa, $this->aturan('P.5'), '2026-11-20', null);

        $this->service()->batal(User::factory()->create(), $prestasi, 'Salah catat');

        $this->assertTrue($prestasi->fresh()->dibatalkan());
        $this->assertSame(1, Activity::query()->where('event', 'catatan_dibatalkan')->count());
    }

    public function test_the_pembina_cannot_record_any_secret_sub_chapter_when_calling_the_service_directly(): void
    {
        $pembina = $this->akunPembina();

        foreach (['I.B.1', 'I.C.1', 'I.E.1', 'I.F.1'] as $kode) {
            try {
                $this->service()->catatPelanggaran($pembina, $this->siswa, $this->aturan($kode), '2026-11-20', null);
                $this->fail("Aturan {$kode} seharusnya ditolak untuk Pembina.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('aturan_poin_id', $e->errors());
            }
        }

        $this->assertSame(0, CatatanPoin::query()->count());
        $this->assertSame(0, RingkasanPoin::query()->count());
    }
}
