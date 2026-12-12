<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * PetugasKesiswaan: satu-satunya sumber hak E-POIN (guru BK, pembina
 * kesiswaan, kepala sekolah, dan siapa yang boleh melihat bab rahasia).
 */
class PetugasKesiswaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $hafida;

    private Ptk $darto;

    private Ptk $rudi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        $this->darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
        $this->rudi = Ptk::factory()->for(User::factory()->state(['name' => 'Rudi']))->create();
    }

    public function test_a_bk_teacher_is_read_from_the_academic_assignments(): void
    {
        $this->jadikanGuruBk($this->hafida);

        $this->assertTrue($this->service()->adalahBk($this->hafida));
        $this->assertFalse($this->service()->adalahBk($this->darto));
        $this->assertTrue($this->service()->adaGuruBk());
    }

    public function test_there_is_no_bk_teacher_without_a_bk_assignment(): void
    {
        $this->assertFalse($this->service()->adaGuruBk());
        $this->assertFalse($this->service()->adalahBk($this->hafida));
    }

    public function test_the_pembina_is_the_active_teacher_chosen_in_the_school_settings(): void
    {
        $this->aturPengaturan(pembina: $this->hafida);

        $this->assertTrue($this->service()->adalahPembina($this->hafida));
        $this->assertFalse($this->service()->adalahPembina($this->darto));
    }

    public function test_nobody_is_pembina_while_the_setting_is_empty(): void
    {
        $this->assertFalse($this->service()->adalahPembina($this->hafida));
    }

    public function test_a_pembina_who_became_a_non_teacher_or_inactive_is_no_longer_pembina(): void
    {
        $tendik = Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Budi']))->create();
        $this->aturPengaturan(pembina: $tendik);
        $this->assertFalse($this->service()->adalahPembina($tendik));

        $this->aturPengaturan(pembina: $this->hafida);
        $this->assertTrue($this->service()->adalahPembina($this->hafida));
        $this->hafida->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $this->assertFalse($this->service()->adalahPembina($this->hafida->refresh()));
    }

    public function test_the_principal_is_the_ptk_chosen_in_the_school_settings(): void
    {
        $this->aturPengaturan(kepala: $this->darto);

        $this->assertTrue($this->service()->adalahKepalaSekolah($this->darto));
        $this->assertFalse($this->service()->adalahKepalaSekolah($this->hafida));
    }

    public function test_the_bk_teacher_and_the_principal_may_see_secrets_but_the_pembina_may_not(): void
    {
        $this->jadikanGuruBk($this->hafida);
        $this->aturPengaturan(kepala: $this->darto, pembina: $this->rudi);

        $this->assertTrue($this->service()->bolehMelihatRahasia($this->hafida));
        $this->assertTrue($this->service()->bolehMelihatRahasia($this->darto));
        $this->assertFalse($this->service()->bolehMelihatRahasia($this->rudi));
    }

    public function test_a_principal_who_is_not_a_bk_teacher_may_see_secrets(): void
    {
        $this->aturPengaturan(kepala: $this->darto);

        $this->assertFalse($this->service()->adalahBk($this->darto));
        $this->assertTrue($this->service()->bolehMelihatRahasia($this->darto));
    }

    public function test_a_pembina_who_is_also_a_bk_teacher_may_see_secrets_as_a_bk_teacher(): void
    {
        $this->jadikanGuruBk($this->hafida);
        $this->aturPengaturan(pembina: $this->hafida);

        $this->assertTrue($this->service()->adalahPembina($this->hafida));
        $this->assertTrue($this->service()->bolehMelihatRahasia($this->hafida));
    }

    public function test_an_account_is_bk_through_its_ptk_and_an_account_without_ptk_is_not(): void
    {
        $this->jadikanGuruBk($this->hafida);

        $this->assertTrue($this->service()->akunAdalahBk($this->hafida->user));
        $this->assertFalse($this->service()->akunAdalahBk($this->rudi->user));
        $this->assertFalse($this->service()->akunAdalahBk(User::factory()->superAdmin()->create()));
    }

    public function test_only_bk_and_the_pembina_may_record_violations_from_the_teacher_panel(): void
    {
        $this->jadikanGuruBk($this->hafida);
        $this->aturPengaturan(kepala: $this->darto, pembina: $this->rudi);
        $guruBiasa = Ptk::factory()->create();

        $this->assertTrue($this->service()->bolehMencatatPelanggaran($this->hafida->user));
        $this->assertTrue($this->service()->bolehMencatatPelanggaran($this->rudi->user));
        $this->assertFalse($this->service()->bolehMencatatPelanggaran($this->darto->user));
        $this->assertFalse($this->service()->bolehMencatatPelanggaran($guruBiasa->user));
        $this->assertFalse($this->service()->bolehMencatatPelanggaran(User::factory()->operator()->create()));
    }

    private function jadikanGuruBk(Ptk $ptk): void
    {
        $semester = app(PeriodeAkademik::class)->semesterAktifAtauGagal();
        $mapel = MataPelajaran::factory()->create(['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'layanan' => LayananMapel::Bk]);
        $rombel = Rombel::factory()->for($semester->tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);

        PenugasanMengajar::factory()->create([
            'semester_id' => $semester->id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => 2,
        ]);
    }

    private function aturPengaturan(?Ptk $kepala = null, ?Ptk $pembina = null): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $kepala?->id;
        $pengaturan->pembina_kesiswaan_ptk_id = $pembina?->id;
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
    }

    private function service(): PetugasKesiswaan
    {
        return app(PetugasKesiswaan::class);
    }
}
