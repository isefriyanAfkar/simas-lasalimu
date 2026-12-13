<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Models\WaliMurid;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * PoinSiswa: satu-satunya pembaca poin untuk tampilan, dengan penyaringan
 * baris rahasia menurut penonton. Fixture ditulis lewat PoinService. Hari ini
 * 26 November 2026. Siswa contoh punya satu pelanggaran rahasia 20 poin
 * (I.B.1) dan satu pelanggaran biasa 10 poin (I.A.1), total 30, tahap 25.
 */
class PoinSiswaTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        $this->aturan('I.B.1')->update(['poin' => 20]);
        $this->aturan('I.A.1')->update(['poin' => 10]);
        // Butir rahasia hanya boleh dicatat BK atau kepala sekolah.
        $this->service()->catatPelanggaran($this->akunGuruBk(), $this->siswa, $this->aturan('I.B.1'), '2026-11-20', 'Rahasia');
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-22', 'Biasa');
    }

    public function test_the_bk_teacher_sees_every_row_including_secrets(): void
    {
        $bk = $this->akunGuruBk();

        $this->assertTrue($this->pembaca()->bolehMelihat($bk, $this->siswa));
        $this->assertTrue($this->pembaca()->bolehMelihatRahasia($bk));
        $catatan = $this->pembaca()->catatan($bk, $this->siswa);
        $this->assertCount(2, $catatan);
        $this->assertSame([false, true], $catatan->pluck('rahasia')->all());
        $this->assertSame(
            ['total_pelanggaran' => 30, 'total_prestasi' => 0, 'tahap' => TahapPoin::Tahap25],
            $this->pembaca()->ringkasan($bk, $this->siswa),
        );
    }

    public function test_the_principal_who_is_not_bk_also_sees_secrets(): void
    {
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk);

        $this->assertTrue($this->pembaca()->bolehMelihatRahasia($kepala));
        $this->assertCount(2, $this->pembaca()->catatan($kepala, $this->siswa));
        $this->assertSame(30, $this->pembaca()->ringkasan($kepala, $this->siswa)['total_pelanggaran'] ?? null);
    }

    public function test_a_homeroom_teacher_sees_own_students_without_secret_rows_but_with_the_full_total(): void
    {
        $wali = $this->akunWaliKelas($this->rombel);

        $this->assertTrue($this->pembaca()->bolehMelihat($wali, $this->siswa));
        $this->assertFalse($this->pembaca()->bolehMelihatRahasia($wali));
        $catatan = $this->pembaca()->catatan($wali, $this->siswa);
        $this->assertCount(1, $catatan);
        $this->assertSame([false], $catatan->pluck('rahasia')->all());
        $this->assertSame(
            ['total_pelanggaran' => 30, 'total_prestasi' => 0, 'tahap' => TahapPoin::Tahap25],
            $this->pembaca()->ringkasan($wali, $this->siswa),
        );
    }

    public function test_a_homeroom_teacher_may_see_the_follow_ups_of_own_students(): void
    {
        $wali = $this->akunWaliKelas($this->rombel);

        $tindakLanjut = $this->pembaca()->tindakLanjut($wali, $this->siswa);

        $this->assertCount(1, $tindakLanjut);
        $this->assertSame(TahapPoin::Tahap25, $tindakLanjut[0]->tahap);
    }

    public function test_a_homeroom_teacher_cannot_see_students_of_another_rombel(): void
    {
        $rombelLain = Rombel::factory()->for($this->tahunAjaran)->create();
        $wali = $this->akunWaliKelas($rombelLain);

        $this->assertFalse($this->pembaca()->bolehMelihat($wali, $this->siswa));
        $this->assertCount(0, $this->pembaca()->catatan($wali, $this->siswa));
        $this->assertCount(0, $this->pembaca()->tindakLanjut($wali, $this->siswa));
        $this->assertNull($this->pembaca()->ringkasan($wali, $this->siswa));
    }

    public function test_a_homeroom_teacher_has_no_access_for_a_school_year_that_is_not_active(): void
    {
        $wali = $this->akunWaliKelas($this->rombel);
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        // Fixture: catatan dan tindak lanjut dipindah ke tahun ajaran lain.
        CatatanPoin::query()->update(['tahun_ajaran_id' => $tahunLain->id]);
        TindakLanjutPoin::query()->update(['tahun_ajaran_id' => $tahunLain->id]);

        $this->assertFalse($this->pembaca()->bolehMelihat($wali, $this->siswa, $tahunLain));
        $this->assertNull($this->pembaca()->ringkasan($wali, $this->siswa, $tahunLain));
        $this->assertCount(0, $this->pembaca()->catatan($wali, $this->siswa, $tahunLain));
        $this->assertCount(0, $this->pembaca()->tindakLanjut($wali, $this->siswa, $tahunLain));
    }

    public function test_a_homeroom_teacher_asking_for_the_active_year_explicitly_still_has_access(): void
    {
        $wali = $this->akunWaliKelas($this->rombel);

        $this->assertTrue($this->pembaca()->bolehMelihat($wali, $this->siswa, $this->tahunAjaran));
        $this->assertCount(1, $this->pembaca()->catatan($wali, $this->siswa, $this->tahunAjaran));
        $this->assertCount(1, $this->pembaca()->tindakLanjut($wali, $this->siswa, $this->tahunAjaran));
        $this->assertSame(30, $this->pembaca()->ringkasan($wali, $this->siswa, $this->tahunAjaran)['total_pelanggaran'] ?? null);
    }

    public function test_other_viewers_keep_their_access_for_a_school_year_that_is_not_active(): void
    {
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        $operator = User::factory()->operator()->create();
        $pembina = $this->akunGuru();
        $this->aturPengaturan(pembina: $pembina->ptk);

        foreach ([$this->akunGuruBk(), $operator, $pembina] as $penonton) {
            $this->assertTrue($this->pembaca()->bolehMelihat($penonton, $this->siswa, $tahunLain));
            $this->assertNotNull($this->pembaca()->ringkasan($penonton, $this->siswa, $tahunLain));
        }
    }

    public function test_follow_up_columns_for_a_viewer_who_may_not_see_secrets_exclude_free_text(): void
    {
        $bebasan = ['hasil', 'catatan', 'nomor_surat', 'alasan_gugur', 'total_saat_tercapai', 'ditangani_oleh', 'gugur_pada'];
        $wali = $this->akunWaliKelas($this->rombel);
        $operator = User::factory()->operator()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $pembina = $this->akunGuru();
        $this->aturPengaturan(pembina: $pembina->ptk);
        // Fixture: kolom teks bebas BK diisi supaya terlihat kalau bocor.
        TindakLanjutPoin::query()->update(['hasil' => 'Hasil rahasia', 'catatan' => 'Rincian rahasia', 'nomor_surat' => '12/BK']);

        foreach ([$wali, $operator, $superAdmin, $pembina] as $penonton) {
            $baris = $this->pembaca()->tindakLanjut($penonton, $this->siswa);
            $this->assertCount(1, $baris);
            $atribut = array_keys($baris[0]->getAttributes());
            foreach ($bebasan as $kolom) {
                $this->assertNotContains($kolom, $atribut, "Kolom {$kolom} tidak boleh dimuat untuk penonton tanpa hak rahasia.");
            }
            foreach (['id', 'siswa_id', 'tahun_ajaran_id', 'tahap', 'status', 'tercapai_pada', 'tanggal_tindakan'] as $kolom) {
                $this->assertContains($kolom, $atribut);
            }
            $this->assertSame(TahapPoin::Tahap25, $baris[0]->tahap);
        }
    }

    public function test_the_bk_teacher_and_the_principal_get_every_follow_up_column(): void
    {
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk);
        TindakLanjutPoin::query()->update(['hasil' => 'Hasil rahasia', 'catatan' => 'Rincian rahasia']);

        foreach ([$this->akunGuruBk(), $kepala] as $penonton) {
            $atribut = array_keys($this->pembaca()->tindakLanjut($penonton, $this->siswa)[0]->getAttributes());
            foreach (['hasil', 'catatan', 'nomor_surat', 'alasan_gugur', 'total_saat_tercapai', 'ditangani_oleh', 'gugur_pada'] as $kolom) {
                $this->assertContains($kolom, $atribut);
            }
        }
    }

    /**
     * Fixture untuk queryCatatan: dua siswa di dua rombel, satu prestasi tiap
     * siswa, ditambah baris setUp (satu rahasia dan satu biasa untuk siswa contoh).
     *
     * @return array{siswaLain: Siswa, rombelLain: Rombel}
     */
    private function siapkanQueryCatatan(): array
    {
        $rombelLain = Rombel::factory()->for($this->tahunAjaran)->create();
        $siswaLain = Siswa::factory()->create();
        PenempatanRombel::factory()->for($siswaLain)->for($rombelLain)->create();
        $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.1'), '2026-11-23', null);
        $this->service()->catatPrestasi($this->pelaku, $siswaLain, $this->aturan('P.2'), '2026-11-24', null);
        $this->service()->catatPelanggaran($this->pelaku, $siswaLain, $this->aturan('I.A.2'), '2026-11-24', null);

        return ['siswaLain' => $siswaLain, 'rombelLain' => $rombelLain];
    }

    public function test_the_catatan_query_gives_the_bk_teacher_and_the_principal_every_row_including_secrets(): void
    {
        $this->siapkanQueryCatatan();
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk);

        foreach ([$this->akunGuruBk(), $kepala] as $penonton) {
            $this->assertSame(5, $this->pembaca()->queryCatatan($penonton)->count());
            $this->assertSame(2, $this->pembaca()->queryCatatan($penonton, JenisPoin::Prestasi)->count());
            $this->assertSame(3, $this->pembaca()->queryCatatan($penonton, JenisPoin::Pelanggaran)->count());
        }
    }

    public function test_the_catatan_query_never_returns_secret_rows_to_operator_super_admin_and_pembina(): void
    {
        $this->siapkanQueryCatatan();
        $pembina = $this->akunGuru();
        $this->aturPengaturan(pembina: $pembina->ptk);

        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create(), $pembina] as $penonton) {
            $this->assertSame(4, $this->pembaca()->queryCatatan($penonton)->count());
            $this->assertSame(0, $this->pembaca()->queryCatatan($penonton)->where('rahasia', true)->count());
            $this->assertSame(2, $this->pembaca()->queryCatatan($penonton, JenisPoin::Prestasi)->count());
        }
    }

    public function test_the_catatan_query_gives_a_homeroom_teacher_only_the_own_students_without_secrets(): void
    {
        $lain = $this->siapkanQueryCatatan();
        $wali = $this->akunWaliKelas($this->rombel);
        $waliLain = $this->akunWaliKelas($lain['rombelLain']);

        $this->assertSame(['2026-11-23', '2026-11-22'], $this->pembaca()->queryCatatan($wali)->orderByDesc('tanggal')->get()->map(fn (CatatanPoin $baris): string => $baris->tanggal->toDateString())->all());
        $this->assertSame(0, $this->pembaca()->queryCatatan($wali)->where('siswa_id', $lain['siswaLain']->id)->count());
        $this->assertSame(1, $this->pembaca()->queryCatatan($wali, JenisPoin::Prestasi)->count());
        $this->assertSame(2, $this->pembaca()->queryCatatan($waliLain)->count());
    }

    public function test_the_catatan_query_is_empty_for_viewers_without_a_right(): void
    {
        $this->siapkanQueryCatatan();
        $akunWali = WaliMurid::factory()->create()->user;

        foreach ([$this->akunGuru(), $this->siswa->user, $akunWali] as $penonton) {
            $this->assertSame(0, $this->pembaca()->queryCatatan($penonton)->count());
            $this->assertSame(0, $this->pembaca()->queryCatatan($penonton, JenisPoin::Prestasi)->count());
        }
    }

    public function test_the_catatan_query_covers_only_the_active_year_and_keeps_cancelled_rows(): void
    {
        $this->siapkanQueryCatatan();
        $bk = $this->akunGuruBk();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        CatatanPoin::query()->where('rahasia', false)->where('jenis', 'pelanggaran')->update(['tahun_ajaran_id' => $tahunLain->id]);
        $prestasi = $this->pembaca()->queryCatatan($bk, JenisPoin::Prestasi)->first();
        $this->service()->batal($this->pelaku, $prestasi, 'Salah catat');

        $this->assertSame(3, $this->pembaca()->queryCatatan($bk)->count());
        $this->assertSame(1, $this->pembaca()->queryCatatan($bk)->whereNotNull('dibatalkan_pada')->count());
    }

    public function test_the_catatan_query_gives_the_same_rows_as_catatan_for_each_viewer(): void
    {
        $this->siapkanQueryCatatan();
        $wali = $this->akunWaliKelas($this->rombel);
        $operator = User::factory()->operator()->create();

        foreach ([$this->akunGuruBk(), $wali, $operator] as $penonton) {
            $dariQuery = $this->pembaca()->queryCatatan($penonton)->where('siswa_id', $this->siswa->id)->orderBy('id')->pluck('id')->all();
            $dariCatatan = $this->pembaca()->catatan($penonton, $this->siswa)->pluck('id')->sort()->values()->all();

            $this->assertSame($dariCatatan, $dariQuery);
        }
    }

    public function test_a_homeroom_teacher_sees_rows_recorded_while_the_student_was_in_another_rombel(): void
    {
        $rombelLama = Rombel::factory()->for($this->tahunAjaran)->create();
        // Fixture: catatan dicatat saat siswa masih di rombel lama; rombelnya disalin saat dicatat.
        CatatanPoin::query()->update(['rombel_id' => $rombelLama->id]);
        $wali = $this->akunWaliKelas($this->rombel);

        $this->assertCount(1, $this->pembaca()->catatan($wali, $this->siswa));
    }

    public function test_super_admin_without_a_ptk_sees_all_students_but_never_the_secret_rows(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->assertTrue($admin->can('anything-at-all'), 'Gate::before membuka semua izin.');
        $this->assertTrue($this->pembaca()->bolehMelihat($admin, $this->siswa));
        $this->assertFalse($this->pembaca()->bolehMelihatRahasia($admin));
        $this->assertCount(1, $this->pembaca()->catatan($admin, $this->siswa));
        $this->assertSame(30, $this->pembaca()->ringkasan($admin, $this->siswa)['total_pelanggaran'] ?? null);
        $this->assertCount(1, $this->pembaca()->tindakLanjut($admin, $this->siswa));
    }

    public function test_an_operator_sees_all_students_but_never_the_secret_rows(): void
    {
        $operator = User::factory()->operator()->create();

        $this->assertTrue($this->pembaca()->bolehMelihat($operator, $this->siswa));
        $this->assertFalse($this->pembaca()->bolehMelihatRahasia($operator));
        $this->assertCount(1, $this->pembaca()->catatan($operator, $this->siswa));
        $this->assertSame(
            ['total_pelanggaran' => 30, 'total_prestasi' => 0, 'tahap' => TahapPoin::Tahap25],
            $this->pembaca()->ringkasan($operator, $this->siswa),
        );
    }

    public function test_a_super_admin_or_operator_who_is_also_a_bk_teacher_or_principal_gets_that_right(): void
    {
        $admin = $this->akunGuruBk();
        $admin->assignRole('super_admin');
        $operator = $this->akunGuru();
        $operator->assignRole('operator');
        $this->aturPengaturan(kepala: $operator->ptk);

        $this->assertCount(2, $this->pembaca()->catatan($admin, $this->siswa));
        $this->assertCount(2, $this->pembaca()->catatan($operator, $this->siswa));
    }

    public function test_a_pembina_sees_all_students_without_secret_rows(): void
    {
        $pembina = $this->akunGuru();
        $this->aturPengaturan(pembina: $pembina->ptk);

        $this->assertTrue($this->pembaca()->bolehMelihat($pembina, $this->siswa));
        $this->assertFalse($this->pembaca()->bolehMelihatRahasia($pembina));
        $this->assertCount(1, $this->pembaca()->catatan($pembina, $this->siswa));
        $this->assertSame(30, $this->pembaca()->ringkasan($pembina, $this->siswa)['total_pelanggaran'] ?? null);
    }

    public function test_an_ordinary_teacher_cannot_see_the_student(): void
    {
        $guru = $this->akunGuru();

        $this->assertFalse($this->pembaca()->bolehMelihat($guru, $this->siswa));
        $this->assertFalse($this->pembaca()->bolehMelihatRahasia($guru));
        $this->assertCount(0, $this->pembaca()->catatan($guru, $this->siswa));
        $this->assertCount(0, $this->pembaca()->tindakLanjut($guru, $this->siswa));
        $this->assertNull($this->pembaca()->ringkasan($guru, $this->siswa));
    }

    public function test_student_and_guardian_accounts_cannot_see_anything(): void
    {
        $akunSiswa = $this->siswa->user;
        $akunWali = WaliMurid::factory()->create()->user;

        foreach ([$akunSiswa, $akunWali] as $akun) {
            $this->assertFalse($this->pembaca()->bolehMelihat($akun, $this->siswa));
            $this->assertFalse($this->pembaca()->bolehMelihatRahasia($akun));
            $this->assertCount(0, $this->pembaca()->catatan($akun, $this->siswa));
            $this->assertCount(0, $this->pembaca()->tindakLanjut($akun, $this->siswa));
            $this->assertNull($this->pembaca()->ringkasan($akun, $this->siswa));
        }
    }

    public function test_rows_of_another_school_year_are_not_part_of_the_active_year(): void
    {
        $bk = $this->akunGuruBk();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        // Fixture: satu catatan dipindah ke tahun ajaran lain (PoinService hanya menulis di tahun aktif).
        CatatanPoin::query()->where('rahasia', false)->update(['tahun_ajaran_id' => $tahunLain->id]);

        $this->assertSame([true], $this->pembaca()->catatan($bk, $this->siswa)->pluck('rahasia')->all());
        $this->assertSame([false], $this->pembaca()->catatan($bk, $this->siswa, $tahunLain)->pluck('rahasia')->all());
        $this->assertSame(
            ['total_pelanggaran' => 0, 'total_prestasi' => 0, 'tahap' => null],
            $this->pembaca()->ringkasan($bk, $this->siswa, $tahunLain),
        );
    }

    public function test_cancelled_rows_are_included_and_marked_newest_first(): void
    {
        $bk = $this->akunGuruBk();
        $biasa = CatatanPoin::query()->where('rahasia', false)->get();
        $this->assertCount(1, $biasa);
        $this->service()->batal($bk, $biasa[0], 'Salah catat');

        $catatan = $this->pembaca()->catatan($bk, $this->siswa);

        $this->assertSame(['2026-11-22', '2026-11-20'], $catatan->map(fn (CatatanPoin $baris): string => $baris->tanggal->toDateString())->all());
        $this->assertSame([true, false], $catatan->map(fn (CatatanPoin $baris): bool => $baris->dibatalkan())->all());
        $this->assertSame(20, $this->pembaca()->ringkasan($bk, $this->siswa)['total_pelanggaran'] ?? null);
    }

    public function test_rule_and_category_are_loaded_for_the_returned_rows(): void
    {
        $bk = $this->akunGuruBk();

        $catatan = $this->pembaca()->catatan($bk, $this->siswa);

        $this->assertCount(2, $catatan);
        foreach ($catatan as $baris) {
            $this->assertTrue($baris->relationLoaded('aturan'));
            $this->assertTrue($baris->aturan->relationLoaded('kategori'));
        }
    }

    public function test_no_summary_row_gives_zeros_and_no_tier(): void
    {
        $bk = $this->akunGuruBk();
        $siswaBaru = $this->siswaBaru();

        $this->assertSame(
            ['total_pelanggaran' => 0, 'total_prestasi' => 0, 'tahap' => null],
            $this->pembaca()->ringkasan($bk, $siswaBaru),
        );
        $this->assertCount(0, $this->pembaca()->catatan($bk, $siswaBaru));
    }

    public function test_follow_ups_are_returned_for_the_requested_year_only(): void
    {
        $bk = $this->akunGuruBk();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);

        $this->assertCount(1, $this->pembaca()->tindakLanjut($bk, $this->siswa));
        $this->assertCount(0, $this->pembaca()->tindakLanjut($bk, $this->siswa, $tahunLain));
        $this->assertSame(StatusTindakLanjut::Menunggu, $this->pembaca()->tindakLanjut($bk, $this->siswa)[0]->status);
    }

    public function test_who_may_open_the_student_point_profile(): void
    {
        $pembina = $this->akunGuru();
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk, pembina: $pembina->ptk);
        $wali = $this->akunWaliKelas($this->rombel);

        foreach ([$this->akunGuruBk(), $kepala, $pembina, $wali] as $akun) {
            $this->assertTrue($this->pembaca()->bolehMembukaProfil($akun));
        }

        foreach ([$this->akunGuru(), $this->siswa->user, WaliMurid::factory()->create()->user, User::factory()->create()] as $akun) {
            $this->assertFalse($this->pembaca()->bolehMembukaProfil($akun));
        }
    }

    public function test_the_follow_up_query_for_the_active_year_is_only_for_those_who_may_see_secrets(): void
    {
        $bk = $this->akunGuruBk();
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk, pembina: ($pembina = $this->akunGuru())->ptk);
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        $lain = TindakLanjutPoin::query()->create(['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $tahunLain->id, 'tahap' => TahapPoin::Tahap25, 'total_saat_tercapai' => 25, 'tercapai_pada' => now(), 'status' => StatusTindakLanjut::Menunggu]);
        $aktif = TindakLanjutPoin::query()->where('tahun_ajaran_id', $this->tahunAjaran->id)->sole();

        $this->assertSame([$aktif->id], $this->pembaca()->queryTindakLanjut($bk)->pluck('id')->all());
        $this->assertSame([$aktif->id], $this->pembaca()->queryTindakLanjut($kepala)->pluck('id')->all());
        $this->assertNotContains($lain->id, $this->pembaca()->queryTindakLanjut($bk)->pluck('id')->all());
        $this->assertArrayHasKey('hasil', $this->pembaca()->queryTindakLanjut($bk)->first()?->getAttributes() ?? []);

        foreach ([$pembina, $this->akunWaliKelas($this->rombel), User::factory()->operator()->create(), User::factory()->superAdmin()->create(), $this->akunGuru()] as $akun) {
            $this->assertSame([], $this->pembaca()->queryTindakLanjut($akun)->pluck('id')->all());
        }
    }

    public function test_the_follow_up_query_can_be_narrowed_by_status(): void
    {
        $bk = $this->akunGuruBk();
        $tugas = TindakLanjutPoin::query()->sole();

        $this->assertCount(1, $this->pembaca()->queryTindakLanjut($bk, StatusTindakLanjut::Menunggu)->get());
        $this->assertCount(0, $this->pembaca()->queryTindakLanjut($bk, StatusTindakLanjut::Selesai)->get());

        $tugas->update(['status' => StatusTindakLanjut::Selesai]);

        $this->assertCount(0, $this->pembaca()->queryTindakLanjut($bk, StatusTindakLanjut::Menunggu)->get());
        $this->assertCount(1, $this->pembaca()->queryTindakLanjut($bk, StatusTindakLanjut::Selesai)->get());
        $this->assertCount(1, $this->pembaca()->queryTindakLanjut($bk)->get());
    }

    public function test_the_active_opening_balance_is_read_for_viewers_who_may_see_the_student(): void
    {
        $saldo = $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 15, 'Dari aplikasi lama');
        $operator = User::factory()->operator()->create();
        $bk = $this->akunGuruBk();

        $this->assertSame($saldo->id, $this->pembaca()->saldoAwalAktif($operator, $this->siswa)?->id);
        $this->assertSame($saldo->id, $this->pembaca()->saldoAwalAktif($bk, $this->siswa)?->id);
        $this->assertSame(15, $this->pembaca()->saldoAwalAktif($operator, $this->siswa)?->poin);
        $this->assertNull($this->pembaca()->saldoAwalAktif($operator, $this->siswaBaru()));
    }

    public function test_a_cancelled_opening_balance_or_another_year_is_not_active(): void
    {
        $operator = User::factory()->operator()->create();
        $saldo = $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 15, 'Dari aplikasi lama');
        $this->assertNotNull($this->pembaca()->saldoAwalAktif($operator, $this->siswa));

        $this->service()->batal($operator, $saldo, 'Salah');
        $this->assertNull($this->pembaca()->saldoAwalAktif($operator, $this->siswa));

        $lain = $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 9, 'Lagi');
        $lain->update(['tahun_ajaran_id' => TahunAjaran::factory()->create(['status_aktif' => false])->id]);
        $this->assertNull($this->pembaca()->saldoAwalAktif($operator, $this->siswa));
    }

    public function test_the_opening_balance_is_not_read_for_a_viewer_without_a_right(): void
    {
        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 15, 'Dari aplikasi lama');

        $this->assertNull($this->pembaca()->saldoAwalAktif($this->akunGuru(), $this->siswa));
    }

    /**
     * Arsitektur: tabel dan model poin hanya disentuh di file yang diizinkan.
     * Tampilan membaca lewat PoinSiswa.
     */
    public function test_poin_tables_and_models_are_only_touched_in_allowed_files(): void
    {
        $diizinkan = [
            'app/Domains/Kesiswaan/Models/',
            'app/Domains/Kesiswaan/Services/PoinService.php',
            'app/Domains/Kesiswaan/Services/TahapanPoin.php',
            'app/Domains/Kesiswaan/Services/TindakLanjutService.php',
            'app/Domains/Kesiswaan/Services/SkorsingService.php',
            'app/Domains/Kesiswaan/Services/PoinSiswa.php',
            'app/Domains/Academic/Services/TahunAjaranService.php',
            'app/Domains/Academic/Services/RombelService.php',
        ];
        $pola = '/\b(?:catatan_poin|ringkasan_poin|tindak_lanjut_poin)\b|\b(?:CatatanPoin|RingkasanPoin|TindakLanjutPoin)::(?!class\b)/';
        $pelanggar = [];

        foreach (File::allFiles(base_path('app')) as $berkas) {
            $relatif = str_replace('\\', '/', substr($berkas->getPathname(), strlen(base_path()) + 1));

            if (preg_match($pola, $berkas->getContents()) !== 1) {
                continue;
            }

            $boleh = false;
            foreach ($diizinkan as $awalan) {
                if (str_starts_with($relatif, $awalan)) {
                    $boleh = true;
                }
            }

            if (! $boleh) {
                $pelanggar[] = $relatif;
            }
        }

        $this->assertSame([], $pelanggar, 'Poin dibaca lewat PoinSiswa, ditulis lewat PoinService.');
    }

    /**
     * Arsitektur: tabel dan model skorsing hanya disentuh di file yang
     * diizinkan. SkorsingService satu-satunya penulis; TahunAjaranService
     * dan RombelService hanya menghitung pemakaian sebelum menghapus.
     */
    public function test_skorsing_table_and_model_are_only_touched_in_allowed_files(): void
    {
        $diizinkan = [
            'app/Domains/Kesiswaan/Models/',
            'app/Domains/Kesiswaan/Services/SkorsingService.php',
            'app/Domains/Kesiswaan/Services/SkorsingPresensiDariKesiswaan.php',
            'app/Domains/Academic/Services/TahunAjaranService.php',
            'app/Domains/Academic/Services/RombelService.php',
        ];
        $pola = '/\bskorsing_siswa\b|\bSkorsingSiswa\b/';
        $pelanggar = [];

        foreach (File::allFiles(base_path('app')) as $berkas) {
            $relatif = str_replace('\\', '/', substr($berkas->getPathname(), strlen(base_path()) + 1));

            if (preg_match($pola, $berkas->getContents()) !== 1) {
                continue;
            }

            $boleh = false;
            foreach ($diizinkan as $awalan) {
                if (str_starts_with($relatif, $awalan)) {
                    $boleh = true;
                }
            }

            if (! $boleh) {
                $pelanggar[] = $relatif;
            }
        }

        $this->assertSame([], $pelanggar, 'Skorsing ditulis lewat SkorsingService.');
    }

    private function pembaca(): PoinSiswa
    {
        return app(PoinSiswa::class);
    }

    private function akunWaliKelas(Rombel $rombel): User
    {
        $akun = $this->akunGuru();
        app(WaliKelasService::class)->tetapkan($this->pelaku, $rombel, ['ptk_id' => $akun->ptk->id, 'tanggal_mulai' => '2026-07-13']);

        return $akun;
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
