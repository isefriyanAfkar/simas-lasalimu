<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\Kesiswaan\Services\TindakLanjutService;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\ProfilPoinSiswa;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Halaman Profil Poin Siswa di panel guru (/guru/profil-poin-siswa), untuk
 * guru BK, kepala sekolah, Pembina Kesiswaan, dan wali kelas. Hari ini 26
 * November 2026. Siswa contoh punya satu pelanggaran rahasia 20 poin (I.B.1,
 * keterangan "Rincian rahasia") dan satu pelanggaran biasa 10 poin (I.A.1,
 * keterangan "Terlambat apel"): total 30, tahap 25, satu tindak lanjut yang
 * sudah diselesaikan BK dengan hasil "Hasil penanganan BK".
 */
class ProfilPoinSiswaPageTest extends TestCase
{
    use KesiswaanGuruContoh;
    use LazilyRefreshDatabase;

    private User $bk;

    private Siswa $siswaLain;

    private Rombel $rombelLain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanKesiswaanGuru();
        $this->aturan('I.A.1')->update(['poin' => 10]);
        $this->aturan('I.B.1')->update(['poin' => 20]);
        $this->bk = $this->akunGuruBk();
        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.B.1'), '2026-11-20', 'Rincian rahasia');
        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-22', 'Terlambat apel');
        app(TindakLanjutService::class)->selesaikan($this->bk, TindakLanjutPoin::query()->sole(), ['tanggal_tindakan' => '2026-11-25', 'hasil' => 'Hasil penanganan BK', 'catatan' => 'Catatan bebas BK', 'nomor_surat' => '421/RHS/2026']);
        $this->rombelLain = Rombel::factory()->for($this->tahunAjaran)->create();
        $this->siswaLain = Siswa::factory()->create();
        PenempatanRombel::factory()->for($this->siswaLain)->for($this->rombelLain)->create();
    }

    private function halaman(?Siswa $siswa = null): Testable
    {
        $halaman = Livewire::test(ProfilPoinSiswa::class);

        return $siswa === null ? $halaman : $halaman->set('siswaId', $siswa->id);
    }

    public function test_the_four_kinds_of_viewer_open_the_page_and_see_the_menu(): void
    {
        foreach ([$this->bk, $this->akunKepalaSekolah(), $this->akunPembina(), $this->akunWaliKelas($this->rombel)] as $akun) {
            $this->actingAs($akun)->get('/guru/profil-poin-siswa')->assertOk()->assertSeeText('Profil Poin Siswa');
            $this->assertTrue(ProfilPoinSiswa::shouldRegisterNavigation());
        }
    }

    public function test_an_ordinary_teacher_gets_403_and_no_menu(): void
    {
        $this->actingAs($this->akunGuru())->get('/guru/profil-poin-siswa')->assertForbidden();
        $this->assertFalse(ProfilPoinSiswa::shouldRegisterNavigation());
        Livewire::test(ProfilPoinSiswa::class)->assertForbidden();
    }

    public function test_without_a_chosen_student_the_page_asks_to_choose_one(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()->assertSee('Pilih siswa');
    }

    public function test_bk_sees_the_summary_every_row_and_the_follow_up_details(): void
    {
        $this->actingAs($this->bk);

        $this->halaman($this->siswa)
            ->assertSee($this->siswa->user->name)
            ->assertSee($this->rombel->nama)
            ->assertSee('Tahap 25 poin')
            ->assertSee('I.B.1')
            ->assertSee('Rincian rahasia')
            ->assertSee('I.A.1')
            ->assertSee('Terlambat apel')
            ->assertSee('Hasil penanganan BK')
            ->assertSee('Catatan bebas BK')
            ->assertSee('421/RHS/2026');
    }

    public function test_the_principal_sees_what_bk_sees(): void
    {
        $this->actingAs($this->akunKepalaSekolah());

        $this->halaman($this->siswa)
            ->assertSee('Rincian rahasia')
            ->assertSee('Hasil penanganan BK');
    }

    public function test_the_pembina_sees_no_secret_row_and_no_free_text_of_the_follow_up_but_the_full_total(): void
    {
        $this->actingAs($this->akunPembina());

        $this->halaman($this->siswa)
            ->assertSee('Terlambat apel')
            ->assertDontSee('I.B.1')
            ->assertDontSee('Rincian rahasia')
            ->assertSee('Tahap 25 poin')
            ->assertSee('30')
            ->assertDontSee('Hasil penanganan BK')
            ->assertDontSee('Catatan bebas BK')
            ->assertDontSee('421/RHS/2026');
    }

    public function test_a_homeroom_teacher_sees_own_student_without_secrets_but_with_the_full_total(): void
    {
        $this->actingAs($this->akunWaliKelas($this->rombel));

        $this->halaman($this->siswa)
            ->assertSee('Terlambat apel')
            ->assertDontSee('I.B.1')
            ->assertDontSee('Rincian rahasia')
            ->assertSee('Tahap 25 poin')
            ->assertSee('30')
            ->assertDontSee('Hasil penanganan BK')
            ->assertDontSee('Catatan bebas BK')
            ->assertDontSee('421/RHS/2026');
    }

    public function test_a_homeroom_teacher_cannot_open_a_student_of_another_rombel_by_setting_the_property(): void
    {
        $this->actingAs($this->akunWaliKelas($this->rombel));

        $this->halaman()->set('siswaId', $this->siswaLain->id)->assertForbidden();
    }

    public function test_a_homeroom_teacher_cannot_open_a_student_of_another_rombel_by_query_string(): void
    {
        $wali = $this->akunWaliKelas($this->rombel);

        $this->actingAs($wali)->get('/guru/profil-poin-siswa?siswa='.$this->siswaLain->id)->assertForbidden();
        $this->actingAs($wali)->get('/guru/profil-poin-siswa?siswa='.$this->siswa->id)->assertOk()->assertSee('Terlambat apel');
    }

    public function test_a_nonexistent_student_in_the_query_string_is_forbidden_like_a_student_without_access(): void
    {
        $this->actingAs($this->bk)->get('/guru/profil-poin-siswa?siswa=999999')->assertForbidden();
    }

    /**
     * Fixture: satu skorsing berlaku 23-27 November (catatan "Catatan
     * skorsing BK", dasar tahap 80) dan satu dibatalkan 2-4 November
     * (alasan "Alasan batal skorsing").
     */
    private function siapkanSkorsing(): void
    {
        $dasar = TindakLanjutPoin::query()->create([
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'tahap' => TahapPoin::Tahap80->value,
            'total_saat_tercapai' => 85,
            'tercapai_pada' => '2026-11-21',
            'status' => StatusTindakLanjut::Menunggu,
        ]);
        $service = app(SkorsingService::class);
        $batal = $service->catat($this->bk, ['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-02', 'tanggal_selesai' => '2026-11-04']);
        $service->batal($this->bk, $batal, 'Alasan batal skorsing');
        $service->catat($this->bk, ['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27', 'tindak_lanjut_poin_id' => $dasar->id, 'catatan' => 'Catatan skorsing BK']);
    }

    public function test_bk_and_the_principal_see_the_skorsing_section_with_note_basis_and_cancel_reason(): void
    {
        $this->siapkanSkorsing();

        foreach ([$this->bk, $this->akunKepalaSekolah()] as $akun) {
            $this->actingAs($akun);

            $this->halaman($this->siswa)
                ->assertSee('Skorsing')
                ->assertSee('23 Nov 2026')
                ->assertSee('27 Nov 2026')
                ->assertSee('Catatan skorsing BK')
                ->assertSee('Alasan batal skorsing')
                ->assertSee('Dibatalkan')
                ->assertSee('Dasar skorsing');
        }
    }

    public function test_a_homeroom_teacher_and_the_pembina_see_the_skorsing_facts_without_free_text(): void
    {
        $this->siapkanSkorsing();

        foreach ([$this->akunWaliKelas($this->rombel), $this->akunPembina()] as $akun) {
            $this->actingAs($akun);

            $this->halaman($this->siswa)
                ->assertSee('Skorsing')
                ->assertSee('23 Nov 2026')
                ->assertSee('27 Nov 2026')
                ->assertSee('Dibatalkan')
                ->assertDontSee('Catatan skorsing BK')
                ->assertDontSee('Alasan batal skorsing')
                ->assertDontSee('Dasar skorsing');
        }
    }

    public function test_a_student_without_skorsing_shows_an_empty_message(): void
    {
        $this->actingAs($this->bk);

        $this->halaman($this->siswa)->assertSee('Belum ada skorsing di tahun ajaran aktif.');
    }

    public function test_bk_and_the_pembina_may_open_any_student(): void
    {
        foreach ([$this->bk, $this->akunPembina()] as $akun) {
            $this->actingAs($akun)->get('/guru/profil-poin-siswa?siswa='.$this->siswaLain->id)->assertOk()->assertSee($this->siswaLain->user->name);
        }
    }
}
