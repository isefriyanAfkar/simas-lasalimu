<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Services\PtkService;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * WaliKelasService: at most one active homeroom teacher per rombel, and a
 * teacher homeroom of at most one active rombel per school year, both
 * checked under locks and guarded by unique indexes. Today is 26 November
 * 2026, inside 2026/2027, the active school year.
 */
class WaliKelasServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private TahunAjaran $tahunAjaran;

    private Rombel $xa;

    private Rombel $xb;

    private Ptk $hafida;

    private Ptk $darto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();
        $this->operator = User::factory()->operator()->create();
        $this->tahunAjaran = $this->tahunAjaran('2026/2027', aktif: true);
        $this->xa = $this->rombel($this->tahunAjaran, 'A');
        $this->xb = $this->rombel($this->tahunAjaran, 'B');
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        $this->darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
    }

    public function test_a_homeroom_teacher_is_set_and_logged(): void
    {
        $wali = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $this->assertSame([$this->xa->id, $this->tahunAjaran->id, $this->hafida->id, '2026-07-13', null], [$wali->rombel_id, $wali->tahun_ajaran_id, $wali->ptk_id, $wali->tanggal_mulai->toDateString(), $wali->tanggal_selesai]);
        $this->assertTrue($this->service()->waliAktif($this->xa)?->is($wali));
        $log = Activity::query()->where('event', 'wali_kelas_ditetapkan')->sole();
        $this->assertTrue($log->causer->is($this->operator));
        $this->assertTrue($log->subject->is($this->xa));
        $this->assertSame(['wali_kelas' => 'Hafida', 'tanggal_mulai' => '2026-07-13'], $log->attribute_changes['attributes']);
    }

    public function test_the_homeroom_teacher_must_be_an_active_guru(): void
    {
        $tendik = Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Sarni']))->create();
        $this->assertValidationError('ptk_id', 'Sarni bukan guru, jadi tidak bisa menjadi wali kelas.', fn () => $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $tendik->id, 'tanggal_mulai' => '2026-07-13']));

        $this->hafida->update(['status' => StatusPtk::Mutasi, 'tanggal_keluar' => '2026-10-01']);
        $this->assertValidationError('ptk_id', 'Hafida tidak aktif (status Mutasi), jadi tidak bisa menjadi wali kelas.', fn () => $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']));
    }

    public function test_the_start_lies_inside_the_school_year(): void
    {
        $this->assertValidationError('tanggal_mulai', 'Tanggal harus di dalam tahun ajaran 2026/2027 (2026-07-13 sampai 2027-06-26).', fn () => $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-12']));
    }

    public function test_a_rombel_has_at_most_one_active_homeroom_teacher(): void
    {
        $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        try {
            $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-08-01']);
            $this->fail('A second active homeroom teacher was set.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('X-A sudah punya wali kelas, Hafida. Pakai Ganti wali kelas.', $exception->getMessage());
        }

        $this->assertSame(1, WaliKelas::query()->count());
    }

    public function test_a_teacher_is_homeroom_of_at_most_one_rombel_per_school_year_but_may_be_again_next_year(): void
    {
        $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $this->assertValidationError('ptk_id', 'Hafida sudah wali kelas X-A di tahun ajaran 2026/2027.', fn () => $this->service()->tetapkan($this->operator, $this->xb, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']));

        $berikut = $this->tahunAjaran('2027/2028');
        $this->service()->tetapkan($this->operator, $this->rombel($berikut, 'A'), ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2027-07-12']);
        $this->assertSame(2, WaliKelas::query()->where('ptk_id', $this->hafida->id)->count());
    }

    public function test_the_database_refuses_a_second_active_row_for_a_rombel_and_for_a_teacher_in_a_school_year(): void
    {
        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->hafida->id]);

        foreach ([
            ['rombel_id' => $this->xa->id, 'ptk_id' => $this->darto->id],
            ['rombel_id' => $this->xb->id, 'ptk_id' => $this->hafida->id],
        ] as $baris) {
            try {
                DB::table('wali_kelas')->insert([...$baris, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'tanggal_mulai' => '2026-07-13']);
                $this->fail('The database took a second active row.');
            } catch (QueryException $exception) {
                $this->assertSame(1062, $exception->errorInfo[1] ?? null);
            }
        }

        DB::table('wali_kelas')->insert(['rombel_id' => $this->xa->id, 'ptk_id' => $this->darto->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2026-07-20']);
        $this->assertSame(2, WaliKelas::query()->where('rombel_id', $this->xa->id)->count());
    }

    public function test_a_concurrent_set_ends_as_a_field_error(): void
    {
        WaliKelas::creating(function (WaliKelas $wali): void {
            DB::table('wali_kelas')->insert(['rombel_id' => $wali->rombel_id, 'tahun_ajaran_id' => $wali->tahun_ajaran_id, 'ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-07-13']);
        });

        $this->assertValidationError('ptk_id', 'Wali kelas rombel ini baru saja ditetapkan pengguna lain. Periksa riwayatnya, lalu coba lagi.', fn () => $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']));
        $this->assertSame(0, WaliKelas::query()->count());
    }

    public function test_changing_ends_the_old_and_starts_the_new_in_one_go_and_keeps_the_history(): void
    {
        $lama = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $baru = $this->service()->ganti($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal' => '2026-11-20', 'catatan' => '  Hafida mutasi  ']);

        $this->assertSame(['2026-11-20', 'Hafida mutasi'], [$lama->fresh()->tanggal_selesai?->toDateString(), $lama->fresh()->catatan]);
        $this->assertSame([$this->darto->id, '2026-11-20', null], [$baru->ptk_id, $baru->tanggal_mulai->toDateString(), $baru->tanggal_selesai]);
        $this->assertTrue($this->service()->waliAktif($this->xa)?->is($baru));
        $log = Activity::query()->where('event', 'wali_kelas_diganti')->sole();
        $this->assertSame(['wali_kelas' => 'Darto', 'menggantikan' => 'Hafida', 'tanggal' => '2026-11-20', 'catatan' => 'Hafida mutasi'], $log->attribute_changes['attributes']);
    }

    public function test_a_refused_change_leaves_the_old_homeroom_teacher(): void
    {
        $lama = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-08-01']);
        $this->service()->tetapkan($this->operator, $this->xb, ['ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-07-13']);

        $this->assertValidationError('ptk_id', 'Darto sudah wali kelas X-B di tahun ajaran 2026/2027.', fn () => $this->service()->ganti($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal' => '2026-11-20', 'catatan' => 'Mutasi']));
        $this->assertValidationError('ptk_id', 'Hafida sudah wali kelas rombel ini.', fn () => $this->service()->ganti($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal' => '2026-11-20', 'catatan' => 'Mutasi']));
        $this->assertValidationError('tanggal', 'Tanggal ganti tidak boleh sebelum wali kelas sekarang mulai (2026-08-01).', fn () => $this->service()->ganti($this->operator, $this->xa, ['ptk_id' => $this->guru('Eka')->id, 'tanggal' => '2026-07-20', 'catatan' => 'Mutasi']));
        $this->assertValidationError('catatan', 'Catatan wajib diisi.', fn () => $this->service()->ganti($this->operator, $this->xa, ['ptk_id' => $this->guru('Fajar')->id, 'tanggal' => '2026-11-20', 'catatan' => ' ']));

        $this->assertNull($lama->fresh()->tanggal_selesai);
        $this->assertSame(1, WaliKelas::query()->where('rombel_id', $this->xa->id)->count());
    }

    public function test_changing_needs_a_current_homeroom_teacher(): void
    {
        try {
            $this->service()->ganti($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal' => '2026-11-20', 'catatan' => 'Mutasi']);
            $this->fail('A change without a homeroom teacher went through.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('X-A belum punya wali kelas. Pakai Tetapkan wali kelas.', $exception->getMessage());
        }
    }

    public function test_a_homeroom_teacher_can_be_ended_with_a_reason(): void
    {
        $wali = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $this->service()->akhiri($this->operator, $wali, ['tanggal_selesai' => '2026-11-25', 'catatan' => 'Cuti panjang']);

        $this->assertSame(['2026-11-25', 'Cuti panjang'], [$wali->fresh()->tanggal_selesai?->toDateString(), $wali->fresh()->catatan]);
        $this->assertNull($this->service()->waliAktif($this->xa));
        $this->assertSame(1, Activity::query()->where('event', 'wali_kelas_diakhiri')->count());

        try {
            $this->service()->akhiri($this->operator, $wali, ['tanggal_selesai' => '2026-11-26', 'catatan' => 'Lagi']);
            $this->fail('An ended homeroom teacher was ended again.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Perwalian ini sudah berakhir pada 2026-11-25.', $exception->getMessage());
        }
    }

    public function test_changing_and_ending_cannot_be_dated_after_today(): void
    {
        $wali = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $this->assertValidationError('tanggal', 'Tanggal tidak boleh sesudah hari ini (2026-11-26).', fn () => $this->service()->ganti($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal' => '2026-11-27', 'catatan' => 'Mutasi']));
        $this->assertValidationError('tanggal_selesai', 'Tanggal tidak boleh sesudah hari ini (2026-11-26).', fn () => $this->service()->akhiri($this->operator, $wali, ['tanggal_selesai' => '2026-12-01', 'catatan' => 'Cuti']));

        $this->assertNull($wali->fresh()->tanggal_selesai);
    }

    /**
     * Senin 7 Desember pukul 06.00 WITA masih 6 Desember menurut UTC.
     * "Hari ini" dibaca lewat WaktuSekolah, jadi tanggal 7 Desember boleh.
     */
    public function test_changing_and_ending_read_today_through_the_school_clock(): void
    {
        $wali = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $baru = $this->diJamSekolahWita('2026-12-07 06:00:00', fn () => $this->service()->ganti($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal' => '2026-12-07', 'catatan' => 'Mutasi']));
        $this->diJamSekolahWita('2026-12-07 06:00:00', fn () => $this->service()->akhiri($this->operator, $baru, ['tanggal_selesai' => '2026-12-07', 'catatan' => 'Cuti']));

        $this->assertSame('2026-12-07', $wali->fresh()->tanggal_selesai->toDateString());
        $this->assertSame('2026-12-07', $baru->fresh()->tanggal_selesai->toDateString());
    }

    public function test_setting_locks_school_year_rombel_teacher_then_the_homeroom_rows(): void
    {
        $terkunci = [];
        DB::listen(function (QueryExecuted $query) use (&$terkunci): void {
            if (preg_match('/ from `(\w+)`.*(for update|lock in share mode)$/is', $query->sql, $cocok) === 1) {
                $terkunci[] = $cocok[1];
            }
        });

        $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        $this->assertSame(['tahun_ajaran', 'rombel', 'ptk', 'wali_kelas'], array_values(array_unique($terkunci)));
    }

    public function test_an_earlier_school_year_is_read_only(): void
    {
        $lalu = $this->tahunAjaran('2025/2026');
        $rombelLama = $this->rombel($lalu, 'A');

        try {
            $this->service()->tetapkan($this->operator, $rombelLama, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2025-07-14']);
            $this->fail('A homeroom teacher was set in an earlier school year.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Tahun ajaran 2025/2026 sudah lewat. Wali kelasnya hanya bisa dilihat.', $exception->getMessage());
        }
    }

    public function test_a_teacher_who_leaves_keeps_the_homeroom_role_and_a_warning_shows(): void
    {
        $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);
        $this->assertNull($this->service()->peringatan($this->xa));

        app(PtkService::class)->ubahStatus(User::factory()->superAdmin()->create(), $this->hafida, ['status' => 'mutasi', 'tanggal_keluar' => '2026-11-25', 'keterangan_keluar' => 'Pindah tugas']);

        $this->assertSame($this->hafida->id, $this->service()->waliAktif($this->xa)?->ptk_id);
        $this->assertSame('Wali kelas Hafida sudah tidak aktif (status Mutasi). Ganti wali kelasnya.', $this->service()->peringatan($this->xa));
    }

    public function test_a_rombel_with_a_homeroom_history_cannot_be_deleted(): void
    {
        $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);

        try {
            app(RombelService::class)->delete($this->xa);
            $this->fail('A rombel with a homeroom teacher was deleted.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Rombel X-A sudah dipakai oleh 1 riwayat wali kelas dan tidak bisa dihapus.', $exception->getMessage());
        }
    }

    public function test_the_rombel_a_teacher_is_active_homeroom_of_this_school_year(): void
    {
        $lalu = $this->tahunAjaran('2025/2026');
        $rombelLalu = $this->rombel($lalu, 'A');
        WaliKelas::query()->create(['rombel_id' => $rombelLalu->id, 'tahun_ajaran_id' => $lalu->id, 'ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2025-07-14']);
        $this->service()->tetapkan($this->operator, $this->xb, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);
        $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-07-13']);

        $this->assertSame([$this->xb->id], array_map(fn (Rombel $rombel): int => $rombel->id, $this->service()->rombelDiwalikan($this->hafida)));
        $this->assertSame([$this->xa->id], array_map(fn (Rombel $rombel): int => $rombel->id, $this->service()->rombelDiwalikan($this->darto)));
    }

    public function test_an_ended_homeroom_teacher_gets_no_rombel(): void
    {
        $wali = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);
        $this->service()->akhiri($this->operator, $wali, ['tanggal_selesai' => '2026-11-20', 'catatan' => 'Tugas belajar']);

        $this->assertSame([], $this->service()->rombelDiwalikan($this->hafida));
    }

    public function test_a_new_homeroom_teacher_cannot_start_inside_the_period_of_an_ended_one(): void
    {
        $this->waliBerakhir('2026-07-13', '2026-10-31');
        $pesan = 'Tanggal mulai tumpang tindih dengan masa wali kelas Hafida (2026-07-13 sampai 2026-10-31). Pilih tanggal 2026-10-31 atau sesudahnya.';

        foreach (['2026-09-01', '2026-10-30'] as $mulai) {
            $this->assertValidationError('tanggal_mulai', $pesan, fn () => $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal_mulai' => $mulai]));
        }

        $this->assertSame(1, WaliKelas::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'wali_kelas_ditetapkan')->count());
    }

    public function test_a_new_homeroom_teacher_cannot_start_before_an_ended_one_started(): void
    {
        $this->waliBerakhir('2026-08-01', '2026-10-31');

        $this->assertValidationError('tanggal_mulai', 'Tanggal mulai tumpang tindih dengan masa wali kelas Hafida (2026-08-01 sampai 2026-10-31). Pilih tanggal 2026-10-31 atau sesudahnya.', fn () => $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-07-20']));
        $this->assertSame(1, WaliKelas::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'wali_kelas_ditetapkan')->count());
    }

    public function test_a_new_homeroom_teacher_may_start_on_the_end_date_of_the_old_one_or_later(): void
    {
        $this->waliBerakhir('2026-07-13', '2026-10-31');

        $sama = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-10-31']);

        $this->assertSame('2026-10-31', $sama->tanggal_mulai->toDateString());
        $this->assertSame(2, WaliKelas::query()->count());
    }

    public function test_a_new_homeroom_teacher_may_start_the_day_after_the_old_one_ended(): void
    {
        $this->waliBerakhir('2026-07-13', '2026-10-31');

        $sesudah = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-11-01']);

        $this->assertSame('2026-11-01', $sesudah->tanggal_mulai->toDateString());
        $this->assertSame(2, WaliKelas::query()->count());
    }

    public function test_setting_the_same_active_homeroom_teacher_again_on_the_same_date_is_refused_and_changes_nothing(): void
    {
        $fajar = $this->guru('FAJAR');
        $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $fajar->id, 'tanggal_mulai' => '2026-07-13']);

        try {
            $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $fajar->id, 'tanggal_mulai' => '2026-07-13']);
            $this->fail('The same active homeroom teacher was set again.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('X-A sudah punya wali kelas, FAJAR. Pakai Ganti wali kelas.', $exception->getMessage());
        }

        $this->assertSame(1, WaliKelas::query()->count());
        $this->assertSame('2026-07-13', WaliKelas::query()->sole()->tanggal_mulai->toDateString());
        $this->assertNull(WaliKelas::query()->sole()->tanggal_selesai);
        $this->assertSame(1, Activity::query()->where('event', 'wali_kelas_ditetapkan')->count());
    }

    public function test_another_teacher_cannot_start_before_the_active_homeroom_teacher_started(): void
    {
        $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-08-01']);

        try {
            $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->darto->id, 'tanggal_mulai' => '2026-07-20']);
            $this->fail('A teacher was set before the active homeroom teacher started.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('X-A sudah punya wali kelas, Hafida. Pakai Ganti wali kelas.', $exception->getMessage());
        }

        $this->assertSame(1, WaliKelas::query()->count());
        $this->assertSame([$this->hafida->id, '2026-08-01', null], [WaliKelas::query()->sole()->ptk_id, WaliKelas::query()->sole()->tanggal_mulai->toDateString(), WaliKelas::query()->sole()->tanggal_selesai]);
        $this->assertSame(1, Activity::query()->where('event', 'wali_kelas_ditetapkan')->count());
    }

    private function waliBerakhir(string $mulai, string $selesai): WaliKelas
    {
        $wali = $this->service()->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => $mulai]);

        return $this->service()->akhiri($this->operator, $wali, ['tanggal_selesai' => $selesai, 'catatan' => 'Cuti panjang']);
    }

    private function rombel(TahunAjaran $tahunAjaran, string $penanda): Rombel
    {
        return app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => $penanda]);
    }

    private function guru(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create();
    }

    private function tahunAjaran(string $nama, bool $aktif = false): TahunAjaran
    {
        $tahun = (int) substr($nama, 0, 4);
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => $nama, 'tanggal_mulai' => "{$tahun}-07-".($tahun === 2025 ? '14' : ($tahun === 2027 ? '12' : '13')), 'tanggal_selesai' => ($tahun + 1).'-06-26']);

        if ($aktif) {
            app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        }

        return $tahunAjaran;
    }

    private function service(): WaliKelasService
    {
        return app(WaliKelasService::class);
    }

    private function assertValidationError(string $field, string $pesan, callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [$pesan]], array_intersect_key($exception->errors(), [$field => true]), 'Errors: '.json_encode($exception->errors()));

            return;
        }

        $this->fail("Expected a validation error on [{$field}].");
    }
}
