<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\MataPelajaranService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\SemesterService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * PenugasanMengajarService: who teaches which subject in which rombel, per
 * semester, with planned JP. Today is 26 November 2026, inside Ganjil
 * 2026/2027, the active semester.
 */
class PenugasanMengajarServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Semester $ganjil;

    private Semester $genap;

    private Rombel $xa;

    private MataPelajaran $matematika;

    private Ptk $hafida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->operator = User::factory()->operator()->create();
        $tahunAjaran = $this->tahunAjaran('2026/2027', aktif: true);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->genap = $tahunAjaran->semester()->where('jenis', 'genap')->sole();
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->matematika = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->hafida = $this->guru('Hafida');
    }

    /**
     * Rombel yang boleh dipilih: rombel tahun ajaran semester itu, urut
     * tampilan; semester yang tidak ada memberi daftar kosong.
     */
    public function test_opsi_rombel_hanya_rombel_tahun_ajaran_semester_itu(): void
    {
        $xb = app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => 10, 'penanda' => 'B']);
        $xia = app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => 11, 'penanda' => 'A']);
        $lain = $this->tahunAjaran('2027/2028');
        app(RombelService::class)->create(['tahun_ajaran_id' => $lain->id, 'tingkat' => 10, 'penanda' => 'C']);

        $this->assertSame([$this->xa->id => 'X-A', $xb->id => 'X-B', $xia->id => 'XI-A'], $this->service()->opsiRombel($this->genap->id));
        $this->assertSame([], $this->service()->opsiRombel(null));
        $this->assertSame([], $this->service()->opsiRombel('bukan angka'));
        $this->assertSame([], $this->service()->opsiRombel(999999));
    }

    public function test_opsi_mapel_hanya_mapel_aktif_yang_bukan_pilihan(): void
    {
        MataPelajaran::factory()->create(['kode' => 'BIN', 'nama' => 'Bahasa Indonesia']);
        MataPelajaran::factory()->nonaktif()->create(['kode' => 'TIK', 'nama' => 'TIK']);
        MataPelajaran::factory()->pilihan()->create(['kode' => 'BIO', 'nama' => 'Biologi']);

        $this->assertSame([
            'BIN Bahasa Indonesia',
            'MTK Matematika',
        ], array_values($this->service()->opsiMapel()));
    }

    public function test_opsi_guru_hanya_guru_aktif_urut_nama_dengan_gelar(): void
    {
        Ptk::factory()->for(User::factory()->state(['name' => 'Andi']))->create(['gelar_belakang' => 'S.Pd.']);
        Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Budi']))->create();
        $this->guru('Citra')->update(['status' => StatusPtk::Mutasi, 'tanggal_keluar' => '2026-11-01']);

        $this->assertSame([
            'Andi, S.Pd.',
            'Hafida',
        ], array_values($this->service()->opsiGuru()));
    }

    public function test_an_assignment_stores_the_semesters_school_year_and_is_logged(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());

        $this->assertSame(
            [$this->ganjil->id, $this->ganjil->tahun_ajaran_id, $this->xa->id, $this->matematika->id, $this->hafida->id, 4, null],
            [$penugasan->semester_id, $penugasan->tahun_ajaran_id, $penugasan->rombel_id, $penugasan->mata_pelajaran_id, $penugasan->ptk_id, $penugasan->jp, $penugasan->tanggal_selesai],
        );
        $log = Activity::query()->where('subject_type', $penugasan->getMorphClass())->where('event', 'created')->sole();
        $this->assertSame('Penugasan mengajar dibuat', $log->description);
        $this->assertSame('MTK X-A Ganjil 2026/2027: Hafida', $log->getProperty('label'));
    }

    public function test_a_later_semester_may_be_planned(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data(['semester_id' => $this->genap->id]));

        $this->assertSame($this->genap->id, $penugasan->semester_id);
    }

    public function test_an_earlier_semester_is_read_only(): void
    {
        $lama = $this->tahunAjaran('2025/2026')->semester()->where('jenis', 'genap')->sole();
        $rombelLama = Rombel::factory()->create(['tahun_ajaran_id' => $lama->tahun_ajaran_id, 'tingkat' => Tingkat::X, 'penanda' => 'A']);

        $this->assertValidationError('semester_id', 'Semester Genap 2025/2026 sudah lewat. Penugasan hanya bisa diubah untuk semester aktif atau sesudahnya.', fn () => $this->service()->tambah($this->operator, $this->data(['semester_id' => $lama->id, 'rombel_id' => $rombelLama->id])));

        $penugasan = PenugasanMengajar::factory()->create(['semester_id' => $lama->id, 'rombel_id' => $rombelLama->id, 'mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id]);

        foreach ([
            fn () => $this->service()->ubahJp($this->operator, $penugasan, 6),
            fn () => $this->service()->akhiri($this->operator, $penugasan, ['tanggal_selesai' => '2026-05-01', 'catatan_selesai' => 'Mutasi']),
            fn () => $this->service()->hapus($this->operator, $penugasan),
        ] as $aksi) {
            try {
                $aksi();
                $this->fail('An assignment of an earlier semester was changed.');
            } catch (PelanggaranAturanAkademik $exception) {
                $this->assertSame('Semester Genap 2025/2026 sudah lewat. Penugasannya hanya bisa dilihat.', $exception->getMessage());
            }
        }

        $this->assertSame([4, null], [$penugasan->fresh()->jp, $penugasan->fresh()->tanggal_selesai]);
    }

    public function test_nothing_is_assigned_without_an_active_semester(): void
    {
        Semester::query()->update(['status_aktif' => false]);
        TahunAjaran::query()->update(['status_aktif' => false]);

        $this->assertValidationError('semester_id', 'Belum ada semester aktif. Aktifkan tahun ajaran di menu Tahun Ajaran.', fn () => $this->service()->tambah($this->operator, $this->data()));
    }

    public function test_the_rombel_must_belong_to_the_semesters_school_year(): void
    {
        $lain = $this->tahunAjaran('2027/2028');
        $rombelLain = Rombel::factory()->create(['tahun_ajaran_id' => $lain->id, 'tingkat' => Tingkat::X, 'penanda' => 'A']);

        $this->assertValidationError('rombel_id', 'Rombel X-A 2027/2028 bukan dari tahun ajaran 2026/2027.', fn () => $this->service()->tambah($this->operator, $this->data(['rombel_id' => $rombelLain->id])));
        $this->assertSame(0, PenugasanMengajar::query()->count());
    }

    public function test_a_tendik_cannot_be_assigned(): void
    {
        $tendik = Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Sarni']))->create();

        $this->assertValidationError('ptk_id', 'Sarni bukan guru, jadi tidak bisa ditugaskan mengajar.', fn () => $this->service()->tambah($this->operator, $this->data(['ptk_id' => $tendik->id])));
    }

    public function test_a_teacher_who_left_cannot_be_assigned(): void
    {
        $this->hafida->update(['status' => StatusPtk::Mutasi, 'tanggal_keluar' => '2026-10-01']);

        $this->assertValidationError('ptk_id', 'Hafida tidak aktif (status Mutasi), jadi tidak bisa ditugaskan mengajar.', fn () => $this->service()->tambah($this->operator, $this->data()));
    }

    public function test_a_subject_of_kind_pilihan_is_taught_through_groups_not_per_rombel(): void
    {
        $biologi = MataPelajaran::factory()->pilihan()->create(['kode' => 'BIO', 'nama' => 'Biologi']);

        $this->assertValidationError('mata_pelajaran_id', 'Biologi adalah mapel pilihan. Mapel pilihan diajarkan lewat Kelompok Mapel Pilihan, bukan per rombel.', fn () => $this->service()->tambah($this->operator, $this->data(['mata_pelajaran_id' => $biologi->id])));
    }

    public function test_an_inactive_subject_cannot_be_assigned(): void
    {
        $this->matematika->update(['status_aktif' => false]);

        $this->assertValidationError('mata_pelajaran_id', 'Matematika sedang tidak aktif.', fn () => $this->service()->tambah($this->operator, $this->data()));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function jpTidakSah(): array
    {
        return [
            'nol' => [0],
            '61' => [61],
            'kosong' => [null],
            'pecahan' => ['2.5'],
        ];
    }

    #[DataProvider('jpTidakSah')]
    public function test_jp_is_a_whole_number_from_1_to_60(mixed $jp): void
    {
        $this->assertValidationError('jp', null, fn () => $this->service()->tambah($this->operator, $this->data(['jp' => $jp])));
    }

    public function test_jp_of_1_and_60_are_accepted(): void
    {
        $this->service()->tambah($this->operator, $this->data(['jp' => 1]));
        $this->service()->tambah($this->operator, $this->data(['jp' => 60, 'ptk_id' => $this->guru('Darto')->id]));

        $this->assertSame([1, 60], PenugasanMengajar::query()->orderBy('jp')->pluck('jp')->all());
    }

    public function test_two_teachers_may_share_a_subject_in_a_rombel_each_with_its_own_jp(): void
    {
        $this->service()->tambah($this->operator, $this->data(['jp' => 2]));
        $this->service()->tambah($this->operator, $this->data(['jp' => 3, 'ptk_id' => $this->guru('Darto')->id]));

        $this->assertSame([2, 3], PenugasanMengajar::query()->orderBy('jp')->pluck('jp')->all());
    }

    public function test_the_same_teacher_subject_and_rombel_appear_once_per_semester(): void
    {
        $this->service()->tambah($this->operator, $this->data());

        $this->assertValidationError('ptk_id', 'Hafida sudah ditugaskan mengajar Matematika di X-A pada semester ini.', fn () => $this->service()->tambah($this->operator, $this->data(['jp' => 2])));
        $this->assertSame(1, PenugasanMengajar::query()->count());

        $this->service()->tambah($this->operator, $this->data(['semester_id' => $this->genap->id]));
        $this->assertSame(2, PenugasanMengajar::query()->count());
    }

    public function test_a_concurrent_save_of_the_same_assignment_ends_as_a_field_error(): void
    {
        PenugasanMengajar::creating(function (PenugasanMengajar $penugasan): void {
            DB::table('penugasan_mengajar')->insert([
                'semester_id' => $penugasan->semester_id,
                'tahun_ajaran_id' => $penugasan->tahun_ajaran_id,
                'rombel_id' => $penugasan->rombel_id,
                'mata_pelajaran_id' => $penugasan->mata_pelajaran_id,
                'ptk_id' => $penugasan->ptk_id,
                'jp' => 2,
            ]);
        });

        $this->assertValidationError('ptk_id', 'Penugasan ini baru saja dibuat pengguna lain. Periksa daftar, lalu simpan lagi.', fn () => $this->service()->tambah($this->operator, $this->data()));
        $this->assertSame(0, PenugasanMengajar::query()->count());
    }

    public function test_several_subjects_for_one_rombel_are_saved_together(): void
    {
        $fisika = MataPelajaran::factory()->create(['kode' => 'FIS', 'nama' => 'Fisika']);
        $darto = $this->guru('Darto');

        $hasil = $this->service()->tambahBanyak($this->operator, [
            'semester_id' => $this->ganjil->id,
            'rombel_id' => $this->xa->id,
            'baris' => [
                ['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id, 'jp' => 4],
                ['mata_pelajaran_id' => $fisika->id, 'ptk_id' => $darto->id, 'jp' => 3],
            ],
        ]);

        $this->assertCount(2, $hasil);
        $this->assertSame([3, 4], PenugasanMengajar::query()->orderBy('jp')->pluck('jp')->all());
    }

    public function test_several_subjects_are_all_refused_when_one_row_breaks_a_rule(): void
    {
        $tendik = Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Sarni']))->create();

        try {
            $this->service()->tambahBanyak($this->operator, [
                'semester_id' => $this->ganjil->id,
                'rombel_id' => $this->xa->id,
                'baris' => [
                    ['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id, 'jp' => 4],
                    ['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $tendik->id, 'jp' => 2],
                    ['mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id, 'jp' => 2],
                ],
            ]);
            $this->fail('Rows breaking the rules were saved.');
        } catch (ValidationException $exception) {
            $this->assertSame([
                'baris.1.ptk_id' => ['Sarni bukan guru, jadi tidak bisa ditugaskan mengajar.'],
                'baris.2.ptk_id' => ['Hafida sudah ada di baris 1 untuk Matematika.'],
            ], $exception->errors());
        }

        $this->assertSame(0, PenugasanMengajar::query()->count());
    }

    public function test_several_subjects_need_at_least_one_row(): void
    {
        $this->assertValidationError('baris', 'Isi paling sedikit satu mata pelajaran.', fn () => $this->service()->tambahBanyak($this->operator, ['semester_id' => $this->ganjil->id, 'rombel_id' => $this->xa->id, 'baris' => []]));
    }

    public function test_jp_can_be_changed_and_is_logged(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());

        $this->service()->ubahJp($this->operator, $penugasan, 6);

        $this->assertSame(6, $penugasan->fresh()->jp);
        $log = Activity::query()->where('subject_type', $penugasan->getMorphClass())->where('event', 'updated')->sole();
        $this->assertSame(['jp' => 6], $log->attribute_changes['attributes']);
    }

    public function test_a_changed_jp_follows_the_same_rule(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());

        $this->assertValidationError('jp', null, fn () => $this->service()->ubahJp($this->operator, $penugasan, 0));
        $this->assertSame(4, $penugasan->fresh()->jp);
    }

    public function test_ending_an_assignment_keeps_it_with_the_date_and_the_reason_and_is_logged(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());

        $this->service()->akhiri($this->operator, $penugasan, ['tanggal_selesai' => '2026-11-30', 'catatan_selesai' => '  Mutasi ke SMA 2  ']);

        $penugasan = $penugasan->fresh();
        $this->assertSame(['2026-11-30', 'Mutasi ke SMA 2'], [$penugasan->tanggal_selesai?->toDateString(), $penugasan->catatan_selesai]);
        $log = Activity::query()->where('event', 'penugasan_mengajar_diakhiri')->sole();
        $this->assertSame('Penugasan mengajar diakhiri', $log->description);
        $this->assertTrue($log->causer->is($this->operator));
        $this->assertTrue($log->subject->is($penugasan));
        $this->assertSame(['tanggal_selesai' => '2026-11-30', 'catatan_selesai' => 'Mutasi ke SMA 2'], $log->attribute_changes['attributes']);
        $this->assertSame(0, Activity::query()->where('subject_type', $penugasan->getMorphClass())->where('event', 'updated')->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function akhiriTidakSah(): array
    {
        return [
            'sebelum semester' => [['tanggal_selesai' => '2026-07-12', 'catatan_selesai' => 'Mutasi'], 'tanggal_selesai', 'Tanggal selesai harus di dalam semester (2026-07-13 sampai 2026-12-31).'],
            'sesudah semester' => [['tanggal_selesai' => '2027-01-01', 'catatan_selesai' => 'Mutasi'], 'tanggal_selesai', 'Tanggal selesai harus di dalam semester (2026-07-13 sampai 2026-12-31).'],
            'tanpa catatan' => [['tanggal_selesai' => '2026-11-30', 'catatan_selesai' => '   '], 'catatan_selesai', 'Catatan wajib diisi.'],
            'tanpa tanggal' => [['tanggal_selesai' => null, 'catatan_selesai' => 'Mutasi'], 'tanggal_selesai', 'Tanggal selesai wajib diisi.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('akhiriTidakSah')]
    public function test_ending_needs_a_date_inside_the_semester_and_a_reason(array $data, string $field, string $pesan): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());

        $this->assertValidationError($field, $pesan, fn () => $this->service()->akhiri($this->operator, $penugasan, $data));
        $this->assertNull($penugasan->fresh()->tanggal_selesai);
    }

    public function test_an_ended_assignment_cannot_be_ended_again(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());
        $this->service()->akhiri($this->operator, $penugasan, ['tanggal_selesai' => '2026-11-30', 'catatan_selesai' => 'Mutasi']);

        try {
            $this->service()->akhiri($this->operator, $penugasan, ['tanggal_selesai' => '2026-12-01', 'catatan_selesai' => 'Lagi']);
            $this->fail('An ended assignment was ended again.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Penugasan ini sudah diakhiri pada 2026-11-30.', $exception->getMessage());
        }
    }

    public function test_the_jp_of_an_ended_assignment_cannot_change(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());
        $this->service()->akhiri($this->operator, $penugasan, ['tanggal_selesai' => '2026-11-26', 'catatan_selesai' => 'Mutasi']);

        try {
            $this->service()->ubahJp($this->operator, $penugasan, 6);
            $this->fail('The JP of an ended assignment was changed.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Penugasan ini sudah diakhiri pada 2026-11-26, jadi JP-nya tidak bisa diubah.', $exception->getMessage());
        }

        $this->assertSame(4, $penugasan->fresh()->jp);
    }

    public function test_a_teacher_who_comes_back_gets_a_new_assignment_and_the_history_stays(): void
    {
        $pertama = $this->service()->tambah($this->operator, $this->data());
        $this->service()->akhiri($this->operator, $pertama, ['tanggal_selesai' => '2026-09-30', 'catatan_selesai' => 'Cuti panjang']);
        $kedua = $this->service()->tambah($this->operator, $this->data(['jp' => 3]));
        $this->service()->akhiri($this->operator, $kedua, ['tanggal_selesai' => '2026-10-31', 'catatan_selesai' => 'Cuti lagi']);

        $ketiga = $this->service()->tambah($this->operator, $this->data(['jp' => 2]));

        $this->assertSame([4, 3, 2], PenugasanMengajar::query()->orderBy('id')->pluck('jp')->all());
        $this->assertNull($ketiga->tanggal_selesai);
    }

    public function test_the_database_allows_one_active_assignment_and_any_number_of_ended_ones(): void
    {
        $baris = ['semester_id' => $this->ganjil->id, 'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'rombel_id' => $this->xa->id, 'mata_pelajaran_id' => $this->matematika->id, 'ptk_id' => $this->hafida->id, 'jp' => 4];
        DB::table('penugasan_mengajar')->insert([...$baris, 'tanggal_selesai' => '2026-09-30']);
        DB::table('penugasan_mengajar')->insert([...$baris, 'tanggal_selesai' => '2026-10-31']);
        DB::table('penugasan_mengajar')->insert($baris);

        try {
            DB::table('penugasan_mengajar')->insert($baris);
            $this->fail('The database took a second active assignment.');
        } catch (QueryException $exception) {
            $this->assertSame(1062, $exception->errorInfo[1] ?? null);
        }

        $this->assertSame(3, PenugasanMengajar::query()->count());
    }

    public function test_the_semester_dates_cannot_leave_an_assignment_ending_outside_them(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());
        $this->service()->akhiri($this->operator, $penugasan, ['tanggal_selesai' => '2026-12-15', 'catatan_selesai' => 'Mutasi']);

        try {
            app(SemesterService::class)->updateDates($this->ganjil, ['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2026-12-10']);
            $this->fail('The semester was shrunk past an assignment.');
        } catch (ValidationException $exception) {
            $this->assertSame(['1 penugasan mengajar di semester ini berakhir sesudah 2026-12-10 (paling akhir 2026-12-15). Ubah dulu tanggal selesai penugasannya.'], $exception->errors()['tanggal_selesai']);
        }

        app(SemesterService::class)->updateDates($this->ganjil, ['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2026-12-15']);
        $this->assertSame('2026-12-15', $this->ganjil->fresh()->tanggal_selesai->toDateString());
    }

    public function test_a_replacement_teacher_is_a_new_assignment(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());
        $this->service()->akhiri($this->operator, $penugasan, ['tanggal_selesai' => '2026-11-30', 'catatan_selesai' => 'Mutasi']);

        $this->service()->tambah($this->operator, $this->data(['ptk_id' => $this->guru('Darto')->id]));

        $this->assertSame(2, PenugasanMengajar::query()->count());
    }

    public function test_an_unused_assignment_can_be_deleted_and_the_deletion_is_logged(): void
    {
        $penugasan = $this->service()->tambah($this->operator, $this->data());

        $this->service()->hapus($this->operator, $penugasan);

        $this->assertSame(0, PenugasanMengajar::query()->count());
        $log = Activity::query()->where('subject_type', $penugasan->getMorphClass())->where('event', 'deleted')->sole();
        $this->assertSame('MTK X-A Ganjil 2026/2027: Hafida', $log->getProperty('label'));
    }

    public function test_a_rombel_with_an_assignment_cannot_be_deleted(): void
    {
        $this->service()->tambah($this->operator, $this->data());

        try {
            app(RombelService::class)->delete($this->xa);
            $this->fail('A rombel with an assignment was deleted.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Rombel X-A sudah dipakai oleh 1 penugasan mengajar dan tidak bisa dihapus.', $exception->getMessage());
        }

        $this->assertNotNull($this->xa->fresh());
    }

    public function test_a_subject_taught_per_rombel_cannot_become_pilihan(): void
    {
        $this->service()->tambah($this->operator, $this->data());

        $this->assertValidationError('jenis', 'Matematika dipakai oleh 1 penugasan mengajar per rombel, jadi tidak bisa dijadikan mapel pilihan.', fn () => app(MataPelajaranService::class)->update($this->matematika, ['kode' => 'MTK', 'nama' => 'Matematika', 'jenis' => 'pilihan']));

        app(MataPelajaranService::class)->update($this->matematika, ['kode' => 'MTK', 'nama' => 'Matematika', 'jenis' => 'muatan_lokal']);
        $this->assertSame('muatan_lokal', $this->matematika->fresh()->jenis->value);
    }

    public function test_saving_locks_school_year_semester_rombel_subject_teacher_then_the_assignments_in_that_order(): void
    {
        $terkunci = [];
        DB::listen(function (QueryExecuted $query) use (&$terkunci): void {
            if (preg_match('/^select .* from `(\w+)`.*(for update|lock in share mode)$/is', $query->sql, $cocok) === 1) {
                $terkunci[] = $cocok[1];
            }
        });

        $this->service()->tambah($this->operator, $this->data());

        $this->assertSame(['tahun_ajaran', 'semester', 'rombel', 'mata_pelajaran', 'ptk', 'penugasan_mengajar'], array_values(array_unique($terkunci)));
    }

    public function test_copying_locks_in_the_same_order(): void
    {
        $this->service()->tambah($this->operator, $this->data());
        $pratinjau = $this->service()->pratinjauSalin($this->genap);
        $terkunci = [];
        DB::listen(function (QueryExecuted $query) use (&$terkunci): void {
            if (preg_match('/^select .* from `(\w+)`.*(for update|lock in share mode)$/is', $query->sql, $cocok) === 1) {
                $terkunci[] = $cocok[1];
            }
        });

        $this->service()->salin($this->operator, $this->genap, $pratinjau['sidik']);

        $this->assertSame(['tahun_ajaran', 'semester', 'rombel', 'mata_pelajaran', 'ptk', 'penugasan_mengajar'], array_values(array_unique($terkunci)));
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(array $override = []): array
    {
        return [
            'semester_id' => $this->ganjil->id,
            'rombel_id' => $this->xa->id,
            'mata_pelajaran_id' => $this->matematika->id,
            'ptk_id' => $this->hafida->id,
            'jp' => 4,
            ...$override,
        ];
    }

    private function tahunAjaran(string $nama, bool $aktif = false): TahunAjaran
    {
        $tahun = (int) substr($nama, 0, 4);
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => $nama, 'tanggal_mulai' => "{$tahun}-07-13", 'tanggal_selesai' => ($tahun + 1).'-06-26']);

        if ($aktif) {
            app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        }

        return $tahunAjaran;
    }

    private function guru(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create();
    }

    private function service(): PenugasanMengajarService
    {
        return app(PenugasanMengajarService::class);
    }

    private function assertValidationError(string $field, ?string $pesan, callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), 'Errors: '.json_encode($exception->errors()));

            if ($pesan !== null) {
                $this->assertSame([$pesan], $exception->errors()[$field]);
            }

            return;
        }

        $this->fail("Expected a validation error on [{$field}].");
    }
}
