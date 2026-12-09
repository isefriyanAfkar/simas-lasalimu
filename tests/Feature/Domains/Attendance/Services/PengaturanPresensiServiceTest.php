<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\FormatRfid;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PenutupanJurnal;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\PengaturanPresensiService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PengaturanPresensiServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_attendance_starts_with_no_start_date_and_decimal_rfid_readers(): void
    {
        $pengaturan = $this->segar();

        $this->assertNull($pengaturan->mulai_berlaku);
        $this->assertSame(FormatRfid::Desimal, $pengaturan->format_rfid);
    }

    public function test_an_operator_saves_the_settings_and_the_change_is_logged(): void
    {
        $operator = User::factory()->operator()->create();

        $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-02', 'format_rfid' => 'heksadesimal']);

        $pengaturan = $this->segar();
        $this->assertSame('2026-12-02', $pengaturan->mulai_berlaku);
        $this->assertSame(FormatRfid::Heksadesimal, $pengaturan->format_rfid);

        $activity = Activity::query()->where('event', 'pengaturan_presensi_diubah')->sole();
        $this->assertSame('presensi', $activity->log_name);
        $this->assertSame('Pengaturan presensi diubah', $activity->description);
        $this->assertTrue($activity->causer->is($operator));
        $this->assertSame(['mulai_berlaku' => '2026-12-02', 'format_rfid' => 'heksadesimal'], $activity->attribute_changes['attributes']);
        $this->assertSame(['mulai_berlaku' => null, 'format_rfid' => 'desimal'], $activity->attribute_changes['old']);
    }

    public function test_saving_without_changes_writes_no_log(): void
    {
        $operator = User::factory()->operator()->create();

        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'desimal']);

        $this->assertSame(0, Activity::query()->where('event', 'pengaturan_presensi_diubah')->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function dataTidakSah(): array
    {
        return [
            'tanggal salah' => [['mulai_berlaku' => '01-12-2026', 'format_rfid' => 'desimal'], 'mulai_berlaku'],
            'format rfid tak dikenal' => [['mulai_berlaku' => null, 'format_rfid' => 'biner'], 'format_rfid'],
            'format rfid kosong' => [['mulai_berlaku' => null, 'format_rfid' => null], 'format_rfid'],
            'tanggal jurnal salah' => [['mulai_berlaku' => null, 'format_rfid' => 'desimal', 'jurnal_mulai_berlaku' => '2026/12/01'], 'jurnal_mulai_berlaku'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('dataTidakSah')]
    public function test_invalid_settings_are_rejected(array $data, string $field): void
    {
        try {
            $this->service()->simpan(User::factory()->operator()->create(), $data);
            $this->fail('Invalid settings were saved.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field], array_keys($exception->errors()));
        }

        $this->assertSame(FormatRfid::Desimal, $this->segar()->format_rfid);
    }

    public function test_a_user_without_the_permission_cannot_save(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->service()->simpan(User::factory()->create(), ['mulai_berlaku' => '2026-12-01', 'format_rfid' => 'desimal']);
    }

    public function test_the_start_date_cannot_be_before_today(): void
    {
        $operator = User::factory()->operator()->create();

        try {
            $this->service()->simpan($operator, ['mulai_berlaku' => '2026-11-30', 'format_rfid' => 'desimal']);
            $this->fail('A start date in the past was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['mulai_berlaku' => ['Presensi berlaku mulai tidak boleh sebelum hari ini (2026-12-01).']], $exception->errors());
        }

        $this->assertNull($this->segar()->mulai_berlaku);
        $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-02', 'format_rfid' => 'desimal']);
        $this->assertSame('2026-12-02', $this->segar()->mulai_berlaku);
    }

    /**
     * 2026-12-01 is a Tuesday; arrival opens at 06:00 for both groups.
     */
    public function test_today_is_only_allowed_before_arrival_opens_today(): void
    {
        $operator = User::factory()->operator()->create();

        try {
            $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-01', 'format_rfid' => 'desimal']);
            $this->fail('Today was saved after arrival opened.');
        } catch (ValidationException $exception) {
            $this->assertSame(['mulai_berlaku' => ['Presensi hari ini sudah dibuka pukul 06.00, jadi presensi berlaku mulai paling cepat besok (2026-12-02).']], $exception->errors());
        }

        $this->assertNull($this->segar()->mulai_berlaku);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 06:00:00', 'Asia/Makassar'));
        $this->assertGalatMulai($operator, 'Presensi hari ini sudah dibuka pukul 06.00, jadi presensi berlaku mulai paling cepat besok (2026-12-02).');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:59:00', 'Asia/Makassar'));
        $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-01', 'format_rfid' => 'desimal']);
        $this->assertSame('2026-12-01', $this->segar()->mulai_berlaku);
    }

    public function test_today_closes_at_the_earliest_opening_of_either_group(): void
    {
        WaktuPresensi::query()->where('kelompok', 'ptk')->where('hari', Hari::Selasa->value)->update(['mulai_masuk' => '05:30:00']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:45:00', 'Asia/Makassar'));

        $this->assertGalatMulai(User::factory()->operator()->create(), 'Presensi hari ini sudah dibuka pukul 05.30, jadi presensi berlaku mulai paling cepat besok (2026-12-02).');
    }

    private function assertGalatMulai(User $operator, string $pesan): void
    {
        try {
            $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-01', 'format_rfid' => 'desimal']);
            $this->fail('Today was saved after arrival opened.');
        } catch (ValidationException $exception) {
            $this->assertSame(['mulai_berlaku' => [$pesan]], $exception->errors());
        }
    }

    public function test_today_is_allowed_all_day_when_today_has_no_school(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Makassar'));

        $this->service()->simpan(User::factory()->operator()->create(), ['mulai_berlaku' => '2026-12-05', 'format_rfid' => 'desimal']);

        $this->assertSame('2026-12-05', $this->segar()->mulai_berlaku);
    }

    public function test_a_start_date_already_past_is_kept_when_other_settings_change(): void
    {
        $this->aturMulai('2026-11-02');

        $this->service()->simpan(User::factory()->operator()->create(), ['mulai_berlaku' => '2026-11-02', 'format_rfid' => 'heksadesimal']);

        $this->assertSame(['2026-11-02', FormatRfid::Heksadesimal], [$this->segar()->mulai_berlaku, $this->segar()->format_rfid]);
    }

    public function test_the_start_date_cannot_be_moved_earlier_once_a_day_is_closed(): void
    {
        $operator = User::factory()->operator()->create();
        $this->aturMulai('2026-12-12');
        $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-10', 'format_rfid' => 'desimal']);
        $this->assertSame('2026-12-10', $this->segar()->mulai_berlaku);
        PenutupanPresensi::query()->create(['tanggal' => '2026-11-20', 'kelompok' => 'siswa', 'hari_sekolah' => true, 'jumlah_alpa' => 0, 'jumlah_tanpa_pulang' => 0, 'ditutup_pada' => '2026-11-20 17:01:00']);

        try {
            $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-05', 'format_rfid' => 'desimal']);
            $this->fail('The start date was moved earlier.');
        } catch (ValidationException $exception) {
            $this->assertSame(['mulai_berlaku' => ['Presensi berlaku mulai tidak boleh dimundurkan karena sudah ada hari presensi yang ditutup. Untuk hari yang terlewat, isi presensi manual.']], $exception->errors());
        }

        $this->assertSame('2026-12-10', $this->segar()->mulai_berlaku);
        $this->service()->simpan($operator, ['mulai_berlaku' => '2026-12-15', 'format_rfid' => 'desimal']);
        $this->assertSame('2026-12-15', $this->segar()->mulai_berlaku);
    }

    public function test_jurnal_mulai_berlaku_disimpan_dan_tercatat_di_log(): void
    {
        $operator = User::factory()->operator()->create();

        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'desimal', 'jurnal_mulai_berlaku' => '2026-12-01']);

        $this->assertSame('2026-12-01', $this->segar()->jurnal_mulai_berlaku);
        $activity = Activity::query()->where('event', 'pengaturan_presensi_diubah')->sole();
        $this->assertSame(['jurnal_mulai_berlaku' => '2026-12-01'], $activity->attribute_changes['attributes']);
        $this->assertSame(['jurnal_mulai_berlaku' => null], $activity->attribute_changes['old']);
    }

    public function test_jurnal_mulai_berlaku_tidak_boleh_sebelum_hari_ini_tetapi_yang_sudah_lewat_dipertahankan(): void
    {
        $operator = User::factory()->operator()->create();

        try {
            $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'desimal', 'jurnal_mulai_berlaku' => '2026-11-30']);
            $this->fail('Tanggal jurnal yang sudah lewat tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['jurnal_mulai_berlaku' => ['Jurnal mengajar berlaku mulai tidak boleh sebelum hari ini (2026-12-01).']], $exception->errors());
        }

        $this->assertNull($this->segar()->jurnal_mulai_berlaku);

        $pengaturan = $this->segar();
        $pengaturan->jurnal_mulai_berlaku = '2026-11-02';
        $pengaturan->save();
        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'heksadesimal', 'jurnal_mulai_berlaku' => '2026-11-02']);
        $this->assertSame('2026-11-02', $this->segar()->jurnal_mulai_berlaku);
    }

    public function test_jurnal_mulai_berlaku_tidak_boleh_dimundurkan_sesudah_ada_tanggal_jurnal_yang_ditutup(): void
    {
        $operator = User::factory()->operator()->create();
        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'desimal', 'jurnal_mulai_berlaku' => '2026-12-12']);
        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'desimal', 'jurnal_mulai_berlaku' => '2026-12-10']);
        $this->assertSame('2026-12-10', $this->segar()->jurnal_mulai_berlaku);
        PenutupanJurnal::query()->create(['tanggal' => '2026-11-20', 'ada_pelajaran' => true, 'ditutup_pada' => '2026-11-21 00:10:00']);

        try {
            $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'desimal', 'jurnal_mulai_berlaku' => '2026-12-05']);
            $this->fail('Tanggal jurnal dimundurkan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['jurnal_mulai_berlaku' => ['Jurnal mengajar berlaku mulai tidak boleh dimundurkan karena sudah ada tanggal jurnal yang ditutup.']], $exception->errors());
        }

        $this->assertSame('2026-12-10', $this->segar()->jurnal_mulai_berlaku);
        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'desimal', 'jurnal_mulai_berlaku' => '2026-12-15']);
        $this->assertSame('2026-12-15', $this->segar()->jurnal_mulai_berlaku);
    }

    public function test_changing_the_rfid_format_needs_a_registered_card_read_in_the_new_format(): void
    {
        $operator = User::factory()->operator()->create();
        KartuPresensi::factory()->create(['kode' => 'BC614E']);
        KartuPresensi::factory()->nonaktif()->create(['kode' => 'ABCDEF']);

        $this->assertDitolakFormat($operator, ['format_rfid' => 'heksadesimal'], 'Tempelkan satu kartu yang sudah terdaftar untuk memeriksa format baru.');
        $this->assertDitolakFormat($operator, ['format_rfid' => 'heksadesimal', 'kartu_uji' => '0012345678'], 'Kartu tidak dikenali dengan format ini. Pastikan format sesuai alat pembaca.');
        $this->assertDitolakFormat($operator, ['format_rfid' => 'heksadesimal', 'kartu_uji' => 'abcdef'], 'Kartu tidak dikenali dengan format ini. Pastikan format sesuai alat pembaca.');

        $this->service()->simpan($operator, ['mulai_berlaku' => null, 'format_rfid' => 'heksadesimal', 'kartu_uji' => ' bc614e ']);

        $this->assertSame(FormatRfid::Heksadesimal, $this->segar()->format_rfid);
        $this->assertSame('BC614E', KartuPresensi::query()->whereNull('dinonaktifkan_pada')->sole()->kode);
    }

    public function test_the_format_changes_without_a_reading_while_no_active_rfid_card_exists(): void
    {
        KartuPresensi::factory()->nonaktif()->create(['kode' => 'BC614E']);
        KartuPresensi::factory()->create(['jenis' => JenisKartu::Qr, 'kode' => '0123456789ABCDEFGHJKMNPQRS']);

        $this->service()->simpan(User::factory()->operator()->create(), ['mulai_berlaku' => null, 'format_rfid' => 'heksadesimal']);

        $this->assertSame(FormatRfid::Heksadesimal, $this->segar()->format_rfid);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertDitolakFormat(User $operator, array $data, string $pesan): void
    {
        try {
            $this->service()->simpan($operator, ['mulai_berlaku' => null, ...$data]);
            $this->fail('The RFID format was changed.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kartu_uji' => [$pesan]], $exception->errors());
        }

        $this->assertSame(FormatRfid::Desimal, $this->segar()->format_rfid);
    }

    private function aturMulai(string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    private function segar(): PengaturanPresensi
    {
        app()->forgetInstance(PengaturanPresensi::class);

        return app(PengaturanPresensi::class);
    }

    private function service(): PengaturanPresensiService
    {
        return app(PengaturanPresensiService::class);
    }
}
