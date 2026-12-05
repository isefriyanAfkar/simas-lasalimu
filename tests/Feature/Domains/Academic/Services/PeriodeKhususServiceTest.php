<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PeriodeKhususService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Today is Monday 2026-12-07 at 06:30 WIB; 2027-02-08 is a Monday. The
 * weekly schedule since 2026-11-02: Monday to Thursday and Saturday Reguler
 * (8 lessons), Friday Jumat (6 lessons), Sunday nothing. The Ramadan period
 * uses Ramadan Reguler (6 lessons) and Ramadan Jumat (4 lessons).
 */
class PeriodeKhususServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    /**
     * @var array<string, PolaJam>
     */
    private array $pola = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->operator = User::factory()->operator()->create();
        config(['app.timezone' => 'Asia/Jakarta']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));

        foreach (['Reguler' => 8, 'Jumat' => 6, 'Ramadan Reguler' => 6, 'Ramadan Jumat' => 4, 'Panjang' => 9] as $nama => $jumlah) {
            $this->pola[$nama] = $this->buatPola($nama, $jumlah);
        }

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Sabtu] as $hari) {
            $this->versi($hari, '2026-11-02', $this->pola['Reguler']);
        }

        $this->versi(Hari::Jumat, '2026-11-02', $this->pola['Jumat']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_creates_a_period_with_a_pattern_for_each_day_of_the_week(): void
    {
        $periode = $this->service()->buat($this->operator, $this->data(['konfirmasi' => true]));

        $periode = $periode->fresh();
        $this->assertSame(['Ramadan', '2027-02-08', '2027-03-09'], [$periode->nama, $periode->tanggal_mulai->toDateString(), $periode->tanggal_selesai->toDateString()]);
        $this->assertSame([
            1 => 'Ramadan Reguler',
            2 => 'Ramadan Reguler',
            3 => 'Ramadan Reguler',
            4 => 'Ramadan Reguler',
            5 => 'Ramadan Jumat',
            6 => 'Ramadan Reguler',
            7 => null,
        ], $this->hariTersimpan($periode));
    }

    public function test_fewer_lessons_than_usual_are_listed_per_day(): void
    {
        $this->assertSame([
            'Senin: 6 jam pelajaran, biasanya 8',
            'Selasa: 6 jam pelajaran, biasanya 8',
            'Rabu: 6 jam pelajaran, biasanya 8',
            'Kamis: 6 jam pelajaran, biasanya 8',
            'Jumat: 4 jam pelajaran, biasanya 6',
            'Sabtu: 6 jam pelajaran, biasanya 8',
        ], $this->service()->peringatan($this->data()));
    }

    public function test_saving_with_fewer_lessons_asks_for_a_confirmation_first(): void
    {
        try {
            $this->service()->buat($this->operator, $this->data());
            $this->fail('Expected a confirmation to be asked for.');
        } catch (ValidationException $exception) {
            $this->assertSame(['konfirmasi'], array_keys($exception->errors()));
            $this->assertSame('Senin: 6 jam pelajaran, biasanya 8', $exception->errors()['konfirmasi'][0]);
            $this->assertCount(6, $exception->errors()['konfirmasi']);
        }

        $this->assertSame(0, PeriodeKhusus::query()->count());
    }

    public function test_no_confirmation_is_asked_when_no_day_has_fewer_lessons(): void
    {
        $periode = $this->service()->buat($this->operator, $this->data(['hari' => [1 => $this->id('Panjang'), 2 => $this->id('Reguler'), 3 => $this->id('Reguler'), 4 => $this->id('Reguler'), 5 => $this->id('Jumat'), 6 => $this->id('Reguler'), 7 => $this->id('Reguler')]]));

        $this->assertNotNull($periode->fresh());
        $this->assertSame([], $this->service()->peringatan($this->data(['hari' => [1 => $this->id('Panjang'), 2 => $this->id('Reguler'), 3 => $this->id('Reguler'), 4 => $this->id('Reguler'), 5 => $this->id('Jumat'), 6 => $this->id('Reguler'), 7 => $this->id('Reguler')]])));
    }

    public function test_no_lessons_on_a_usual_school_day_is_a_warning(): void
    {
        $this->assertSame(['Sabtu: tidak ada pelajaran, biasanya 8'], $this->service()->peringatan($this->data([
            'hari' => [1 => $this->id('Reguler'), 2 => $this->id('Reguler'), 3 => $this->id('Reguler'), 4 => $this->id('Reguler'), 5 => $this->id('Jumat'), 6 => null, 7 => null],
        ])));
    }

    public function test_only_the_days_inside_the_period_are_compared(): void
    {
        $this->assertSame([
            'Senin: 6 jam pelajaran, biasanya 8',
            'Selasa: 6 jam pelajaran, biasanya 8',
        ], $this->service()->peringatan($this->data(['tanggal_mulai' => '2027-02-08', 'tanggal_selesai' => '2027-02-09'])));
    }

    public function test_the_usual_number_is_the_largest_one_the_weekly_schedule_has_inside_the_period(): void
    {
        $this->versi(Hari::Senin, '2027-02-15', $this->pola['Panjang']);

        $this->assertSame('Senin: 6 jam pelajaran, biasanya 9', $this->service()->peringatan($this->data())[0]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function dataTidakSah(): array
    {
        return [
            'nama kosong' => [['nama' => '  '], 'nama'],
            'nama 101 karakter' => [['nama' => str_repeat('a', 101)], 'nama'],
            'tanggal mulai tidak valid' => [['tanggal_mulai' => '2027-02-30'], 'tanggal_mulai'],
            'tanggal mulai kemarin' => [['tanggal_mulai' => '2026-12-06'], 'tanggal_mulai'],
            'selesai sebelum mulai' => [['tanggal_selesai' => '2027-02-07'], 'tanggal_selesai'],
            'lebih dari 366 hari' => [['tanggal_selesai' => '2028-02-09'], 'tanggal_selesai'],
            'hari bukan daftar' => [['hari' => 'semua'], 'hari'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('dataTidakSah')]
    public function test_refuses_invalid_data(array $override, string $field): void
    {
        $this->assertValidationError($field, fn () => $this->service()->buat($this->operator, $this->data(['konfirmasi' => true, ...$override])));

        $this->assertSame(0, PeriodeKhusus::query()->count());
    }

    public function test_every_day_of_the_week_must_be_chosen(): void
    {
        $data = $this->data(['konfirmasi' => true]);
        unset($data['hari'][7]);

        try {
            $this->service()->buat($this->operator, $data);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['hari.7' => ['Pilih pola jam atau Tidak ada pelajaran untuk Minggu.']], $exception->errors());
        }
    }

    public function test_a_day_with_an_unknown_pattern_is_refused(): void
    {
        $data = $this->data(['konfirmasi' => true]);
        $data['hari'][3] = 999999;

        $this->assertValidationError('hari.3', fn () => $this->service()->buat($this->operator, $data));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function rentangLain(): array
    {
        return [
            'bertumpuk satu hari di akhir' => ['2027-03-09', '2027-03-15', false],
            'bertumpuk satu hari di awal' => ['2027-02-01', '2027-02-08', false],
            'di dalamnya' => ['2027-02-10', '2027-02-12', false],
            'bersambung sesudahnya' => ['2027-03-10', '2027-03-15', true],
            'bersambung sebelumnya' => ['2027-02-01', '2027-02-07', true],
        ];
    }

    #[DataProvider('rentangLain')]
    public function test_periods_never_overlap(string $mulai, string $selesai, bool $diterima): void
    {
        $this->service()->buat($this->operator, $this->data(['konfirmasi' => true]));

        try {
            $this->service()->buat($this->operator, $this->data(['nama' => 'Ujian', 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai, 'konfirmasi' => true]));
            $this->assertTrue($diterima, 'Expected the overlap to be refused.');
        } catch (ValidationException $exception) {
            $this->assertFalse($diterima, 'Errors: '.json_encode($exception->errors()));
            $this->assertSame(['tanggal_mulai' => ['Bertabrakan dengan periode Ramadan (2027-02-08 s.d. 2027-03-09).']], $exception->errors());
        }
    }

    public function test_a_period_that_has_not_started_may_change_entirely(): void
    {
        $periode = $this->service()->buat($this->operator, $this->data(['konfirmasi' => true]));

        $this->service()->ubah($this->operator, $periode, $this->data([
            'nama' => 'Ramadan 1448 H',
            'tanggal_mulai' => '2027-02-09',
            'tanggal_selesai' => '2027-03-10',
            'hari' => [1 => $this->id('Reguler'), 2 => $this->id('Reguler'), 3 => $this->id('Reguler'), 4 => $this->id('Reguler'), 5 => $this->id('Ramadan Jumat'), 6 => $this->id('Reguler'), 7 => null],
            'konfirmasi' => true,
        ]));

        $periode = $periode->fresh();
        $this->assertSame(['Ramadan 1448 H', '2027-02-09', '2027-03-10'], [$periode->nama, $periode->tanggal_mulai->toDateString(), $periode->tanggal_selesai->toDateString()]);
        $this->assertSame('Ramadan Jumat', $this->hariTersimpan($periode)[5]);
        $this->assertSame('Reguler', $this->hariTersimpan($periode)[1]);
    }

    public function test_changing_a_period_asks_for_the_confirmation_too(): void
    {
        $periode = $this->service()->buat($this->operator, $this->data(['konfirmasi' => true]));

        $this->assertValidationError('konfirmasi', fn () => $this->service()->ubah($this->operator, $periode, $this->data(['nama' => 'Ramadan 1448 H'])));
        $this->assertSame('Ramadan', $periode->fresh()->nama);
    }

    public function test_a_period_does_not_overlap_itself_when_changed(): void
    {
        $periode = $this->service()->buat($this->operator, $this->data(['konfirmasi' => true]));

        $this->service()->ubah($this->operator, $periode, $this->data(['tanggal_selesai' => '2027-03-12', 'konfirmasi' => true]));

        $this->assertSame('2027-03-12', $periode->fresh()->tanggal_selesai->toDateString());
    }

    public function test_a_started_period_keeps_its_start_and_its_days(): void
    {
        $periode = $this->periodeBerjalan('2026-12-01', '2026-12-20');

        $this->assertValidationError('tanggal_mulai', fn () => $this->service()->ubah($this->operator, $periode, $this->dataDari($periode, ['tanggal_mulai' => '2026-12-02'])));

        $hari = $this->dataDari($periode)['hari'];
        $hari[2] = $this->id('Reguler');

        try {
            $this->service()->ubah($this->operator, $periode, $this->dataDari($periode, ['hari' => $hari]));
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['hari.2' => ['Periode ini sudah mulai berlaku, jadi pola harinya tidak bisa diubah. Akhiri periode ini dan buat periode baru.']], $exception->errors());
        }

        $this->assertSame('Ramadan Reguler', $this->hariTersimpan($periode)[2]);
    }

    /**
     * Before the first slot of today, the earliest date a change takes effect
     * is today, so a started period may end yesterday at the earliest.
     *
     * @return array<string, array{string, bool}>
     */
    public static function tanggalSelesaiBaru(): array
    {
        return [
            'diperpanjang' => ['2026-12-31', true],
            'dipendekkan sampai kemarin' => ['2026-12-06', true],
            'dipendekkan sampai lusa kemarin' => ['2026-12-05', false],
        ];
    }

    #[DataProvider('tanggalSelesaiBaru')]
    public function test_a_started_period_may_still_end_earlier_or_later(string $selesai, bool $diterima): void
    {
        $periode = $this->periodeBerjalan('2026-12-01', '2026-12-20');

        try {
            $this->service()->ubah($this->operator, $periode, $this->dataDari($periode, ['tanggal_selesai' => $selesai, 'nama' => 'Ramadan 1448 H']));
            $this->assertTrue($diterima, 'Expected the change to be refused.');
            $this->assertSame([$selesai, 'Ramadan 1448 H'], [$periode->fresh()->tanggal_selesai->toDateString(), $periode->fresh()->nama]);
        } catch (ValidationException $exception) {
            $this->assertFalse($diterima, 'Errors: '.json_encode($exception->errors()));
            $this->assertSame(['tanggal_selesai' => ['Tanggal selesai paling cepat 2026-12-06: hari yang sudah berjalan tidak bisa diubah.']], $exception->errors());
        }
    }

    public function test_a_period_that_has_ended_cannot_be_extended_over_past_days(): void
    {
        $periode = $this->periodeBerjalan('2026-11-01', '2026-11-20');

        $this->assertValidationError('tanggal_selesai', fn () => $this->service()->ubah($this->operator, $periode, $this->dataDari($periode, ['tanggal_selesai' => '2026-12-20'])));
        $this->assertSame('2026-11-20', $periode->fresh()->tanggal_selesai->toDateString());
    }

    /**
     * 06:50: the weekly Monday (Reguler) starts at 07:00, so today may still
     * change; a period from today whose Monday pattern starts at 06:30 would
     * make today a day already under way.
     *
     * @return array<string, array{string, bool}>
     */
    public static function polaHariIni(): array
    {
        return [
            'pola baru sudah mulai' => ['06:30', false],
            'pola baru belum mulai' => ['07:30', true],
        ];
    }

    #[DataProvider('polaHariIni')]
    public function test_a_period_from_today_needs_todays_new_first_slot_not_started_either(string $mulaiPola, bool $diterima): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:50:00', 'Asia/Jakarta'));
        $pola = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Hari Ini', 'slot' => [['jenis' => 'pelajaran', 'mulai' => $mulaiPola, 'selesai' => '14:00']]]);
        $data = $this->data(['tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-13', 'konfirmasi' => true]);
        $data['hari'][1] = $pola->getKey();

        $this->assertSame($diterima ? '2026-12-07' : '2026-12-08', $this->service()->tanggalMulaiTerawal($data['hari']));

        try {
            $this->service()->buat($this->operator, $data);
            $this->assertTrue($diterima, 'Expected the period to be refused.');
        } catch (ValidationException $exception) {
            $this->assertFalse($diterima, 'Errors: '.json_encode($exception->errors()));
            $this->assertSame(['tanggal_mulai' => ['Periode baru berlaku paling cepat 2026-12-08.']], $exception->errors());
        }
    }

    /**
     * 07:10: the period from today starts its Monday at 07:30, but deleting
     * it would hand today to the weekly Reguler, under way since 07:00.
     */
    public function test_deleting_a_period_from_today_is_refused_once_the_weekly_day_has_started(): void
    {
        $siang = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Siang', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '14:00']]]);
        $periode = $this->periodeBerjalan('2026-12-07', '2026-12-13', [1 => $siang->getKey()]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 07:10:00', 'Asia/Jakarta'));

        $this->assertFalse($this->service()->sudahMulai($periode));
        $this->assertFalse($this->service()->bolehDihapus($periode));

        try {
            $this->service()->hapus($this->operator, $periode);
            $this->fail('Expected the deletion to be refused.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame(JamPelajaran::PESAN_HARI_INI, $exception->getMessage());
        }

        $this->assertNotNull($periode->fresh());
    }

    public function test_deleting_a_period_from_today_is_allowed_before_either_day_starts(): void
    {
        $siang = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Siang', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '14:00']]]);
        $periode = $this->periodeBerjalan('2026-12-07', '2026-12-13', [1 => $siang->getKey()]);

        $this->assertTrue($this->service()->bolehDihapus($periode));
        $this->service()->hapus($this->operator, $periode);

        $this->assertNull($periode->fresh());
    }

    /**
     * 06:50: the running period's Monday starts at 07:00 (not yet), but the
     * weekly Monday has become Pagi, under way since 06:30. Ending the
     * period yesterday would hand today to it.
     */
    public function test_ending_a_running_period_yesterday_is_refused_once_the_weekly_day_has_started(): void
    {
        $pagi = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Pagi', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '06:30', 'selesai' => '14:00']]]);
        $this->versi(Hari::Senin, '2026-11-30', $pagi);
        $periode = $this->periodeBerjalan('2026-12-01', '2026-12-20');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:50:00', 'Asia/Jakarta'));

        try {
            $this->service()->ubah($this->operator, $periode, $this->dataDari($periode, ['tanggal_selesai' => '2026-12-06']));
            $this->fail('Expected the change to be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal_selesai' => ['Jam pelajaran hari ini sudah dimulai menurut jadwal lama atau jadwal baru, jadi perubahan ini tidak boleh mengenai hari ini. Pilih tanggal selesai paling cepat hari ini.']], $exception->errors());
        }

        $this->assertSame('2026-12-20', $periode->fresh()->tanggal_selesai->toDateString());
    }

    /**
     * 06:50: Senin mingguan (Reguler, 07:00) belum mulai, tetapi Senin
     * periode yang sudah selesai kemarin memakai Pagi (06:30), yang sudah
     * mulai. Memperpanjangnya sampai hari ini akan mengganti hari yang sudah
     * berjalan; tanggal mulainya terkunci, jadi petunjuknya di tanggal
     * selesai.
     */
    public function test_extending_an_ended_period_over_today_points_at_the_end_date(): void
    {
        $pagi = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Pagi', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '06:30', 'selesai' => '14:00']]]);
        $periode = $this->periodeBerjalan('2026-11-23', '2026-12-06', [1 => $pagi->getKey()]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:50:00', 'Asia/Jakarta'));

        try {
            $this->service()->ubah($this->operator, $periode, $this->dataDari($periode, ['tanggal_selesai' => '2026-12-20']));
            $this->fail('Expected the change to be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal_selesai' => ['Jam pelajaran hari ini sudah dimulai menurut jadwal lama atau jadwal baru, jadi perubahan ini tidak boleh mengenai hari ini. Pilih tanggal selesai paling lambat kemarin.']], $exception->errors());
        }

        $this->assertSame('2026-12-06', $periode->fresh()->tanggal_selesai->toDateString());
    }

    /**
     * 07:10: periode dari hari ini memulai Seninnya pukul 07:30 (belum),
     * tetapi memundurkan tanggal mulainya ke besok menyerahkan hari ini ke
     * Reguler mingguan, yang sudah berjalan sejak 07:00.
     */
    public function test_moving_the_start_of_a_period_from_today_to_tomorrow_points_at_the_start_date(): void
    {
        $siang = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Siang', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '14:00']]]);
        $periode = $this->periodeBerjalan('2026-12-07', '2026-12-13', [1 => $siang->getKey()]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 07:10:00', 'Asia/Jakarta'));

        try {
            $this->service()->ubah($this->operator, $periode, $this->dataDari($periode, ['tanggal_mulai' => '2026-12-08']));
            $this->fail('Expected the change to be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal_mulai' => ['Jam pelajaran hari ini sudah dimulai menurut jadwal lama atau jadwal baru, jadi perubahan ini tidak boleh mengenai hari ini. Pilih tanggal mulai paling lambat hari ini.']], $exception->errors());
        }

        $this->assertSame('2026-12-07', $periode->fresh()->tanggal_mulai->toDateString());
    }

    public function test_a_running_period_may_be_renamed_after_today_has_started(): void
    {
        $periode = $this->periodeBerjalan('2026-12-01', '2026-12-20');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));

        $this->service()->ubah($this->operator, $periode, $this->dataDari($periode, ['nama' => 'Ramadan 1448 H']));

        $this->assertSame('Ramadan 1448 H', $periode->fresh()->nama);
    }

    public function test_a_period_that_has_not_started_can_be_deleted(): void
    {
        $periode = $this->service()->buat($this->operator, $this->data(['konfirmasi' => true]));

        $this->service()->hapus($this->operator, $periode);

        $this->assertNull($periode->fresh());
        $this->assertSame(0, HariPeriodeKhusus::query()->count());
        $log = Activity::query()->where('event', 'deleted')->where('subject_type', $periode->getMorphClass())->sole();
        $this->assertSame('Periode khusus Ramadan (2027-02-08 s.d. 2027-03-09)', $log->properties['label']);
    }

    public function test_a_started_period_cannot_be_deleted(): void
    {
        $periode = $this->periodeBerjalan('2026-12-01', '2026-12-20');

        try {
            $this->service()->hapus($this->operator, $periode);
            $this->fail('Expected the deletion to be refused.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Periode khusus ini sudah mulai berlaku dan tidak bisa dihapus. Ubah tanggal selesainya kalau ingin mengakhirinya lebih cepat.', $exception->getMessage());
        }

        $this->assertNotNull($periode->fresh());
    }

    public function test_the_days_are_logged_with_the_warnings_that_were_confirmed(): void
    {
        $periode = $this->service()->buat($this->operator, $this->data(['konfirmasi' => true]));

        $log = Activity::query()->where('event', 'periode_khusus_hari_diubah')->sole();
        $this->assertSame('Pola hari periode khusus diubah', $log->description);
        $this->assertTrue($log->subject->is($periode));
        $this->assertTrue($log->causer->is($this->operator));
        $this->assertSame([
            'Senin: Ramadan Reguler',
            'Selasa: Ramadan Reguler',
            'Rabu: Ramadan Reguler',
            'Kamis: Ramadan Reguler',
            'Jumat: Ramadan Jumat',
            'Sabtu: Ramadan Reguler',
            'Minggu: Tidak ada pelajaran',
        ], $log->attribute_changes['attributes']['hari']);
        $this->assertSame([], $log->attribute_changes['old']['hari']);
        $this->assertCount(6, $log->properties['peringatan']);
        $this->assertSame('Periode khusus Ramadan (2027-02-08 s.d. 2027-03-09)', $log->properties['label']);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(array $override = []): array
    {
        return [
            'nama' => 'Ramadan',
            'tanggal_mulai' => '2027-02-08',
            'tanggal_selesai' => '2027-03-09',
            'hari' => [
                1 => $this->id('Ramadan Reguler'),
                2 => $this->id('Ramadan Reguler'),
                3 => $this->id('Ramadan Reguler'),
                4 => $this->id('Ramadan Reguler'),
                5 => $this->id('Ramadan Jumat'),
                6 => $this->id('Ramadan Reguler'),
                7 => null,
            ],
            'konfirmasi' => false,
            ...$override,
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function dataDari(PeriodeKhusus $periode, array $override = []): array
    {
        $hari = [];

        foreach ($periode->hari()->get() as $baris) {
            $hari[$baris->hari->value] = $baris->pola_jam_id;
        }

        return [
            'nama' => $periode->nama,
            'tanggal_mulai' => $periode->tanggal_mulai->toDateString(),
            'tanggal_selesai' => $periode->tanggal_selesai->toDateString(),
            'hari' => $hari,
            'konfirmasi' => true,
            ...$override,
        ];
    }

    /**
     * A period stored directly, for dates the service would no longer accept.
     *
     * @param  array<int, int|null>  $hariLain  days that differ from the Ramadan days of data()
     */
    private function periodeBerjalan(string $mulai, string $selesai, array $hariLain = []): PeriodeKhusus
    {
        $periode = PeriodeKhusus::query()->create(['nama' => 'Ramadan', 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);

        foreach (array_replace($this->data()['hari'], $hariLain) as $hari => $polaJamId) {
            HariPeriodeKhusus::query()->create(['periode_khusus_id' => $periode->getKey(), 'hari' => $hari, 'pola_jam_id' => $polaJamId]);
        }

        return $periode;
    }

    /**
     * @return array<int, string|null>
     */
    private function hariTersimpan(PeriodeKhusus $periode): array
    {
        $hasil = [];

        foreach ($periode->hari()->with('polaJam')->get() as $baris) {
            $hasil[$baris->hari->value] = $baris->polaJam?->nama;
        }

        return $hasil;
    }

    /**
     * $jumlah lessons of 30 minutes from 07:00.
     */
    private function buatPola(string $nama, int $jumlah): PolaJam
    {
        $slot = [];

        for ($i = 0; $i < $jumlah; $i++) {
            $slot[] = [
                'jenis' => 'pelajaran',
                'mulai' => CarbonImmutable::parse('2026-12-07 07:00')->addMinutes($i * 30)->format('H:i'),
                'selesai' => CarbonImmutable::parse('2026-12-07 07:00')->addMinutes(($i + 1) * 30)->format('H:i'),
            ];
        }

        return app(PolaJamService::class)->buat($this->operator, ['nama' => $nama, 'slot' => $slot]);
    }

    private function versi(Hari $hari, string $berlakuMulai, PolaJam $pola): void
    {
        PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => $berlakuMulai, 'pola_jam_id' => $pola->getKey()]);
    }

    private function id(string $nama): int
    {
        return (int) $this->pola[$nama]->getKey();
    }

    private function service(): PeriodeKhususService
    {
        return app(PeriodeKhususService::class);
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
