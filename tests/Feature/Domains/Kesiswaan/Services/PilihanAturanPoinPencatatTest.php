<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PilihanAturanPoin;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\People\Models\Ptk;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Pilihan pelanggaran per pencatat: butir rahasia (I.B, I.C, I.E, I.F, 11
 * butir dari 40) hanya muncul untuk BK dan kepala sekolah.
 */
class PilihanAturanPoinPencatatTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
    }

    public function test_the_pembina_gets_29_choices_without_any_secret_rule(): void
    {
        $pembina = $this->akunGuru();
        $this->aturPengaturan(pembina: $pembina->ptk);

        $kode = app(PilihanAturanPoin::class)->pelanggaranUntuk($pembina)->pluck('kode')->all();

        $this->assertCount(29, $kode);
        foreach (['I.B.1', 'I.C.1', 'I.E.1', 'I.F.1'] as $rahasia) {
            $this->assertNotContains($rahasia, $kode);
        }
        $this->assertContains('I.A.1', $kode);
        $this->assertContains('I.D.1', $kode);
    }

    public function test_the_bk_teacher_gets_all_40_choices_including_secret_rules(): void
    {
        $kode = app(PilihanAturanPoin::class)->pelanggaranUntuk($this->akunGuruBk())->pluck('kode')->all();

        $this->assertCount(40, $kode);
        foreach (['I.B.1', 'I.C.1', 'I.E.1', 'I.F.1'] as $rahasia) {
            $this->assertContains($rahasia, $kode);
        }
    }

    public function test_the_principal_gets_all_40_choices(): void
    {
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk);

        $this->assertCount(40, app(PilihanAturanPoin::class)->pelanggaranUntuk($kepala));
    }

    public function test_an_operator_without_a_ptk_gets_no_secret_rule(): void
    {
        $operator = User::factory()->operator()->create();

        $kode = app(PilihanAturanPoin::class)->pelanggaranUntuk($operator)->pluck('kode')->all();

        $this->assertCount(29, $kode);
        $this->assertNotContains('I.B.1', $kode);
    }

    public function test_the_choices_keep_the_order_and_exclusions_of_the_plain_list(): void
    {
        AturanPoin::query()->where('kode', 'I.A.1')->update(['dinonaktifkan_pada' => now()]);

        $kode = app(PilihanAturanPoin::class)->pelanggaranUntuk($this->akunGuruBk())->pluck('kode')->all();

        $this->assertSame(app(PilihanAturanPoin::class)->pelanggaran()->pluck('kode')->all(), $kode);
        $this->assertNotContains('I.A.1', $kode);
        $this->assertNotContains('SALDO-AWAL', $kode);
        $this->assertNotContains('II.B.1', $kode);
    }

    private function aturPengaturan(?Ptk $kepala = null, ?Ptk $pembina = null): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $kepala?->id;
        $pengaturan->pembina_kesiswaan_ptk_id = $pembina?->id;
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);
    }
}
