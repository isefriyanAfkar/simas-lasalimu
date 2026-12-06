<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Services\HariPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\SlotJamPelajaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * December 2026: the 7th and the 14th are Mondays, the 8th a Tuesday, the
 * 13th a Sunday. Versions are stored directly as fixtures here; their rules
 * are PolaJamMingguanServiceTest's.
 */
class JamPelajaranTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->operator = User::factory()->operator()->create();
        config(['app.timezone' => 'Asia/Jakarta']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_mingguan_pada_memuat_hari_berpola_dengan_semua_slotnya_mengabaikan_libur_dan_periode_khusus(): void
    {
        $senin = $this->polaSenin();
        $this->versi(Hari::Senin, '2026-11-02', $senin);
        $this->versi(Hari::Rabu, '2026-11-02', $this->pola('Rabu lama'));
        $this->versi(Hari::Rabu, '2026-12-09', $this->pola('Rabu baru'));
        $this->versi(Hari::Jumat, '2026-12-11', $this->pola('Jumat mulai depan'));
        $this->versi(Hari::Sabtu, '2026-11-02', null);
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'kelompok' => null]);
        $this->periode('2026-12-01', '2026-12-31', []);

        $mingguan = $this->jamPelajaran()->mingguanPada('2026-12-07');

        $this->assertSame([Hari::Senin->value, Hari::Rabu->value, Hari::Jumat->value], array_keys($mingguan));
        $this->assertSame(['Senin', 'Rabu baru', 'Jumat mulai depan'], array_map(fn (HariPelajaran $hari): ?string => $hari->nama, array_values($mingguan)));
        $this->assertSame(['2026-12-07', '2026-12-09', '2026-12-11'], array_map(fn (HariPelajaran $hari): string => $hari->tanggal, array_values($mingguan)));
        $this->assertSame([
            [null, '07:00', '08:00', 'upacara'],
            [1, '08:00', '08:45', 'pelajaran'],
            [2, '08:45', '09:30', 'pelajaran'],
            [3, '09:30', '10:15', 'pelajaran'],
            [null, '10:15', '10:30', 'istirahat'],
            [4, '10:30', '11:15', 'pelajaran'],
            [5, '11:15', '12:00', 'pelajaran'],
            [6, '12:00', '12:45', 'pelajaran'],
            [7, '12:45', '13:30', 'pelajaran'],
            [null, '13:30', '13:45', 'apel'],
        ], $this->ringkas($mingguan[Hari::Senin->value]));
    }

    public function test_a_day_without_a_version_has_no_lessons(): void
    {
        $hari = $this->jamPelajaran()->untuk('2026-12-08');

        $this->assertSame(SumberJamPelajaran::TanpaPola, $hari->sumber);
        $this->assertNull($hari->nama);
        $this->assertSame([], $hari->slot);
        $this->assertFalse($hari->adaPelajaran());
    }

    public function test_the_version_in_force_gives_the_slots_with_their_lesson_number(): void
    {
        $this->versi(Hari::Senin, '2026-12-07', $this->polaSenin());

        $hari = $this->jamPelajaran()->untuk('2026-12-07');

        $this->assertSame(SumberJamPelajaran::Mingguan, $hari->sumber);
        $this->assertSame('Senin', $hari->nama);
        $this->assertSame([
            [null, '07:00', '08:00', 'upacara'],
            [1, '08:00', '08:45', 'pelajaran'],
            [2, '08:45', '09:30', 'pelajaran'],
            [3, '09:30', '10:15', 'pelajaran'],
            [null, '10:15', '10:30', 'istirahat'],
            [4, '10:30', '11:15', 'pelajaran'],
            [5, '11:15', '12:00', 'pelajaran'],
            [6, '12:00', '12:45', 'pelajaran'],
            [7, '12:45', '13:30', 'pelajaran'],
            [null, '13:30', '13:45', 'apel'],
        ], $this->ringkas($hari));
        $this->assertSame(7, $hari->jumlahJamPelajaran());
        $this->assertTrue($hari->adaPelajaran());
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function tanggalAntarVersi(): array
    {
        return [
            'sebelum versi pertama' => ['2026-10-26', null],
            'hari pertama versi lama' => ['2026-11-02', 'Lama'],
            'tanggal lampau' => ['2026-11-30', 'Lama'],
            'hari ini' => ['2026-12-07', 'Lama'],
            'hari pertama versi terjadwal' => ['2026-12-14', 'Baru'],
            'sesudahnya' => ['2026-12-21', 'Baru'],
        ];
    }

    #[DataProvider('tanggalAntarVersi')]
    public function test_each_date_uses_the_version_in_force_on_it(string $tanggal, ?string $pola): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->pola('Lama'));
        $this->versi(Hari::Senin, '2026-12-14', $this->pola('Baru'));

        $this->assertSame($pola, $this->jamPelajaran()->untuk($tanggal)->nama);
    }

    public function test_a_version_without_a_pattern_means_no_lessons_from_its_date(): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->pola('Lama'));
        $this->versi(Hari::Senin, '2026-12-14', null);

        $hari = $this->jamPelajaran()->untuk('2026-12-14');

        $this->assertSame(SumberJamPelajaran::TanpaPola, $hari->sumber);
        $this->assertSame([], $hari->slot);
        $this->assertSame('Lama', $this->jamPelajaran()->untuk('2026-12-07')->nama);
    }

    /**
     * @return array<string, array{KelompokPresensi|null}>
     */
    public static function semuaJenisLibur(): array
    {
        return [
            'semua kelompok' => [null],
            'khusus siswa' => [KelompokPresensi::Siswa],
            'khusus PTK' => [KelompokPresensi::Ptk],
        ];
    }

    #[DataProvider('semuaJenisLibur')]
    public function test_every_holiday_comes_before_the_weekly_schedule(?KelompokPresensi $kelompok): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'kelompok' => $kelompok]);

        $hari = $this->jamPelajaran()->untuk('2026-12-07');

        $this->assertSame(SumberJamPelajaran::Libur, $hari->sumber);
        $this->assertSame('Hari Guru', $hari->nama);
        $this->assertSame([], $hari->slot);
        $this->assertSame('Senin', $this->jamPelajaran()->untuk('2026-12-14')->nama);
    }

    /**
     * A period from Monday the 14th to Sunday the 20th: Monday Ramadan,
     * Tuesday no lessons, the rest not shown.
     *
     * @return array<string, array{string, SumberJamPelajaran, string|null, int}>
     */
    public static function tanggalSekitarPeriode(): array
    {
        return [
            'sebelum periode' => ['2026-12-07', SumberJamPelajaran::Mingguan, 'Senin', 7],
            'hari pertama periode' => ['2026-12-14', SumberJamPelajaran::PeriodeKhusus, 'Ramadan', 1],
            'tanpa pelajaran dalam periode' => ['2026-12-15', SumberJamPelajaran::PeriodeKhusus, 'Ramadan', 0],
            'sesudah periode' => ['2026-12-21', SumberJamPelajaran::Mingguan, 'Senin', 7],
        ];
    }

    #[DataProvider('tanggalSekitarPeriode')]
    public function test_a_special_period_comes_before_the_weekly_schedule_and_ends_by_itself(string $tanggal, SumberJamPelajaran $sumber, ?string $nama, int $jumlah): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        $this->versi(Hari::Selasa, '2026-11-02', $this->pola('Reguler'));
        $this->periode('2026-12-14', '2026-12-20', [1 => $this->pola('Ramadan')]);

        $hari = $this->jamPelajaran()->untuk($tanggal);

        $this->assertSame([$sumber, $nama, $jumlah], [$hari->sumber, $hari->nama, $hari->jumlahJamPelajaran()]);
    }

    public function test_a_holiday_comes_before_a_special_period(): void
    {
        $this->periode('2026-12-14', '2026-12-20', [1 => $this->pola('Ramadan')]);
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-14', 'tanggal_selesai' => '2026-12-14', 'kelompok' => KelompokPresensi::Ptk]);

        $hari = $this->jamPelajaran()->untuk('2026-12-14');

        $this->assertSame([SumberJamPelajaran::Libur, 'Hari Guru'], [$hari->sumber, $hari->nama]);
    }

    public function test_the_earliest_date_follows_the_first_slot_of_a_special_period(): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        $siang = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Siang', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45']]]);
        $this->periode('2026-12-07', '2026-12-13', [1 => $siang]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 07:30:00', 'Asia/Jakarta'));

        $this->assertSame('2026-12-07', $this->jamPelajaran()->tanggalBerlakuTerawal());
    }

    /**
     * Today, Monday, follows the Senin pattern (first slot 07:00). A change
     * of today's source is allowed while neither the old first slot nor the
     * new one has started; a change that leaves today's slots as they are
     * is always allowed.
     *
     * @return array<string, array{string, string|null, bool}>
     */
    public static function perubahanHariIni(): array
    {
        return [
            'keduanya belum mulai' => ['06:50:00', '07:30', true],
            'pola baru sudah mulai' => ['06:50:00', '06:30', false],
            'pola lama sudah mulai' => ['07:10:00', '07:30', false],
            'menjadi tanpa pelajaran sebelum mulai' => ['06:50:00', null, true],
            'menjadi tanpa pelajaran sesudah mulai' => ['07:10:00', null, false],
        ];
    }

    #[DataProvider('perubahanHariIni')]
    public function test_today_may_change_only_while_neither_the_old_nor_the_new_first_slot_has_started(string $jam, ?string $mulaiBaru, bool $boleh): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        CarbonImmutable::setTestNow(CarbonImmutable::parse("2026-12-07 {$jam}", 'Asia/Jakarta'));
        $baru = $mulaiBaru === null ? null : app(PolaJamService::class)->buat($this->operator, ['nama' => 'Baru', 'slot' => [['jenis' => 'pelajaran', 'mulai' => $mulaiBaru, 'selesai' => '14:00']]]);

        $hariBaru = $this->jamPelajaran()->hariIniDengan($baru, SumberJamPelajaran::PeriodeKhusus, 'Ramadan');

        $this->assertSame($boleh, $this->jamPelajaran()->hariIniBolehBerubahMenjadi($hariBaru));
    }

    /**
     * Saturday 2026-12-05 10:26 WITA, no pattern or schedule at all: today
     * has no lessons, so the earliest date depends on what today would
     * become.
     *
     * @return array<string, array{string, string}>
     */
    public static function hariIniBaruSabtu(): array
    {
        return [
            'pola baru sudah lewat' => ['07:15', '2026-12-06'],
            'pola baru belum mulai' => ['13:00', '2026-12-05'],
        ];
    }

    #[DataProvider('hariIniBaruSabtu')]
    public function test_the_earliest_date_for_a_change_follows_what_today_would_become(string $mulaiBaru, string $terawal): void
    {
        config(['app.timezone' => 'Asia/Makassar']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:26:00', 'Asia/Makassar'));
        $baru = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Baru', 'slot' => [['jenis' => 'pelajaran', 'mulai' => $mulaiBaru, 'selesai' => '14:00']]]);

        $hariBaru = $this->jamPelajaran()->hariIniDengan($baru, SumberJamPelajaran::Mingguan, 'Baru');

        $this->assertSame($terawal, $this->jamPelajaran()->tanggalBerlakuTerawalUntuk($hariBaru));
        $this->assertSame('2026-12-05', $this->jamPelajaran()->tanggalBerlakuTerawal());
    }

    public function test_a_change_that_keeps_todays_slots_is_allowed_after_the_start(): void
    {
        $senin = $this->polaSenin();
        $this->versi(Hari::Senin, '2026-11-02', $senin);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));

        $this->assertTrue($this->jamPelajaran()->hariIniBolehBerubahMenjadi($this->jamPelajaran()->hariIniDengan($senin, SumberJamPelajaran::PeriodeKhusus, 'Ramadan')));
    }

    public function test_on_a_holiday_today_stays_without_lessons_whatever_the_new_source(): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'kelompok' => null]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));

        $hariBaru = $this->jamPelajaran()->hariIniDengan($this->pola('Pagi'), SumberJamPelajaran::PeriodeKhusus, 'Ramadan');

        $this->assertSame([SumberJamPelajaran::Libur, []], [$hariBaru->sumber, $hariBaru->slot]);
        $this->assertTrue($this->jamPelajaran()->hariIniBolehBerubahMenjadi($hariBaru));
    }

    public function test_today_by_the_weekly_schedule_ignores_a_special_period(): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        $this->periode('2026-12-07', '2026-12-13', [1 => $this->pola('Ramadan')]);

        $hari = $this->jamPelajaran()->hariIniMenurutMingguan();

        $this->assertSame([SumberJamPelajaran::Mingguan, 'Senin', 7], [$hari->sumber, $hari->nama, $hari->jumlahJamPelajaran()]);
        $this->assertSame('Ramadan', $this->jamPelajaran()->hariIni()->nama);
    }

    public function test_the_slot_times_are_moments_in_the_school_time_zone(): void
    {
        config(['app.timezone' => 'Asia/Makassar']);
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());

        $pertama = $this->jamPelajaran()->untuk('2026-12-07')->slot[0];

        $this->assertSame('2026-12-07T07:00:00+08:00', $pertama->mulaiPada->toIso8601String());
        $this->assertSame('2026-12-07T08:00:00+08:00', $pertama->selesaiPada->toIso8601String());
    }

    public function test_today_is_the_date_on_the_school_clock(): void
    {
        config(['app.timezone' => 'Asia/Jayapura']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 23:30:00', 'UTC'));
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());

        $hari = $this->jamPelajaran()->hariIni();

        $this->assertSame('2026-12-07', $hari->tanggal);
        $this->assertSame('Senin', $hari->nama);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function jamSekarang(): array
    {
        return [
            'sebelum slot pertama' => ['2026-12-07 06:59:00', '2026-12-07'],
            'tepat slot pertama' => ['2026-12-07 07:00:00', '2026-12-08'],
            'siang' => ['2026-12-07 12:00:00', '2026-12-08'],
            'hari tanpa pelajaran' => ['2026-12-13 10:00:00', '2026-12-13'],
        ];
    }

    #[DataProvider('jamSekarang')]
    public function test_a_change_takes_effect_today_only_before_the_first_slot_starts(string $sekarang, string $terawal): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        CarbonImmutable::setTestNow(CarbonImmutable::parse($sekarang, 'Asia/Jakarta'));

        $this->assertSame($terawal, $this->jamPelajaran()->tanggalBerlakuTerawal());
    }

    public function test_on_a_holiday_a_change_may_take_effect_today(): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'kelompok' => null]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));

        $this->assertSame('2026-12-07', $this->jamPelajaran()->tanggalBerlakuTerawal());
    }

    public function test_the_versions_in_force_are_one_per_day_of_the_week(): void
    {
        $lama = $this->versi(Hari::Senin, '2026-11-02', $this->pola('Lama'));
        $berlaku = $this->versi(Hari::Senin, '2026-11-30', $this->pola('Senin'));
        $this->versi(Hari::Senin, '2026-12-14', $this->pola('Baru'));
        $jumat = $this->versi(Hari::Jumat, '2026-11-02', null);

        $this->assertEqualsCanonicalizing([$berlaku->getKey(), $jumat->getKey()], $this->jamPelajaran()->idVersiBerlaku('2026-12-07'));
        $this->assertTrue($this->jamPelajaran()->versiMingguan(Hari::Senin, '2026-12-07')?->is($berlaku));
        $this->assertTrue($this->jamPelajaran()->versiMingguan(Hari::Senin, '2026-11-29')?->is($lama));
        $this->assertNull($this->jamPelajaran()->versiMingguan(Hari::Selasa, '2026-12-07'));
    }

    /**
     * Dua versi Senin (Senin, lalu Baru mulai tanggal 21), Selasa Reguler,
     * periode Ramadan 14–20 (hanya Senin berpelajaran), dan Hari Guru pada
     * Selasa tanggal 22.
     */
    private function jadwalSatuBulan(): void
    {
        $this->versi(Hari::Senin, '2026-11-02', $this->polaSenin());
        $this->versi(Hari::Senin, '2026-12-21', $this->pola('Baru'));
        $this->versi(Hari::Selasa, '2026-11-02', $this->pola('Reguler'));
        $this->periode('2026-12-14', '2026-12-20', [1 => $this->pola('Ramadan')]);
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-22', 'tanggal_selesai' => '2026-12-22', 'kelompok' => KelompokPresensi::Ptk]);
    }

    public function test_a_range_gives_every_date_by_the_same_order_as_one_date(): void
    {
        $this->jadwalSatuBulan();

        $rentang = $this->jamPelajaran()->antara('2026-12-07', '2026-12-22');

        $this->assertSame([
            '2026-12-07' => ['mingguan', 'Senin', 7],
            '2026-12-08' => ['mingguan', 'Reguler', 1],
            '2026-12-09' => ['tanpa_pola', null, 0],
            '2026-12-10' => ['tanpa_pola', null, 0],
            '2026-12-11' => ['tanpa_pola', null, 0],
            '2026-12-12' => ['tanpa_pola', null, 0],
            '2026-12-13' => ['tanpa_pola', null, 0],
            '2026-12-14' => ['periode_khusus', 'Ramadan', 1],
            '2026-12-15' => ['periode_khusus', 'Ramadan', 0],
            '2026-12-16' => ['periode_khusus', 'Ramadan', 0],
            '2026-12-17' => ['periode_khusus', 'Ramadan', 0],
            '2026-12-18' => ['periode_khusus', 'Ramadan', 0],
            '2026-12-19' => ['periode_khusus', 'Ramadan', 0],
            '2026-12-20' => ['periode_khusus', 'Ramadan', 0],
            '2026-12-21' => ['mingguan', 'Baru', 1],
            '2026-12-22' => ['libur', 'Hari Guru', 0],
        ], array_map(fn (HariPelajaran $hari): array => [$hari->sumber->value, $hari->nama, $hari->jumlahJamPelajaran()], $rentang));
        $this->assertSame('2026-12-21', $rentang['2026-12-21']->tanggal);
        $this->assertSame('2026-12-21T07:00:00+07:00', $rentang['2026-12-21']->slot[0]->mulaiPada->toIso8601String());
    }

    public function test_a_range_reads_the_same_number_of_queries_however_long_it_is(): void
    {
        $this->jadwalSatuBulan();

        $this->assertSame($this->jumlahQuery('2026-12-07', '2026-12-22'), $this->jumlahQuery('2026-12-07', '2027-03-31'));
    }

    public function test_a_reversed_range_has_no_dates(): void
    {
        $this->jadwalSatuBulan();

        $this->assertSame([], $this->jamPelajaran()->antara('2026-12-22', '2026-12-07'));
    }

    private function jumlahQuery(string $dari, string $sampai): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->jamPelajaran()->antara($dari, $sampai);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function polaSenin(): PolaJam
    {
        return app(PolaJamService::class)->buat($this->operator, ['nama' => 'Senin', 'slot' => [
            ['jenis' => 'upacara', 'mulai' => '07:00', 'selesai' => '08:00'],
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'],
            ['jenis' => 'pelajaran', 'mulai' => '08:45', 'selesai' => '09:30'],
            ['jenis' => 'pelajaran', 'mulai' => '09:30', 'selesai' => '10:15'],
            ['jenis' => 'istirahat', 'mulai' => '10:15', 'selesai' => '10:30'],
            ['jenis' => 'pelajaran', 'mulai' => '10:30', 'selesai' => '11:15'],
            ['jenis' => 'pelajaran', 'mulai' => '11:15', 'selesai' => '12:00'],
            ['jenis' => 'pelajaran', 'mulai' => '12:00', 'selesai' => '12:45'],
            ['jenis' => 'pelajaran', 'mulai' => '12:45', 'selesai' => '13:30'],
            ['jenis' => 'apel', 'mulai' => '13:30', 'selesai' => '13:45'],
        ]]);
    }

    private function pola(string $nama): PolaJam
    {
        return app(PolaJamService::class)->buat($this->operator, ['nama' => $nama, 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']]]);
    }

    private function versi(Hari $hari, string $berlakuMulai, ?PolaJam $pola): PolaJamMingguan
    {
        return PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => $berlakuMulai, 'pola_jam_id' => $pola?->getKey()]);
    }

    /**
     * A period stored directly as a fixture; the days not given have no
     * lessons.
     *
     * @param  array<int, PolaJam>  $pola  day of the week (1..7) => pattern
     */
    private function periode(string $mulai, string $selesai, array $pola): PeriodeKhusus
    {
        $periode = PeriodeKhusus::query()->create(['nama' => 'Ramadan', 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);

        foreach (Hari::cases() as $hari) {
            HariPeriodeKhusus::query()->create(['periode_khusus_id' => $periode->getKey(), 'hari' => $hari, 'pola_jam_id' => ($pola[$hari->value] ?? null)?->getKey()]);
        }

        return $periode;
    }

    /**
     * @return list<array{int|null, string, string, string}>
     */
    private function ringkas(HariPelajaran $hari): array
    {
        return array_map(fn (SlotJamPelajaran $slot): array => [$slot->jamKe, $slot->mulai, $slot->selesai, $slot->jenis->value], $hari->slot);
    }

    private function jamPelajaran(): JamPelajaran
    {
        return app(JamPelajaran::class);
    }
}
