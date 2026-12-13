<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Events\SkorsingBerubah;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Siswa;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * SkorsingService: BK menjatuhkan dan membatalkan skorsing. Hari ini 26
 * November 2026; tahun ajaran 2026/2027 dengan semester ganjil
 * (13 Juli sampai 31 Desember 2026) dan semester genap (4 Januari sampai
 * 26 Juni 2027). Tahun ajaran 2027/2028 dimulai 12 Juli 2027.
 */
class SkorsingServiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private User $bk;

    /**
     * @var list<SkorsingBerubah>
     */
    private array $kejadian = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        Semester::factory()->genap()->for($this->tahunAjaran)->create(['tanggal_mulai' => '2027-01-04', 'tanggal_selesai' => '2027-06-26']);
        $this->bk = $this->akunGuruBk();
        Event::listen(SkorsingBerubah::class, function (SkorsingBerubah $event): void {
            $this->kejadian[] = $event;
        });
    }

    private function penjatuh(): SkorsingService
    {
        return app(SkorsingService::class);
    }

    /**
     * @param  array<string, mixed>  $ganti
     * @return array<string, mixed>
     */
    private function isian(array $ganti = []): array
    {
        return ['siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27', ...$ganti];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertCatatDitolak(string $field, array $data, ?User $pelaku = null): void
    {
        $sebelum = SkorsingSiswa::query()->count();

        try {
            $this->penjatuh()->catat($pelaku ?? $this->bk, $data);
            $this->fail('Skorsing seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }

        $this->assertSame($sebelum, SkorsingSiswa::query()->count());
        $this->assertSame([], $this->kejadian);
    }

    private function tindakLanjut(Siswa $siswa, TahapPoin $tahap, ?TahunAjaran $tahunAjaran = null): TindakLanjutPoin
    {
        return TindakLanjutPoin::query()->create([
            'siswa_id' => $siswa->id,
            'tahun_ajaran_id' => ($tahunAjaran ?? $this->tahunAjaran)->id,
            'tahap' => $tahap,
            'total_saat_tercapai' => $tahap->value,
            'tercapai_pada' => now(),
            'status' => StatusTindakLanjut::Menunggu,
        ]);
    }

    private function tahunAjaranBerikutnya(): TahunAjaran
    {
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);
        Semester::factory()->for($tahunAjaran)->create();

        return $tahunAjaran;
    }

    public function test_bk_records_a_suspension_with_the_year_and_rombel_at_that_time(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian(['catatan' => 'Rahasia BK']));

        $baris = SkorsingSiswa::query()->sole();
        $this->assertSame($skorsing->id, $baris->id);
        $this->assertSame($this->siswa->id, $baris->siswa_id);
        $this->assertSame($this->tahunAjaran->id, $baris->tahun_ajaran_id);
        $this->assertSame($this->rombel->id, $baris->rombel_id);
        $this->assertSame('2026-11-23', $baris->tanggal_mulai->toDateString());
        $this->assertSame('2026-11-27', $baris->tanggal_selesai->toDateString());
        $this->assertSame('Rahasia BK', $baris->catatan);
        $this->assertSame($this->bk->id, $baris->dicatat_oleh);
        $this->assertNull($baris->dibatalkan_pada);
    }

    public function test_recording_logs_only_the_facts_without_the_free_text(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian(['catatan' => 'Rincian pribadi']));

        $log = Activity::query()->where('event', 'skorsing_dicatat')->sole();
        $this->assertSame('kesiswaan', $log->log_name);
        $this->assertSame($this->bk->id, $log->causer_id);
        $this->assertSame($this->siswa->id, $log->subject_id);
        $this->assertSame(
            ['skorsing_id' => $skorsing->id, 'siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27'],
            $log->properties->toArray(),
        );
        $this->assertStringNotContainsString('Rincian pribadi', json_encode($log->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_only_bk_may_record_a_suspension(): void
    {
        $pembina = $this->akunGuru();
        $kepala = $this->akunGuru();
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->pembina_kesiswaan_ptk_id = $pembina->ptk->id;
        $pengaturan->kepala_sekolah_ptk_id = $kepala->ptk->id;
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);

        foreach ([$pembina, $kepala, User::factory()->operator()->create(), $this->akunGuru()] as $bukanBk) {
            try {
                $this->penjatuh()->catat($bukanBk, $this->isian());
                $this->fail('Bukan BK seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->assertSame(0, SkorsingSiswa::query()->count());
            }
        }

        $this->assertSame([], $this->kejadian);
    }

    public function test_an_unknown_student_is_rejected(): void
    {
        $this->assertCatatDitolak('siswa_id', $this->isian(['siswa_id' => 999999]));
    }

    public function test_a_student_without_a_rombel_in_that_year_is_rejected(): void
    {
        $tanpaRombel = Siswa::factory()->create();

        $this->assertCatatDitolak('siswa_id', $this->isian(['siswa_id' => $tanpaRombel->id]));
    }

    public function test_an_end_before_the_start_is_rejected(): void
    {
        $this->assertCatatDitolak('tanggal_selesai', $this->isian(['tanggal_mulai' => '2026-11-27', 'tanggal_selesai' => '2026-11-26']));
    }

    public function test_invalid_dates_are_rejected(): void
    {
        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '23-11-2026']));
        $this->assertCatatDitolak('tanggal_selesai', $this->isian(['tanggal_selesai' => null]));
    }

    public function test_a_range_across_two_school_years_is_rejected(): void
    {
        $this->tahunAjaranBerikutnya();

        $this->assertCatatDitolak('tanggal_selesai', $this->isian(['tanggal_mulai' => '2027-06-21', 'tanggal_selesai' => '2027-07-14']));
    }

    public function test_the_next_year_does_not_become_acceptable_by_ending_inside_it(): void
    {
        $this->tahunAjaranBerikutnya();

        $this->assertCatatDitolak('tanggal_selesai', $this->isian(['tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2027-07-20']));
    }

    public function test_a_date_outside_the_active_school_year_is_rejected(): void
    {
        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '2026-07-01', 'tanggal_selesai' => '2026-07-14']));
        $this->assertCatatDitolak('tanggal_selesai', $this->isian(['tanggal_mulai' => '2027-06-24', 'tanggal_selesai' => '2027-06-28']));
    }

    public function test_a_range_whose_ends_fall_in_the_break_between_semesters_is_accepted(): void
    {
        $this->penjatuh()->catat($this->bk, $this->isian(['tanggal_mulai' => '2026-12-30', 'tanggal_selesai' => '2027-01-02']));
        $this->penjatuh()->catat($this->bk, $this->isian(['tanggal_mulai' => '2027-01-03', 'tanggal_selesai' => '2027-01-03']));

        $this->assertSame([$this->tahunAjaran->id], SkorsingSiswa::query()->pluck('tahun_ajaran_id')->unique()->values()->all());
        $this->assertSame(2, SkorsingSiswa::query()->count());
    }

    public function test_a_past_school_year_is_rejected_for_recording(): void
    {
        $lampau = TahunAjaran::factory()->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27', 'status_aktif' => false]);
        Semester::factory()->for($lampau)->create(['tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2025-12-31']);
        PenempatanRombel::factory()->for($this->siswa)->for(Rombel::factory()->for($lampau)->create())->create();

        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '2025-09-01', 'tanggal_selesai' => '2025-09-05']));
        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '2025-12-01', 'tanggal_selesai' => '2026-07-14']));
    }

    public function test_a_future_school_year_is_rejected_for_recording(): void
    {
        $depan = $this->tahunAjaranBerikutnya();
        PenempatanRombel::factory()->for($this->siswa)->for(Rombel::factory()->for($depan)->create())->create();

        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '2027-08-02', 'tanggal_selesai' => '2027-08-06']));
    }

    public function test_recording_without_an_active_school_year_is_rejected(): void
    {
        TahunAjaran::query()->update(['status_aktif' => false]);

        $this->assertCatatDitolak('tanggal_mulai', $this->isian());
    }

    public function test_cancelling_a_suspension_of_a_non_active_school_year_is_rejected(): void
    {
        $lampau = TahunAjaran::factory()->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27', 'status_aktif' => false]);
        $rombelLampau = Rombel::factory()->for($lampau)->create();
        $skorsing = SkorsingSiswa::factory()->create(['siswa_id' => $this->siswa->id, 'rombel_id' => $rombelLampau->id, 'tanggal_mulai' => '2025-09-01', 'tanggal_selesai' => '2025-09-05']);

        try {
            $this->penjatuh()->batal($this->bk, $skorsing, 'Salah catat');
            $this->fail('Pembatalan di tahun ajaran non-aktif seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('alasan', $e->errors());
        }

        $this->assertNull($skorsing->fresh()->dibatalkan_pada);
        $this->assertSame([], $this->kejadian);
    }

    public function test_cancelling_without_an_active_school_year_is_rejected(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());
        TahunAjaran::query()->update(['status_aktif' => false]);

        $this->expectException(ValidationException::class);

        try {
            $this->penjatuh()->batal($this->bk, $skorsing, 'Salah catat');
        } finally {
            $this->assertNull($skorsing->fresh()->dibatalkan_pada);
        }
    }

    public function test_a_cancel_reason_of_500_characters_is_accepted_and_501_is_rejected(): void
    {
        $panjang = $this->penjatuh()->catat($this->bk, $this->isian());

        try {
            $this->penjatuh()->batal($this->bk, $panjang, str_repeat('a', 501));
            $this->fail('Alasan 501 karakter seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('alasan', $e->errors());
        }

        $this->assertNull($panjang->fresh()->dibatalkan_pada);

        $this->penjatuh()->batal($this->bk, $panjang, str_repeat('b', 500));

        $this->assertSame(str_repeat('b', 500), $panjang->fresh()->alasan_batal);
    }

    public function test_a_basis_that_has_lapsed_is_rejected_but_waiting_and_done_are_accepted(): void
    {
        $gugur = $this->tindakLanjut($this->siswa, TahapPoin::Tahap80);
        $gugur->update(['status' => StatusTindakLanjut::Gugur]);

        $this->assertCatatDitolak('tindak_lanjut_poin_id', $this->isian(['tindak_lanjut_poin_id' => $gugur->id]));

        $gugur->update(['status' => StatusTindakLanjut::Selesai]);
        $selesai = $this->penjatuh()->catat($this->bk, $this->isian(['tindak_lanjut_poin_id' => $gugur->id]));
        $this->assertSame($gugur->id, $selesai->tindak_lanjut_poin_id);
        $this->penjatuh()->batal($this->bk, $selesai, 'Uji ulang');

        $gugur->update(['status' => StatusTindakLanjut::Menunggu]);
        $menunggu = $this->penjatuh()->catat($this->bk, $this->isian(['tindak_lanjut_poin_id' => $gugur->id]));
        $this->assertSame($gugur->id, $menunggu->tindak_lanjut_poin_id);
    }

    public function test_past_and_future_ranges_in_the_same_year_are_accepted(): void
    {
        $lampau = $this->penjatuh()->catat($this->bk, $this->isian(['tanggal_mulai' => '2026-08-03', 'tanggal_selesai' => '2026-08-07']));
        $depan = $this->penjatuh()->catat($this->bk, $this->isian(['tanggal_mulai' => '2027-02-01', 'tanggal_selesai' => '2027-02-05']));

        $this->assertSame($this->tahunAjaran->id, $lampau->tahun_ajaran_id);
        $this->assertSame($this->tahunAjaran->id, $depan->tahun_ajaran_id);
        $this->assertSame(2, SkorsingSiswa::query()->count());
    }

    public function test_a_range_across_two_semesters_of_one_year_is_accepted(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian(['tanggal_mulai' => '2026-12-28', 'tanggal_selesai' => '2027-01-06']));

        $this->assertSame($this->tahunAjaran->id, $skorsing->tahun_ajaran_id);
    }

    public function test_a_partial_overlap_with_an_active_suspension_is_rejected(): void
    {
        $this->penjatuh()->catat($this->bk, $this->isian());
        $this->kejadian = [];

        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '2026-11-25', 'tanggal_selesai' => '2026-12-02']));
        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '2026-11-18', 'tanggal_selesai' => '2026-11-23']));
    }

    public function test_a_range_covering_or_inside_an_active_suspension_is_rejected(): void
    {
        $this->penjatuh()->catat($this->bk, $this->isian());
        $this->kejadian = [];

        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '2026-11-16', 'tanggal_selesai' => '2026-12-04']));
        $this->assertCatatDitolak('tanggal_mulai', $this->isian(['tanggal_mulai' => '2026-11-24', 'tanggal_selesai' => '2026-11-25']));
    }

    public function test_overlap_with_a_cancelled_suspension_is_accepted(): void
    {
        $lama = $this->penjatuh()->catat($this->bk, $this->isian());
        $this->penjatuh()->batal($this->bk, $lama, 'Salah catat');

        $baru = $this->penjatuh()->catat($this->bk, $this->isian());

        $this->assertNotSame($lama->id, $baru->id);
    }

    public function test_adjacent_ranges_are_accepted(): void
    {
        $this->penjatuh()->catat($this->bk, $this->isian());

        $this->penjatuh()->catat($this->bk, $this->isian(['tanggal_mulai' => '2026-11-28', 'tanggal_selesai' => '2026-12-02']));
        $this->penjatuh()->catat($this->bk, $this->isian(['tanggal_mulai' => '2026-11-16', 'tanggal_selesai' => '2026-11-22']));

        $this->assertSame(3, SkorsingSiswa::query()->count());
    }

    public function test_overlap_with_another_students_suspension_is_accepted(): void
    {
        $this->penjatuh()->catat($this->bk, $this->isian());

        $this->penjatuh()->catat($this->bk, $this->isian(['siswa_id' => $this->siswaBaru()->id]));

        $this->assertSame(2, SkorsingSiswa::query()->count());
    }

    public function test_a_valid_basis_of_phase_80_is_accepted(): void
    {
        $dasar = $this->tindakLanjut($this->siswa, TahapPoin::Tahap80);

        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian(['tindak_lanjut_poin_id' => $dasar->id]));

        $this->assertSame($dasar->id, $skorsing->fresh()->tindak_lanjut_poin_id);
    }

    public function test_a_basis_of_another_student_is_rejected(): void
    {
        $dasar = $this->tindakLanjut($this->siswaBaru(), TahapPoin::Tahap80);

        $this->assertCatatDitolak('tindak_lanjut_poin_id', $this->isian(['tindak_lanjut_poin_id' => $dasar->id]));
    }

    public function test_a_basis_that_is_not_phase_80_is_rejected(): void
    {
        $dasar = $this->tindakLanjut($this->siswa, TahapPoin::Tahap70);

        $this->assertCatatDitolak('tindak_lanjut_poin_id', $this->isian(['tindak_lanjut_poin_id' => $dasar->id]));
    }

    public function test_a_basis_of_another_school_year_is_rejected(): void
    {
        $dasar = $this->tindakLanjut($this->siswa, TahapPoin::Tahap80, $this->tahunAjaranBerikutnya());

        $this->assertCatatDitolak('tindak_lanjut_poin_id', $this->isian(['tindak_lanjut_poin_id' => $dasar->id]));
    }

    public function test_an_unknown_basis_is_rejected(): void
    {
        $this->assertCatatDitolak('tindak_lanjut_poin_id', $this->isian(['tindak_lanjut_poin_id' => 999999]));
    }

    public function test_cancelling_fills_the_canceller_time_and_reason_and_logs_without_the_reason(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());

        $this->penjatuh()->batal($this->bk, $skorsing, 'Salah orang, rincian rahasia');

        $baris = $skorsing->fresh();
        $this->assertNotNull($baris->dibatalkan_pada);
        $this->assertSame('2026-11-26 09:00:00', $baris->dibatalkan_pada->format('Y-m-d H:i:s'));
        $this->assertSame($this->bk->id, $baris->dibatalkan_oleh);
        $this->assertSame('Salah orang, rincian rahasia', $baris->alasan_batal);

        $log = Activity::query()->where('event', 'skorsing_dibatalkan')->sole();
        $this->assertSame('kesiswaan', $log->log_name);
        $this->assertSame($this->bk->id, $log->causer_id);
        $this->assertSame(
            ['skorsing_id' => $skorsing->id, 'siswa_id' => $this->siswa->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27'],
            $log->properties->toArray(),
        );
        $this->assertStringNotContainsString('rincian rahasia', json_encode($log->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_cancelling_accepts_an_id(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());

        $hasil = $this->penjatuh()->batal($this->bk, $skorsing->id, 'Salah catat');

        $this->assertSame($skorsing->id, $hasil->id);
        $this->assertNotNull($skorsing->fresh()->dibatalkan_pada);
    }

    public function test_cancelling_twice_is_rejected_even_with_a_stale_model(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());
        $usang = SkorsingSiswa::query()->findOrFail($skorsing->id);
        $this->penjatuh()->batal($this->bk, $skorsing, 'Salah catat');
        $this->kejadian = [];

        try {
            $this->penjatuh()->batal($this->bk, $usang, 'Sekali lagi');
            $this->fail('Pembatalan kedua seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('alasan', $e->errors());
        }

        $this->assertSame('Salah catat', $skorsing->fresh()->alasan_batal);
        $this->assertSame([], $this->kejadian);
    }

    public function test_cancelling_needs_a_reason(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());

        foreach (['', '   '] as $kosong) {
            try {
                $this->penjatuh()->batal($this->bk, $skorsing, $kosong);
                $this->fail('Alasan kosong seharusnya ditolak.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('alasan', $e->errors());
            }
        }

        $this->assertNull($skorsing->fresh()->dibatalkan_pada);
    }

    public function test_cancelling_by_someone_who_is_not_bk_is_rejected(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());

        $this->expectException(AuthorizationException::class);

        try {
            $this->penjatuh()->batal($this->akunGuru(), $skorsing, 'Salah catat');
        } finally {
            $this->assertNull($skorsing->fresh()->dibatalkan_pada);
        }
    }

    public function test_the_event_is_emitted_on_record_and_on_cancel(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());

        $this->assertCount(1, $this->kejadian);
        $this->assertSame($this->siswa->id, $this->kejadian[0]->siswaId);
        $this->assertSame('2026-11-23', $this->kejadian[0]->mulai);
        $this->assertSame('2026-11-27', $this->kejadian[0]->selesai);

        $this->penjatuh()->batal($this->bk, $skorsing, 'Salah catat');

        $this->assertCount(2, $this->kejadian);
        $this->assertSame($this->siswa->id, $this->kejadian[1]->siswaId);
        $this->assertSame('2026-11-23', $this->kejadian[1]->mulai);
        $this->assertSame('2026-11-27', $this->kejadian[1]->selesai);
    }

    public function test_the_event_is_not_emitted_when_the_outer_transaction_rolls_back(): void
    {
        try {
            DB::transaction(function (): void {
                $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());
                $this->penjatuh()->batal($this->bk, $skorsing, 'Salah catat');

                throw new RuntimeException('batal');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->kejadian);
        $this->assertSame(0, SkorsingSiswa::query()->count());
    }

    public function test_the_row_is_not_changed_after_the_placement_moves(): void
    {
        $skorsing = $this->penjatuh()->catat($this->bk, $this->isian());
        $rombelLain = Rombel::factory()->for($this->tahunAjaran)->create(['penanda' => 'Z']);
        PenempatanRombel::query()->where('siswa_id', $this->siswa->id)->update(['rombel_id' => $rombelLain->id]);

        $this->assertSame($this->rombel->id, $skorsing->fresh()->rombel_id);
    }
}
