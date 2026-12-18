<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\Kesiswaan\Services\TindakLanjutService;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\ProfilPoinSiswa;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_without_a_chosen_student_the_page_shows_the_student_list(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->assertCanSeeTableRecords([$this->siswa, $this->siswaLain])
            ->assertSee($this->siswa->nis)
            ->assertSee($this->siswa->user->name)
            ->assertSee($this->rombel->nama)
            ->assertSee('Tahap 25 poin')
            ->assertSee('Belum ada tahap')
            ->assertDontSee('Catatan poin');
    }

    public function test_the_list_shows_totals_of_the_student_with_zero_for_a_student_without_notes(): void
    {
        $this->actingAs($this->bk);

        $halaman = $this->halaman();
        $halaman->assertTableColumnStateSet('total_pelanggaran', 30, $this->siswa)
            ->assertTableColumnStateSet('total_prestasi', 0, $this->siswa)
            ->assertTableColumnStateSet('total_pelanggaran', 0, $this->siswaLain)
            ->assertTableColumnStateSet('rombel', $this->rombelLain->nama, $this->siswaLain)
            ->assertTableColumnStateSet('tahap', 'Belum ada tahap', $this->siswaLain);
        $this->assertSame([$this->siswa->id, $this->siswaLain->id], $halaman->instance()->getTableRecords()->pluck('id')->all());
    }

    public function test_a_homeroom_teacher_sees_only_the_students_of_the_own_rombel_in_the_list(): void
    {
        $this->actingAs($this->akunWaliKelas($this->rombel));

        $this->halaman()
            ->assertCanSeeTableRecords([$this->siswa])
            ->assertCanNotSeeTableRecords([$this->siswaLain]);
    }

    public function test_the_list_can_be_filtered_by_rombel_and_by_stage(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->filterTable('rombel', $this->rombelLain->id)
            ->assertCanSeeTableRecords([$this->siswaLain])
            ->assertCanNotSeeTableRecords([$this->siswa])
            ->resetTableFilters()
            ->filterTable('tahap', '25')
            ->assertCanSeeTableRecords([$this->siswa])
            ->assertCanNotSeeTableRecords([$this->siswaLain])
            ->resetTableFilters()
            ->filterTable('tahap', 'belum')
            ->assertCanSeeTableRecords([$this->siswaLain])
            ->assertCanNotSeeTableRecords([$this->siswa]);
    }

    public function test_the_list_can_be_searched_by_name_and_by_nis(): void
    {
        $this->actingAs($this->bk);

        $this->halaman()
            ->searchTable($this->siswaLain->nis)
            ->assertCanSeeTableRecords([$this->siswaLain])
            ->assertCanNotSeeTableRecords([$this->siswa])
            ->searchTable($this->siswa->user->name)
            ->assertCanSeeTableRecords([$this->siswa])
            ->assertCanNotSeeTableRecords([$this->siswaLain]);
    }

    public function test_a_row_links_to_the_profile_of_the_student(): void
    {
        $this->actingAs($this->bk);

        $halaman = $this->halaman();

        $this->assertSame(ProfilPoinSiswa::getUrl(['siswa' => $this->siswa->id]), $halaman->instance()->getTable()->getRecordUrl($this->siswa));
        $this->actingAs($this->bk)->get('/guru/profil-poin-siswa?siswa='.$this->siswa->id)->assertOk()->assertSee('Kembali ke daftar');
    }

    public function test_the_list_does_not_run_more_queries_when_there_are_more_students(): void
    {
        $this->actingAs($this->bk);
        $this->tambahSiswaBerpoin(2);
        $sedikit = $this->jumlahQueryDaftar();
        $this->tambahSiswaBerpoin(7);

        $banyak = $this->jumlahQueryDaftar();

        $this->assertSame($sedikit, $banyak);
    }

    private function tambahSiswaBerpoin(int $jumlah): void
    {
        for ($i = 0; $i < $jumlah; $i++) {
            $siswa = Siswa::factory()->create();
            PenempatanRombel::factory()->for($siswa)->for($i % 2 === 0 ? $this->rombel : $this->rombelLain)->create();
            $this->service()->catatPelanggaran($this->bk, $siswa, $this->aturan('I.A.1'), '2026-11-22', 'Biasa');
        }
    }

    private function jumlahQueryDaftar(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->halaman()->assertSuccessful();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_the_note_about_secret_rows_shows_in_the_list_and_profile_for_the_pembina_and_homeroom_teacher_but_not_for_bk_and_principal(): void
    {
        $keterangan = 'Total termasuk catatan yang hanya dapat dilihat BK dan kepala sekolah.';

        foreach ([$this->akunPembina(), $this->akunWaliKelas($this->rombel)] as $akun) {
            $this->actingAs($akun);
            $this->halaman()->assertSee($keterangan);
            $this->halaman($this->siswa)->assertSee($keterangan);
        }

        foreach ([$this->bk, $this->akunKepalaSekolah()] as $akun) {
            $this->actingAs($akun);
            $this->halaman()->assertDontSee($keterangan);
            $this->halaman($this->siswa)->assertDontSee($keterangan);
        }
    }

    public function test_the_homeroom_only_note_shows_for_a_homeroom_teacher_and_not_for_bk_or_the_pembina(): void
    {
        $keterangan = 'Wali kelas hanya melihat siswa rombelnya.';

        $this->actingAs($this->akunWaliKelas($this->rombel));
        $this->halaman()->assertSee($keterangan);

        foreach ([$this->bk, $this->akunPembina()] as $akun) {
            $this->actingAs($akun);
            $this->halaman()->assertDontSee($keterangan);
        }
    }

    public function test_the_profile_links_back_to_the_list(): void
    {
        $this->actingAs($this->bk);

        $this->halaman($this->siswa)->assertSee('Kembali ke daftar')->assertSee(ProfilPoinSiswa::getUrl());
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

    /**
     * @return array<string, array{string}>
     */
    public static function perananPanelYangBukanPeranKesiswaan(): array
    {
        return ['operator' => [Peran::Operator->value], 'super admin' => [Peran::SuperAdmin->value]];
    }

    #[DataProvider('perananPanelYangBukanPeranKesiswaan')]
    public function test_a_panel_role_that_is_also_a_homeroom_teacher_sees_only_the_own_rombel(string $peran): void
    {
        $akun = $this->akunWaliKelas($this->rombel);
        $akun->assignRole($peran);
        $this->actingAs($akun);

        $this->halaman()
            ->assertCanSeeTableRecords([$this->siswa])
            ->assertCanNotSeeTableRecords([$this->siswaLain])
            ->searchTable($this->siswaLain->nis)
            ->assertCanNotSeeTableRecords([$this->siswaLain]);
        $this->halaman()->set('siswaId', $this->siswaLain->id)->assertForbidden();
        $this->actingAs($akun)->get('/guru/profil-poin-siswa?siswa='.$this->siswaLain->id)->assertForbidden();
        $this->actingAs($akun)->get('/guru/profil-poin-siswa?siswa='.$this->siswa->id)->assertOk()->assertSee('Terlambat apel')->assertDontSee('Rincian rahasia');
    }

    public function test_an_operator_who_is_also_the_pembina_sees_every_student_without_secret_rows(): void
    {
        $akun = $this->akunPembina();
        $akun->assignRole(Peran::Operator->value);
        $this->actingAs($akun);

        $this->halaman()->assertCanSeeTableRecords([$this->siswa, $this->siswaLain]);
        $this->halaman($this->siswa)->assertSee('Terlambat apel')->assertDontSee('Rincian rahasia');
    }

    public function test_an_operator_who_is_also_bk_sees_every_student_with_secret_rows(): void
    {
        $akun = $this->akunGuruBk();
        $akun->assignRole(Peran::Operator->value);
        $this->actingAs($akun);

        $this->halaman()->assertCanSeeTableRecords([$this->siswa, $this->siswaLain]);
        $this->halaman($this->siswa)->assertSee('Rincian rahasia');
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

    #[DataProvider('perananPanelYangBukanPeranKesiswaan')]
    public function test_a_panel_role_that_is_also_a_homeroom_teacher_sees_the_skorsing_facts_of_the_own_rombel_without_free_text(string $peran): void
    {
        $this->siapkanSkorsing();
        $akun = $this->akunWaliKelas($this->rombel);
        $akun->assignRole($peran);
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
