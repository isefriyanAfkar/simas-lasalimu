<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Enums\StatusSiswa;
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
            'app/Domains/Kesiswaan/Services/PoinSiswa.php',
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

    /**
     * Fixture skorsing: dasar tahap 80 dibuat langsung (Service poin hanya
     * membuatnya dari total), skorsing aktif 23-27 November dan skorsing
     * dibatalkan 2-4 November, keduanya lewat SkorsingService oleh BK.
     *
     * @return array{aktif: SkorsingSiswa, batal: SkorsingSiswa, dasar: TindakLanjutPoin}
     */
    private function siapkanSkorsing(): array
    {
        $bk = $this->akunGuruBk();
        $dasar = TindakLanjutPoin::query()->create([
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'tahap' => TahapPoin::Tahap80->value,
            'total_saat_tercapai' => 85,
            'tercapai_pada' => '2026-11-21',
            'status' => StatusTindakLanjut::Menunggu,
        ]);
        $service = app(SkorsingService::class);
        $batal = $service->catat($bk, ['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-02', 'tanggal_selesai' => '2026-11-04', 'catatan' => 'Catatan salah']);
        $service->batal($bk, $batal, 'Alasan batal rahasia');
        $aktif = $service->catat($bk, ['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27', 'tindak_lanjut_poin_id' => $dasar->id, 'catatan' => 'Catatan bebas BK']);

        return ['aktif' => $aktif, 'batal' => $batal->fresh(), 'dasar' => $dasar];
    }

    public function test_the_bk_teacher_and_the_principal_see_skorsing_with_basis_note_and_cancel_reason(): void
    {
        $fixture = $this->siapkanSkorsing();
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk);

        foreach ([$this->akunGuruBk(), $kepala] as $penonton) {
            $daftar = $this->pembaca()->skorsing($this->siswa, $penonton);

            $this->assertSame([$fixture['aktif']->id, $fixture['batal']->id], $daftar->pluck('id')->all());
            $aktif = $daftar[0];
            $this->assertSame('2026-11-23', $aktif->tanggal_mulai->toDateString());
            $this->assertSame('2026-11-27', $aktif->tanggal_selesai->toDateString());
            $this->assertSame($this->rombel->nama, $aktif->rombel->nama);
            $this->assertNull($aktif->dibatalkan_pada);
            $this->assertSame('Catatan bebas BK', $aktif->catatan);
            $this->assertSame(TahapPoin::Tahap80, $aktif->tindakLanjut?->tahap);
            $this->assertNotNull($daftar[1]->dibatalkan_pada);
            $this->assertSame('Alasan batal rahasia', $daftar[1]->alasan_batal);
        }
    }

    public function test_a_homeroom_teacher_sees_the_skorsing_facts_and_dates_without_free_text(): void
    {
        $fixture = $this->siapkanSkorsing();
        $wali = $this->akunWaliKelas($this->rombel);

        $daftar = $this->pembaca()->skorsing($this->siswa, $wali);

        $this->assertSame([$fixture['aktif']->id, $fixture['batal']->id], $daftar->pluck('id')->all());
        $this->assertSame('2026-11-23', $daftar[0]->tanggal_mulai->toDateString());
        $this->assertSame('2026-11-27', $daftar[0]->tanggal_selesai->toDateString());
        $this->assertSame($this->rombel->nama, $daftar[0]->rombel->nama);
        $this->assertNotNull($daftar[1]->dibatalkan_pada);
        foreach ($daftar as $baris) {
            $this->assertArrayNotHasKey('catatan', $baris->getAttributes());
            $this->assertArrayNotHasKey('alasan_batal', $baris->getAttributes());
            $this->assertArrayNotHasKey('tindak_lanjut_poin_id', $baris->getAttributes());
            $this->assertArrayNotHasKey('dicatat_oleh', $baris->getAttributes());
            $this->assertArrayNotHasKey('dibatalkan_oleh', $baris->getAttributes());
        }
    }

    public function test_the_pembina_sees_the_skorsing_without_free_text(): void
    {
        $this->siapkanSkorsing();
        $pembina = $this->akunGuru();
        $this->aturPengaturan(pembina: $pembina->ptk);

        $daftar = $this->pembaca()->skorsing($this->siswa, $pembina);

        $this->assertCount(2, $daftar);
        $this->assertArrayNotHasKey('catatan', $daftar[0]->getAttributes());
        $this->assertArrayNotHasKey('alasan_batal', $daftar[1]->getAttributes());
    }

    public function test_a_homeroom_teacher_of_another_rombel_gets_no_skorsing(): void
    {
        $this->siapkanSkorsing();
        $wali = $this->akunWaliKelas(Rombel::factory()->for($this->tahunAjaran)->create());

        $this->assertCount(0, $this->pembaca()->skorsing($this->siswa, $wali));
    }

    public function test_an_ordinary_teacher_operator_and_super_admin_get_no_skorsing(): void
    {
        $this->siapkanSkorsing();

        foreach ([$this->akunGuru(), User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $penonton) {
            $this->assertCount(0, $this->pembaca()->skorsing($this->siswa, $penonton));
        }
    }

    public function test_skorsing_can_be_asked_for_one_school_year_and_a_homeroom_teacher_only_gets_the_active_one(): void
    {
        $fixture = $this->siapkanSkorsing();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        $wali = $this->akunWaliKelas($this->rombel);

        $this->assertCount(2, $this->pembaca()->skorsing($this->siswa, $wali, $this->tahunAjaran->id));
        $this->assertCount(0, $this->pembaca()->skorsing($this->siswa, $wali, $tahunLain->id));
        $this->assertCount(0, $this->pembaca()->skorsing($this->siswa, $this->akunGuruBk(), $tahunLain->id));
        $this->assertSame($fixture['aktif']->id, $this->pembaca()->skorsing($this->siswa, $this->akunGuruBk(), $this->tahunAjaran->id)[0]->id);
    }

    public function test_the_skorsing_query_is_only_for_bk_and_the_principal(): void
    {
        $fixture = $this->siapkanSkorsing();
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk);

        foreach ([$this->akunGuruBk(), $kepala] as $penonton) {
            $this->assertEqualsCanonicalizing([$fixture['aktif']->id, $fixture['batal']->id], $this->pembaca()->querySkorsing($penonton)->pluck('id')->all());
        }

        $pembina = $this->akunGuru();
        $this->aturPengaturan(pembina: $pembina->ptk);
        foreach ([$pembina, $this->akunWaliKelas($this->rombel), $this->akunGuru(), User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $penonton) {
            $this->assertCount(0, $this->pembaca()->querySkorsing($penonton)->get());
        }
    }

    public function test_the_skorsing_query_covers_the_active_year_only(): void
    {
        $this->siapkanSkorsing();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        SkorsingSiswa::query()->update(['tahun_ajaran_id' => $tahunLain->id]);

        $this->assertCount(0, $this->pembaca()->querySkorsing($this->akunGuruBk())->get());
    }

    public function test_the_skorsing_basis_choices_are_tier_80_of_the_student_for_bk_only(): void
    {
        $fixture = $this->siapkanSkorsing();
        TindakLanjutPoin::query()->create([
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'tahap' => TahapPoin::Tahap70->value,
            'total_saat_tercapai' => 72,
            'tercapai_pada' => '2026-11-10',
            'status' => StatusTindakLanjut::Menunggu,
        ]);
        $siswaLain = $this->siswaBaru();
        TindakLanjutPoin::query()->create([
            'siswa_id' => $siswaLain->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'tahap' => TahapPoin::Tahap80->value,
            'total_saat_tercapai' => 81,
            'tercapai_pada' => '2026-11-12',
            'status' => StatusTindakLanjut::Menunggu,
        ]);
        $kepala = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk);

        $pilihan = $this->pembaca()->pilihanDasarSkorsing($this->siswa->id, $this->akunGuruBk());

        $this->assertSame([$fixture['dasar']->id], array_keys($pilihan));
        $this->assertStringContainsString('Tahap 80 poin', $pilihan[$fixture['dasar']->id]);
        $this->assertSame([], $this->pembaca()->pilihanDasarSkorsing($this->siswa->id, $this->akunGuru()));
        $this->assertSame([], $this->pembaca()->pilihanDasarSkorsing($this->siswa->id, User::factory()->operator()->create()));
    }

    /**
     * @return list<int>
     */
    private function idDaftar(User $penonton): array
    {
        return $this->pembaca()->queryDaftarSiswa($penonton)->get()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    public function test_the_student_list_counts_a_student_without_a_summary_as_zero_and_orders_by_violation_total_then_nis(): void
    {
        $bk = $this->akunGuruBk();
        $tanpaRingkasan = $this->siswaBaru();
        $tanpaRingkasan->update(['nis' => '20260002']);
        $this->siswa->update(['nis' => '20260009']);
        $setara = $this->siswaBaru();
        $setara->update(['nis' => '20260001']);
        $this->service()->catatPelanggaran($bk, $setara, $this->aturan('I.A.1'), '2026-11-22', 'Biasa');
        $tanpaRingkasanLain = $this->siswaBaru();
        $tanpaRingkasanLain->update(['nis' => '9999']);

        $daftar = $this->pembaca()->urutkanDaftarSiswa($this->pembaca()->queryDaftarSiswa($bk))->get();

        $this->assertSame(['20260009', '20260001', '9999', '20260002'], $daftar->pluck('nis')->all());
        $this->assertSame([30, 10, 0, 0], $daftar->map(fn (Siswa $siswa): int => (int) $siswa->total_pelanggaran)->all());
        $this->assertSame([0, 0, 0, 0], $daftar->map(fn (Siswa $siswa): int => (int) $siswa->total_prestasi)->all());
        $this->assertSame([25, null, null, null], $daftar->map(fn (Siswa $siswa): ?int => $siswa->tahap_poin === null ? null : (int) $siswa->tahap_poin)->all());
    }

    public function test_the_student_list_keeps_students_who_left_but_drops_students_without_a_placement_in_the_active_year(): void
    {
        $bk = $this->akunGuruBk();
        $keluar = $this->siswaBaru();
        $this->service()->catatPelanggaran($bk, $keluar, $this->aturan('I.A.1'), '2026-11-22', 'Biasa');
        $keluar->update(['status' => StatusSiswa::Keluar, 'tanggal_keluar' => '2026-11-25']);
        $tanpaPenempatan = Siswa::factory()->create();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        $hanyaTahunLain = Siswa::factory()->create();
        PenempatanRombel::factory()->for($hanyaTahunLain)->for(Rombel::factory()->for($tahunLain)->create())->create();

        $id = $this->idDaftar($bk);

        $this->assertContains($keluar->id, $id);
        $this->assertContains($this->siswa->id, $id);
        $this->assertNotContains($tanpaPenempatan->id, $id);
        $this->assertNotContains($hanyaTahunLain->id, $id);
        $this->assertCount(2, $id);
    }

    public function test_the_student_list_reads_totals_of_the_active_year_only_and_lists_a_student_once(): void
    {
        $bk = $this->akunGuruBk();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        $rombelLain = Rombel::factory()->for($tahunLain)->create();
        PenempatanRombel::factory()->for($this->siswa)->for($rombelLain)->create();
        RingkasanPoin::query()->create(['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $tahunLain->id, 'total_pelanggaran' => 99, 'total_prestasi' => 77, 'tahap' => TahapPoin::Tahap80->value]);

        $daftar = $this->pembaca()->queryDaftarSiswa($bk)->get();

        $this->assertCount(1, $daftar);
        $this->assertSame(30, (int) $daftar->first()->total_pelanggaran);
        $this->assertSame(0, (int) $daftar->first()->total_prestasi);
        $this->assertSame(25, (int) $daftar->first()->tahap_poin);
    }

    public function test_the_student_list_shows_a_student_moved_between_rombel_once_with_the_new_rombel_and_the_sum_of_both_notes(): void
    {
        $bk = $this->akunGuruBk();
        $rombelBaru = Rombel::factory()->for($this->tahunAjaran)->create();
        app(PenempatanRombelService::class)->pindahkan(User::factory()->operator()->create(), $this->siswa, $rombelBaru);
        $this->service()->catatPelanggaran($bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-24', 'Di rombel baru');

        $query = $this->pembaca()->queryDaftarSiswa($bk);
        $daftar = app(RombelSiswa::class)->denganRombelTahunAjaranAktif($query)->get();

        $this->assertSame(1, $this->pembaca()->queryDaftarSiswa($bk)->count());
        $this->assertCount(1, $daftar);
        $this->assertSame(40, (int) $daftar->first()->total_pelanggaran);
        $this->assertSame($rombelBaru->id, app(RombelSiswa::class)->rombelTermuat($daftar->first())?->id);
    }

    public function test_the_student_list_is_limited_to_the_own_rombel_for_a_homeroom_teacher_and_open_for_the_others(): void
    {
        $rombelLain = Rombel::factory()->for($this->tahunAjaran)->create();
        $siswaLain = Siswa::factory()->create();
        PenempatanRombel::factory()->for($siswaLain)->for($rombelLain)->create();
        $kepala = $this->akunGuru();
        $pembina = $this->akunGuru();
        $this->aturPengaturan(kepala: $kepala->ptk, pembina: $pembina->ptk);

        $this->assertSame([$this->siswa->id], $this->idDaftar($this->akunWaliKelas($this->rombel)));
        $this->assertEqualsCanonicalizing([$this->siswa->id, $siswaLain->id], $this->idDaftar($this->akunGuruBk()));
        $this->assertEqualsCanonicalizing([$this->siswa->id, $siswaLain->id], $this->idDaftar($kepala));
        $this->assertEqualsCanonicalizing([$this->siswa->id, $siswaLain->id], $this->idDaftar($pembina));
        $this->assertSame([], $this->idDaftar($this->akunGuru()));
    }

    public function test_the_stage_filter_selects_a_stage_or_students_without_one(): void
    {
        $bk = $this->akunGuruBk();
        $tanpaTahap = $this->siswaBaru();

        $tahap25 = $this->pembaca()->saringTahapDaftarSiswa($this->pembaca()->queryDaftarSiswa($bk), TahapPoin::Tahap25->value)->get()->pluck('id')->all();
        $belum = $this->pembaca()->saringTahapDaftarSiswa($this->pembaca()->queryDaftarSiswa($bk), 'belum')->get()->pluck('id')->all();
        $tahap50 = $this->pembaca()->saringTahapDaftarSiswa($this->pembaca()->queryDaftarSiswa($bk), TahapPoin::Tahap50->value)->get()->pluck('id')->all();
        $semua = $this->pembaca()->saringTahapDaftarSiswa($this->pembaca()->queryDaftarSiswa($bk), null)->get();

        $this->assertSame([$this->siswa->id], $tahap25);
        $this->assertSame([$tanpaTahap->id], $belum);
        $this->assertSame([], $tahap50);
        $this->assertCount(2, $semua);
    }

    public function test_only_a_homeroom_teacher_without_other_duties_is_marked_as_homeroom_only(): void
    {
        $wali = $this->akunWaliKelas($this->rombel);
        $waliPembina = $this->akunWaliKelas(Rombel::factory()->for($this->tahunAjaran)->create());
        $this->aturPengaturan(pembina: $waliPembina->ptk);

        $this->assertTrue($this->pembaca()->adalahHanyaWaliKelas($wali));
        $this->assertFalse($this->pembaca()->adalahHanyaWaliKelas($waliPembina));
        $this->assertFalse($this->pembaca()->adalahHanyaWaliKelas($this->akunGuruBk()));
        $this->assertFalse($this->pembaca()->adalahHanyaWaliKelas($this->akunGuru()));
    }

    public function test_the_dashboard_counts_only_waiting_follow_ups_of_the_active_year(): void
    {
        $bk = $this->akunGuruBk();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        $siswaLain = $this->siswaBaru();
        $this->buatTindakLanjut($siswaLain, $this->tahunAjaran, TahapPoin::Tahap50, StatusTindakLanjut::Selesai);
        $this->buatTindakLanjut($siswaLain, $this->tahunAjaran, TahapPoin::Tahap70, StatusTindakLanjut::Gugur);
        $this->buatTindakLanjut($siswaLain, $tahunLain, TahapPoin::Tahap25, StatusTindakLanjut::Menunggu);
        $this->buatTindakLanjut($siswaLain, $this->tahunAjaran, TahapPoin::Tahap80, StatusTindakLanjut::Menunggu);

        $this->assertSame(2, $this->pembaca()->ringkasanDasbor($bk)['menunggu']);
    }

    public function test_the_dashboard_counts_students_per_stage_of_the_active_year_with_zeros(): void
    {
        $bk = $this->akunGuruBk();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        $this->buatRingkasan($this->siswaBaru(), $this->tahunAjaran, TahapPoin::Tahap50);
        $this->buatRingkasan($this->siswaBaru(), $this->tahunAjaran, TahapPoin::Tahap50);
        $this->buatRingkasan($this->siswaBaru(), $this->tahunAjaran, null);
        $this->buatRingkasan($this->siswaBaru(), $tahunLain, TahapPoin::Tahap100);

        $this->assertSame([25 => 1, 50 => 2, 70 => 0, 80 => 0, 100 => 0], $this->pembaca()->ringkasanDasbor($bk)['per_tahap']);
    }

    public function test_the_dashboard_counts_skorsing_in_force_today_inclusive_of_both_ends(): void
    {
        $bk = $this->akunGuruBk();
        $service = app(SkorsingService::class);
        $service->catat($bk, ['siswa_id' => $this->siswaBaru()->id, 'tanggal_mulai' => '2026-11-26', 'tanggal_selesai' => '2026-11-28']);
        $service->catat($bk, ['siswa_id' => $this->siswaBaru()->id, 'tanggal_mulai' => '2026-11-24', 'tanggal_selesai' => '2026-11-26']);
        $service->catat($bk, ['siswa_id' => $this->siswaBaru()->id, 'tanggal_mulai' => '2026-11-20', 'tanggal_selesai' => '2026-11-25']);
        $service->catat($bk, ['siswa_id' => $this->siswaBaru()->id, 'tanggal_mulai' => '2026-11-27', 'tanggal_selesai' => '2026-11-30']);
        $dibatalkan = $service->catat($bk, ['siswa_id' => $this->siswaBaru()->id, 'tanggal_mulai' => '2026-11-25', 'tanggal_selesai' => '2026-11-27']);
        $service->batal($bk, $dibatalkan, 'Salah catat');

        $this->assertSame(2, $this->pembaca()->ringkasanDasbor($bk)['skorsing_hari_ini']);
    }

    public function test_the_dashboard_is_all_zeros_for_viewers_who_may_not_see_secrets(): void
    {
        $bk = $this->akunGuruBk();
        $this->buatTindakLanjut($this->siswaBaru(), $this->tahunAjaran, TahapPoin::Tahap50, StatusTindakLanjut::Menunggu);
        $this->buatRingkasan($this->siswaBaru(), $this->tahunAjaran, TahapPoin::Tahap50);
        app(SkorsingService::class)->catat($bk, ['siswa_id' => $this->siswaBaru()->id, 'tanggal_mulai' => '2026-11-26', 'tanggal_selesai' => '2026-11-27']);
        $this->assertSame(1, $this->pembaca()->ringkasanDasbor($bk)['skorsing_hari_ini']);
        $pembina = $this->akunGuru();
        $this->aturPengaturan(pembina: $pembina->ptk);
        $nol = ['menunggu' => 0, 'per_tahap' => [25 => 0, 50 => 0, 70 => 0, 80 => 0, 100 => 0], 'skorsing_hari_ini' => 0];

        foreach ([$pembina, $this->akunWaliKelas($this->rombel), User::factory()->operator()->create(), User::factory()->superAdmin()->create(), $this->akunGuru()] as $penonton) {
            $this->assertSame($nol, $this->pembaca()->ringkasanDasbor($penonton));
        }
    }

    public function test_the_dashboard_is_all_zeros_without_an_active_school_year(): void
    {
        $bk = $this->akunGuruBk();
        $this->assertSame(1, $this->pembaca()->ringkasanDasbor($bk)['menunggu']);
        TahunAjaran::query()->update(['status_aktif' => false]);

        $this->assertSame(['menunggu' => 0, 'per_tahap' => [25 => 0, 50 => 0, 70 => 0, 80 => 0, 100 => 0], 'skorsing_hari_ini' => 0], $this->pembaca()->ringkasanDasbor($bk));
    }

    private function buatTindakLanjut(Siswa $siswa, TahunAjaran $tahunAjaran, TahapPoin $tahap, StatusTindakLanjut $status): TindakLanjutPoin
    {
        return TindakLanjutPoin::query()->create(['siswa_id' => $siswa->id, 'tahun_ajaran_id' => $tahunAjaran->id, 'tahap' => $tahap, 'total_saat_tercapai' => $tahap->value, 'tercapai_pada' => '2026-11-20', 'status' => $status]);
    }

    private function buatRingkasan(Siswa $siswa, TahunAjaran $tahunAjaran, ?TahapPoin $tahap): RingkasanPoin
    {
        return RingkasanPoin::query()->create(['siswa_id' => $siswa->id, 'tahun_ajaran_id' => $tahunAjaran->id, 'total_pelanggaran' => 0, 'total_prestasi' => 0, 'tahap' => $tahap]);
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
