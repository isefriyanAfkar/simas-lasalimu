<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PolaJamMingguanService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * December 2026: the 7th and the 14th are Mondays, the 8th a Tuesday. Today
 * is Monday the 7th at 06:30, before the Senin pattern's first slot (07:00).
 */
class PolaJamMingguanServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private PolaJam $senin;

    private PolaJam $reguler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->operator = User::factory()->operator()->create();
        config(['app.timezone' => 'Asia/Jakarta']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $this->senin = $this->pola('Senin', '07:00');
        $this->reguler = $this->pola('Reguler', '07:15');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_schedules_a_pattern_for_a_day_from_a_date(): void
    {
        $versi = $this->service()->ubah($this->operator, ['hari' => 2, 'berlaku_mulai' => '2026-12-08', 'pola_jam_id' => $this->reguler->getKey()]);

        $versi = $versi->fresh();
        $this->assertSame(Hari::Selasa, $versi->hari);
        $this->assertSame('2026-12-08', $versi->berlaku_mulai->toDateString());
        $this->assertSame($this->reguler->getKey(), $versi->pola_jam_id);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function dataTidakSah(): array
    {
        return [
            'hari kosong' => [['hari' => null], 'hari'],
            'hari 0' => [['hari' => 0], 'hari'],
            'hari 8' => [['hari' => 8], 'hari'],
            'tanggal kosong' => [['berlaku_mulai' => ''], 'berlaku_mulai'],
            'tanggal tidak valid' => [['berlaku_mulai' => '2026-12-32'], 'berlaku_mulai'],
            'tanggal kemarin' => [['berlaku_mulai' => '2026-12-06'], 'berlaku_mulai'],
            'pola tidak ada' => [['pola_jam_id' => 999999], 'pola_jam_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('dataTidakSah')]
    public function test_refuses_invalid_data(array $override, string $field): void
    {
        $this->assertValidationError($field, fn () => $this->service()->ubah($this->operator, [
            'hari' => 2,
            'berlaku_mulai' => '2026-12-08',
            'pola_jam_id' => $this->reguler->getKey(),
            ...$override,
        ]));

        $this->assertSame(0, PolaJamMingguan::query()->count());
    }

    public function test_the_earliest_date_is_named_in_the_message(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));
        $this->versiAwal(Hari::Senin, '2026-11-02', $this->senin);

        try {
            $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-07', 'pola_jam_id' => $this->reguler->getKey()]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['berlaku_mulai' => ['Jadwal baru berlaku paling cepat 2026-12-08.']], $exception->errors());
        }
    }

    /**
     * Saturday 2026-12-05 10:26 WITA, no schedule yet, so today has no
     * lessons. The earliest date is per day and per pattern: a Saturday
     * pattern whose first slot (07:15) has passed holds from tomorrow; the
     * same pattern for Monday, or a Saturday pattern from 13:00, from today.
     *
     * @return array<string, array{int, string, string}>
     */
    public static function terawalSabtu(): array
    {
        return [
            'Sabtu, pola sudah lewat' => [6, '07:15', '2026-12-06'],
            'Sabtu, pola belum mulai' => [6, '13:00', '2026-12-05'],
            'Senin, pola apa pun' => [1, '07:15', '2026-12-05'],
        ];
    }

    #[DataProvider('terawalSabtu')]
    public function test_the_earliest_date_is_per_day_and_per_pattern(int $hari, string $mulai, string $terawal): void
    {
        config(['app.timezone' => 'Asia/Makassar']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:26:00', 'Asia/Makassar'));
        $pola = $this->pola('Uji', $mulai);

        $this->assertSame($terawal, $this->service()->tanggalBerlakuTerawal(Hari::from($hari), $pola));

        if ($terawal === '2026-12-06') {
            try {
                $this->service()->ubah($this->operator, ['hari' => $hari, 'berlaku_mulai' => '2026-12-05', 'pola_jam_id' => $pola->getKey()]);
                $this->fail('Expected a validation error.');
            } catch (ValidationException $exception) {
                $this->assertSame(['berlaku_mulai' => ['Jadwal baru berlaku paling cepat 2026-12-06.']], $exception->errors());
            }
        }

        $versi = $this->service()->ubah($this->operator, ['hari' => $hari, 'berlaku_mulai' => $terawal, 'pola_jam_id' => $pola->getKey()]);
        $this->assertSame($terawal, $versi->fresh()->berlaku_mulai->toDateString());
    }

    public function test_today_is_accepted_before_the_first_slot_of_today(): void
    {
        $this->versiAwal(Hari::Senin, '2026-11-02', $this->senin);

        $versi = $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-07', 'pola_jam_id' => $this->reguler->getKey()]);

        $this->assertSame('2026-12-07', $versi->fresh()->berlaku_mulai->toDateString());
    }

    /**
     * Today has no lessons yet, so today is allowed in general, but a pattern
     * for today whose first slot has already started would hold already.
     */
    public function test_a_pattern_for_today_that_has_already_started_is_refused(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 07:20:00', 'Asia/Jakarta'));

        $this->assertValidationError('berlaku_mulai', fn () => $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-07', 'pola_jam_id' => $this->reguler->getKey()]));

        $versi = $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-07', 'pola_jam_id' => $this->pola('Siang', '13:00')->getKey()]);
        $this->assertSame('2026-12-07', $versi->fresh()->berlaku_mulai->toDateString());
    }

    public function test_saving_again_for_the_same_date_changes_that_version(): void
    {
        $versi = $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->senin->getKey()]);

        $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->reguler->getKey()]);

        $this->assertSame(1, PolaJamMingguan::query()->count());
        $this->assertSame($this->reguler->getKey(), $versi->fresh()->pola_jam_id);
    }

    /**
     * Versi yang sudah ada ('pola', 'tanpa pelajaran', atau null bila
     * belum ada), apakah pola dipilih, dan pesannya.
     *
     * @return array<string, array{?string, bool, string}>
     */
    public static function samaDenganSebelumnya(): array
    {
        return [
            'pola sama dengan versi yang berlaku' => ['pola', true, 'Pola itu sudah berlaku pada tanggal tersebut. Pilih pola lain atau tanggal lain.'],
            'tanpa pelajaran padahal belum ada versi' => [null, false, 'Hari itu belum punya jadwal pada tanggal tersebut, jadi memang tidak ada pelajaran. Pilih pola jam kalau ingin ada pelajaran.'],
            'tanpa pelajaran padahal versinya sudah tanpa pelajaran' => ['tanpa pelajaran', false, 'Hari itu memang sudah tidak ada pelajaran pada tanggal tersebut. Pilih pola jam atau tanggal lain.'],
        ];
    }

    #[DataProvider('samaDenganSebelumnya')]
    public function test_a_version_equal_to_the_one_it_replaces_is_refused(?string $versi, bool $denganPola, string $pesan): void
    {
        if ($versi !== null) {
            $this->versiAwal(Hari::Senin, '2026-11-02', $versi === 'pola' ? $this->senin : null);
        }

        try {
            $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $denganPola ? $this->senin->getKey() : null]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['berlaku_mulai' => [$pesan]], $exception->errors());
        }

        $this->assertSame($versi === null ? 0 : 1, PolaJamMingguan::query()->count());
    }

    /**
     * Senin hanya punya jadwal mulai 2027-01-04; tanpa pelajaran mulai
     * 2026-12-14 tidak mengubah apa pun, dan pesannya tidak menyangkal
     * jadwal yang sudah ada sesudah tanggal itu.
     */
    public function test_no_lessons_before_the_only_later_version_speaks_of_that_date(): void
    {
        $this->versiAwal(Hari::Senin, '2027-01-04', $this->senin);

        try {
            $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => null]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['berlaku_mulai' => ['Hari itu belum punya jadwal pada tanggal tersebut, jadi memang tidak ada pelajaran. Pilih pola jam kalau ingin ada pelajaran.']], $exception->errors());
        }

        $this->assertSame(1, PolaJamMingguan::query()->count());
    }

    public function test_the_first_day_without_a_schedule_is_the_first_day_with_no_version(): void
    {
        $this->versiAwal(Hari::Senin, '2026-11-02', $this->senin);
        $this->versiAwal(Hari::Selasa, '2026-11-03', null);
        $this->versiAwal(Hari::Kamis, '2026-11-05', $this->reguler);

        $this->assertSame(Hari::Rabu, $this->service()->hariTanpaJadwal());
    }

    public function test_there_is_no_day_without_a_schedule_when_every_day_has_a_version(): void
    {
        foreach (Hari::cases() as $hari) {
            $this->versiAwal($hari, '2026-11-02', null);
        }

        $this->assertNull($this->service()->hariTanpaJadwal());
    }

    /**
     * Senin pukul 09:00, belum ada jadwal: pola Senin (07:00) sudah lewat
     * sehingga paling cepat besok; tanpa pelajaran tidak mengubah hari ini.
     */
    public function test_the_earliest_date_can_be_asked_by_pattern_id(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));

        $this->assertSame('2026-12-08', $this->service()->tanggalBerlakuTerawalUntukId(Hari::Senin, $this->senin->getKey()));
        $this->assertSame('2026-12-07', $this->service()->tanggalBerlakuTerawalUntukId(Hari::Senin, null));
    }

    public function test_the_earliest_date_for_a_missing_pattern_id_is_null(): void
    {
        $this->assertNull($this->service()->tanggalBerlakuTerawalUntukId(Hari::Senin, 999999));
    }

    public function test_no_lessons_from_a_date_is_a_version_without_a_pattern(): void
    {
        $this->versiAwal(Hari::Sabtu, '2026-11-02', $this->reguler);

        $versi = $this->service()->ubah($this->operator, ['hari' => 6, 'berlaku_mulai' => '2026-12-12', 'pola_jam_id' => null]);

        $this->assertNull($versi->fresh()->pola_jam_id);
    }

    public function test_scheduling_is_logged_with_the_pattern_names(): void
    {
        $this->versiAwal(Hari::Senin, '2026-11-02', $this->senin);

        $versi = $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->reguler->getKey()]);
        $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => null]);

        [$dijadwalkan, $diubah] = Activity::query()->where('subject_type', $versi->getMorphClass())->orderBy('id')->get()->all();
        $this->assertSame(['jam_pelajaran_dijadwalkan', 'Jadwal jam pelajaran dijadwalkan'], [$dijadwalkan->event, $dijadwalkan->description]);
        $this->assertSame(['pola' => 'Reguler'], $dijadwalkan->attribute_changes['attributes']);
        $this->assertSame(['pola' => 'Senin'], $dijadwalkan->attribute_changes['old']);
        $this->assertSame('Jam pelajaran Senin, mulai 2026-12-14', $dijadwalkan->properties['label']);
        $this->assertTrue($dijadwalkan->causer->is($this->operator));
        $this->assertSame(['jam_pelajaran_diubah', 'Jadwal jam pelajaran diubah'], [$diubah->event, $diubah->description]);
        $this->assertSame(['pola' => 'Tidak ada pelajaran'], $diubah->attribute_changes['attributes']);
        $this->assertSame(['pola' => 'Reguler'], $diubah->attribute_changes['old']);
    }

    public function test_a_scheduled_version_can_be_cancelled_and_the_cancellation_is_logged(): void
    {
        $versi = $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->senin->getKey()]);

        $this->service()->batalkan($this->operator, $versi);

        $this->assertNull($versi->fresh());
        $log = Activity::query()->where('event', 'jam_pelajaran_dibatalkan')->sole();
        $this->assertSame('Jadwal jam pelajaran dibatalkan', $log->description);
        $this->assertSame('Jam pelajaran Senin, mulai 2026-12-14', $log->properties['label']);
        $this->assertSame(['pola' => 'Senin'], $log->attribute_changes['old']);
    }

    /**
     * "Started" is the same everywhere: dated before the earliest date a
     * change may take effect. A version dated today has started once today's
     * first slot (07:00) has.
     *
     * @return array<string, array{string, string}>
     */
    public static function versiYangSudahBerlaku(): array
    {
        return [
            'hari ini sesudah slot pertama' => ['2026-12-07', '07:30:00'],
            'lampau' => ['2026-11-02', '06:30:00'],
        ];
    }

    #[DataProvider('versiYangSudahBerlaku')]
    public function test_a_version_whose_date_has_come_cannot_be_cancelled(string $tanggal, string $jam): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse("2026-12-07 {$jam}", 'Asia/Jakarta'));
        $versi = $this->versiAwal(Hari::Senin, $tanggal, $this->senin);

        try {
            $this->service()->batalkan($this->operator, $versi);
            $this->fail('Expected the cancellation to be refused.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Jadwal ini sudah mulai berlaku dan tidak bisa dibatalkan.', $exception->getMessage());
        }

        $this->assertNotNull($versi->fresh());
    }

    public function test_a_version_dated_today_can_be_cancelled_before_todays_first_slot(): void
    {
        $versi = $this->versiAwal(Hari::Senin, '2026-12-07', $this->senin);

        $this->service()->batalkan($this->operator, $versi);

        $this->assertNull($versi->fresh());
    }

    /**
     * 06:30: today's version (Siang, from 13:00) has not started, but
     * cancelling it would hand today back to Pagi, under way since 06:00.
     */
    public function test_cancelling_todays_version_is_refused_when_the_previous_pattern_has_started(): void
    {
        $this->versiAwal(Hari::Senin, '2026-11-02', $this->pola('Pagi', '06:00'));
        $versi = $this->versiAwal(Hari::Senin, '2026-12-07', $this->pola('Siang', '13:00'));

        try {
            $this->service()->batalkan($this->operator, $versi);
            $this->fail('Expected the cancellation to be refused.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame(JamPelajaran::PESAN_HARI_INI, $exception->getMessage());
        }

        $this->assertNotNull($versi->fresh());
    }

    /**
     * 07:20: a special period gives today no lessons, so a weekly version
     * from today does not touch today, even though its pattern (07:15)
     * would already have started.
     */
    public function test_a_weekly_version_from_today_is_allowed_when_a_special_period_covers_today(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 07:20:00', 'Asia/Jakarta'));
        $periode = PeriodeKhusus::query()->create(['nama' => 'Ujian', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-11']);

        foreach (Hari::cases() as $hari) {
            HariPeriodeKhusus::query()->create(['periode_khusus_id' => $periode->getKey(), 'hari' => $hari, 'pola_jam_id' => null]);
        }

        $versi = $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-07', 'pola_jam_id' => $this->reguler->getKey()]);

        $this->assertSame('2026-12-07', $versi->fresh()->berlaku_mulai->toDateString());
    }

    public function test_a_concurrent_first_save_for_the_same_day_and_date_ends_as_a_field_error(): void
    {
        PolaJamMingguan::creating(function (PolaJamMingguan $versi): void {
            DB::table('pola_jam_mingguan')->insert(['hari' => $versi->hari->value, 'berlaku_mulai' => $versi->berlaku_mulai->toDateString(), 'pola_jam_id' => null]);
        });

        try {
            $this->service()->ubah($this->operator, ['hari' => 2, 'berlaku_mulai' => '2026-12-08', 'pola_jam_id' => $this->reguler->getKey()]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['berlaku_mulai'], array_keys($exception->errors()));
        }

        $this->assertSame(0, PolaJamMingguan::query()->count());
    }

    public function test_cancelling_a_version_already_cancelled_says_so(): void
    {
        $versi = $this->service()->ubah($this->operator, ['hari' => 1, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->senin->getKey()]);
        $basi = PolaJamMingguan::query()->findOrFail($versi->getKey());
        $this->service()->batalkan($this->operator, $versi);

        $this->expectException(PelanggaranAturanAkademik::class);
        $this->expectExceptionMessage('Jadwal ini sudah dibatalkan.');

        $this->service()->batalkan($this->operator, $basi);
    }

    private function pola(string $nama, string $mulai): PolaJam
    {
        $selesai = CarbonImmutable::parse("2026-12-07 {$mulai}")->addMinutes(45)->format('H:i');

        return app(PolaJamService::class)->buat($this->operator, ['nama' => $nama, 'slot' => [['jenis' => 'pelajaran', 'mulai' => $mulai, 'selesai' => $selesai]]]);
    }

    /**
     * A version stored directly, for dates the service would no longer
     * accept.
     */
    private function versiAwal(Hari $hari, string $berlakuMulai, ?PolaJam $pola): PolaJamMingguan
    {
        return PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => $berlakuMulai, 'pola_jam_id' => $pola?->getKey()]);
    }

    private function service(): PolaJamMingguanService
    {
        return app(PolaJamMingguanService::class);
    }

    private function assertValidationError(string $field, callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), 'Errors: '.json_encode($exception->errors()));

            return;
        }

        $this->fail("Expected a validation error on [{$field}].");
    }
}
