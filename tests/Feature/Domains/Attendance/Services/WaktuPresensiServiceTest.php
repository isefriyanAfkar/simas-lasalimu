<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\JadwalPresensi;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\WaktuPresensiService;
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
 * Today is Tuesday 2026-12-01, 10:00; arrival opened at 06:00.
 */
class WaktuPresensiServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Semester::factory()->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Makassar'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_the_migration_writes_a_week_for_each_group_in_force_from_the_start(): void
    {
        $baris = WaktuPresensi::query()->orderBy('kelompok')->orderBy('hari')->get()
            ->map(fn (WaktuPresensi $waktu): array => [$waktu->kelompok->value, $waktu->hari->value, $waktu->berlaku_mulai, $waktu->hari_sekolah, $waktu->mulai_masuk, $waktu->batas_masuk, $waktu->mulai_pulang, $waktu->batas_pulang])
            ->all();

        $hariSekolah = fn (string $kelompok, int $hari): array => [$kelompok, $hari, null, true, '06:00:00', '07:15:00', '14:00:00', '17:00:00'];
        $libur = fn (string $kelompok, int $hari): array => [$kelompok, $hari, null, false, null, null, null, null];

        $this->assertSame([
            $hariSekolah('ptk', 1), $hariSekolah('ptk', 2), $hariSekolah('ptk', 3), $hariSekolah('ptk', 4), $hariSekolah('ptk', 5), $libur('ptk', 6), $libur('ptk', 7),
            $hariSekolah('siswa', 1), $hariSekolah('siswa', 2), $hariSekolah('siswa', 3), $hariSekolah('siswa', 4), $hariSekolah('siswa', 5), $libur('siswa', 6), $libur('siswa', 7),
        ], $baris);
    }

    public function test_a_change_is_a_new_version_from_the_chosen_date_and_the_old_one_stays(): void
    {
        $senin = $this->awal(KelompokPresensi::Siswa, Hari::Senin);

        $baru = $this->service()->ubah($senin, [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-07']);

        $this->assertFalse($baru->is($senin));
        $this->assertSame(['2026-12-07', '07:30:00'], [$baru->berlaku_mulai?->toDateString(), $baru->batas_masuk]);
        $this->assertSame([null, '07:15:00'], [$senin->refresh()->berlaku_mulai, $senin->batas_masuk]);
        $this->assertSame(2, WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Senin->value)->count());
    }

    public function test_saving_again_for_the_same_date_changes_that_version_while_it_has_not_started(): void
    {
        $senin = $this->awal(KelompokPresensi::Siswa, Hari::Senin);
        $baru = $this->service()->ubah($senin, [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-07']);

        $lagi = $this->service()->ubah($baru, [...$this->jamBiasa(), 'batas_masuk' => '07:40', 'berlaku_mulai' => '2026-12-07']);

        $this->assertTrue($lagi->is($baru));
        $this->assertSame('07:40:00', $lagi->batas_masuk);
        $this->assertSame(2, WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Senin->value)->count());
    }

    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function tanggalTerlalu(): array
    {
        return [
            'kemarin' => ['2026-12-01 10:00:00', '2026-11-30', 'Waktu presensi baru berlaku paling cepat 2026-12-02.'],
            'hari ini sesudah mulai masuk' => ['2026-12-01 06:00:00', '2026-12-01', 'Waktu presensi baru berlaku paling cepat 2026-12-02.'],
            'kosong' => ['2026-12-01 10:00:00', null, 'Berlaku mulai wajib diisi.'],
        ];
    }

    #[DataProvider('tanggalTerlalu')]
    public function test_a_version_starts_today_before_arrival_opens_or_later(string $sekarang, ?string $tanggal, string $pesan): void
    {
        app()->setLocale('id');
        CarbonImmutable::setTestNow(CarbonImmutable::parse($sekarang, 'Asia/Makassar'));
        $selasa = $this->awal(KelompokPresensi::Siswa, Hari::Selasa);

        try {
            $this->service()->ubah($selasa, [...$this->jamBiasa(), 'berlaku_mulai' => $tanggal]);
            $this->fail('A version starting too early was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['berlaku_mulai' => [$pesan]], $exception->errors());
        }

        $this->assertSame(1, WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Selasa->value)->count());
    }

    public function test_a_version_may_start_today_before_arrival_opens(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:59:00', 'Asia/Makassar'));

        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Selasa), [...$this->jamBiasa(), 'batas_masuk' => '07:00', 'berlaku_mulai' => '2026-12-01']);

        $this->assertSame('2026-12-01', $baru->berlaku_mulai?->toDateString());
    }

    /**
     * Saturday 2026-12-05 has no school, so nothing has opened today; a
     * version that makes today a school day must still be saved before its
     * own Mulai masuk.
     */
    public function test_a_version_making_today_a_school_day_must_be_saved_before_its_own_opening(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Makassar'));
        $sabtu = $this->awal(KelompokPresensi::Siswa, Hari::Sabtu);
        $data = [...$this->jamBiasa(), 'berlaku_mulai' => '2026-12-05'];

        $this->assertGalat(['berlaku_mulai' => ['Waktu presensi baru berlaku paling cepat 2026-12-06.']], fn () => $this->service()->ubah($sabtu, $data));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 06:00:00', 'Asia/Makassar'));
        $this->assertGalat(['berlaku_mulai' => ['Waktu presensi baru berlaku paling cepat 2026-12-06.']], fn () => $this->service()->ubah($sabtu, $data));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 05:59:00', 'Asia/Makassar'));
        $this->assertSame('2026-12-05', $this->service()->ubah($sabtu, $data)->berlaku_mulai?->toDateString());
    }

    /**
     * Staff have no school on Tuesdays here, students open at 06:00; at 05:30
     * a staff version for today opening at 05:00 is already too late.
     */
    public function test_the_group_without_school_today_is_checked_against_the_new_opening(): void
    {
        WaktuPresensi::query()->where('kelompok', 'ptk')->where('hari', Hari::Selasa->value)->update(['hari_sekolah' => false, 'mulai_masuk' => null, 'batas_masuk' => null, 'mulai_pulang' => null, 'batas_pulang' => null]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:30:00', 'Asia/Makassar'));

        $this->assertGalat(
            ['berlaku_mulai' => ['Waktu presensi baru berlaku paling cepat 2026-12-02.']],
            fn () => $this->service()->ubah($this->awal(KelompokPresensi::Ptk, Hari::Selasa), [...$this->jamBiasa(), 'mulai_masuk' => '05:00', 'berlaku_mulai' => '2026-12-01']),
        );
    }

    /**
     * Today is Tuesday; a Saturday version dated today holds no times today,
     * so its own opening does not matter.
     */
    public function test_the_own_opening_only_matters_for_today_s_weekday(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:30:00', 'Asia/Makassar'));

        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Sabtu), [...$this->jamBiasa(), 'mulai_masuk' => '05:00', 'berlaku_mulai' => '2026-12-01']);

        $this->assertSame('2026-12-01', $baru->berlaku_mulai?->toDateString());
    }

    /**
     * Siswa dibuka 06.00, PTK 06.30. Pukul 06.15 presensi PTK belum dibuka,
     * jadi jam PTK hari ini masih boleh diubah.
     */
    public function test_hanya_pembukaan_kelompok_itu_sendiri_yang_menentukan(): void
    {
        WaktuPresensi::query()->where('kelompok', 'ptk')->where('hari', Hari::Selasa->value)->update(['mulai_masuk' => '06:30:00']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 06:15:00', 'Asia/Makassar'));

        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Ptk, Hari::Selasa), [...$this->jamBiasa(), 'mulai_masuk' => '06:30', 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-01']);

        $this->assertSame('2026-12-01', $baru->berlaku_mulai?->toDateString());
        $this->assertGalat(
            ['berlaku_mulai' => ['Waktu presensi baru berlaku paling cepat 2026-12-02.']],
            fn () => $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Selasa), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-01']),
        );
    }

    /**
     * Selasa ini libur: tidak ada yang dibuka, dan versi mingguan baru tidak
     * berlaku hari ini, jadi jam Mulai masuknya yang sudah lewat tidak
     * menjadi soal.
     */
    public function test_versi_hari_ini_boleh_saat_hari_ini_libur(): void
    {
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01', 'kelompok' => null]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 08:00:00', 'Asia/Makassar'));

        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Selasa), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-01']);

        $this->assertSame('2026-12-01', $baru->berlaku_mulai?->toDateString());
    }

    /**
     * Hari ini siswa memakai pengecualian waktu, jadi versi mingguan siswa
     * yang baru tidak berlaku hari ini dan boleh dimulai hari ini.
     */
    public function test_versi_hari_ini_boleh_saat_hari_ini_ada_pengecualian(): void
    {
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-01', 'kelompok' => KelompokPresensi::Siswa, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '10:00:00', 'batas_pulang' => '12:00:00']);

        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Selasa), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-01']);

        $this->assertSame('2026-12-01', $baru->berlaku_mulai?->toDateString());
    }

    /**
     * Pukul 10.00 hari Selasa: versi Rabu bertanggal hari ini tidak mengubah
     * apa pun hari ini, jadi hari ini masih boleh; kemarin tidak.
     */
    public function test_versi_hari_lain_boleh_mulai_hari_ini(): void
    {
        $rabu = $this->awal(KelompokPresensi::Siswa, Hari::Rabu);

        $this->assertSame('2026-12-01', $this->service()->ubah($rabu, [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-01'])->berlaku_mulai?->toDateString());
        $this->assertGalat(
            ['berlaku_mulai' => ['Waktu presensi baru berlaku paling cepat 2026-12-01.']],
            fn () => $this->service()->ubah($rabu, [...$this->jamBiasa(), 'batas_masuk' => '07:40', 'berlaku_mulai' => '2026-11-30']),
        );
    }

    public function test_a_version_equal_to_the_one_it_replaces_is_refused(): void
    {
        $this->assertGalat(['berlaku_mulai' => ['Tidak ada yang berubah.']], fn () => $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Senin), [...$this->jamBiasa(), 'berlaku_mulai' => '2026-12-07']));
        $this->assertGalat(['berlaku_mulai' => ['Tidak ada yang berubah.']], fn () => $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Sabtu), ['hari_sekolah' => false, 'berlaku_mulai' => '2026-12-12']));

        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Senin), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-07']);
        $this->assertGalat(['berlaku_mulai' => ['Tidak ada yang berubah.']], fn () => $this->service()->ubah($baru, [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-07']));
    }

    public function test_a_scheduled_version_can_be_cancelled_and_the_cancellation_is_logged(): void
    {
        $this->actingAs($operator = User::factory()->operator()->create());
        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Senin), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-07']);

        $this->service()->batalkan($baru);

        $this->assertNull(WaktuPresensi::query()->find($baru->id));
        $log = Activity::query()->where('log_name', 'presensi')->where('event', 'deleted')->sole();
        $this->assertSame(['Jadwal waktu presensi dibatalkan', 'Waktu presensi Siswa, Senin, mulai 2026-12-07'], [$log->description, $log->getProperty('label')]);
        $this->assertTrue($log->causer->is($operator));
    }

    /**
     * Cancelled meanwhile in another tab: the second cancel gets a clear
     * message (shown as a notification), not an error page.
     */
    public function test_cancelling_a_version_already_cancelled_says_so(): void
    {
        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Senin), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-07']);
        $this->service()->batalkan($baru);

        try {
            $this->service()->batalkan($baru);
            $this->fail('No message for a version already cancelled.');
        } catch (PelanggaranAturanPresensi $exception) {
            $this->assertSame('Jadwal ini sudah dibatalkan.', $exception->getMessage());
        }
    }

    /**
     * Versi Selasa bertanggal hari ini dibuat pukul 05.00. Sebelum presensi
     * siswa dibuka (06.00) versi itu masih boleh dibatalkan, sama seperti
     * masih boleh diubah; hari ini lalu memakai versi sebelumnya.
     */
    public function test_versi_hari_ini_boleh_dibatalkan_sebelum_presensi_dibuka(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:00:00', 'Asia/Makassar'));
        $hariIni = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Selasa), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-01']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:59:00', 'Asia/Makassar'));

        $this->service()->batalkan($hariIni);

        $this->assertNull(WaktuPresensi::query()->find($hariIni->id));
        $this->assertSame('07:15:00', app(JadwalPresensi::class)->untuk(KelompokPresensi::Siswa, '2026-12-01')->jam?->batasMasuk);
    }

    public function test_a_version_already_in_force_or_starting_today_cannot_be_cancelled(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 05:00:00', 'Asia/Makassar'));
        $hariIni = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Selasa), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-01']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 06:00:00', 'Asia/Makassar'));

        foreach ([$this->awal(KelompokPresensi::Siswa, Hari::Senin), $hariIni] as $versi) {
            try {
                $this->service()->batalkan($versi);
                $this->fail('A version in force was cancelled.');
            } catch (PelanggaranAturanPresensi $exception) {
                $this->assertSame('Versi ini sudah berlaku, jadi tidak bisa dibatalkan. Jadwalkan waktu baru kalau perlu diubah.', $exception->getMessage());
            }

            $this->assertNotNull(WaktuPresensi::query()->find($versi->id));
        }
    }

    public function test_a_school_day_is_saved_with_its_four_times(): void
    {
        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Sabtu), ['hari_sekolah' => true, 'mulai_masuk' => '06:30', 'batas_masuk' => '07:00', 'mulai_pulang' => '11:30:00', 'batas_pulang' => '13:00', 'berlaku_mulai' => '2026-12-05']);

        $this->assertTrue($baru->hari_sekolah);
        $this->assertSame(['06:30:00', '07:00:00', '11:30:00', '13:00:00'], [$baru->mulai_masuk, $baru->batas_masuk, $baru->mulai_pulang, $baru->batas_pulang]);
        $this->assertFalse($this->awal(KelompokPresensi::Ptk, Hari::Sabtu)->hari_sekolah);
    }

    public function test_a_day_that_is_not_a_school_day_keeps_no_times(): void
    {
        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Ptk, Hari::Senin), ['hari_sekolah' => false, 'mulai_masuk' => '06:30', 'batas_masuk' => '07:00', 'mulai_pulang' => '11:30', 'batas_pulang' => '13:00', 'berlaku_mulai' => '2026-12-07']);

        $this->assertFalse($baru->hari_sekolah);
        $this->assertSame([null, null, null, null], [$baru->mulai_masuk, $baru->batas_masuk, $baru->mulai_pulang, $baru->batas_pulang]);
    }

    /**
     * @return array<string, array{array<string, string>, string|null, string|null}>
     */
    public static function urutanJam(): array
    {
        return [
            'batas masuk sama dengan mulai masuk' => [['mulai_masuk' => '07:00', 'batas_masuk' => '07:00'], 'batas_masuk', 'Batas masuk harus sesudah mulai masuk.'],
            'batas masuk sebelum mulai masuk' => [['mulai_masuk' => '07:00', 'batas_masuk' => '06:59'], 'batas_masuk', 'Batas masuk harus sesudah mulai masuk.'],
            'mulai pulang sebelum batas masuk' => [['batas_masuk' => '07:15', 'mulai_pulang' => '07:14'], 'mulai_pulang', 'Mulai pulang tidak boleh sebelum batas masuk.'],
            'mulai pulang sama dengan batas masuk' => [['batas_masuk' => '07:15', 'mulai_pulang' => '07:15'], null, null],
            'batas pulang sama dengan mulai pulang' => [['mulai_pulang' => '14:00', 'batas_pulang' => '14:00'], 'batas_pulang', 'Batas pulang harus sesudah mulai pulang.'],
            'batas pulang satu menit sesudah mulai pulang' => [['mulai_pulang' => '14:00', 'batas_pulang' => '14:01'], null, null],
        ];
    }

    /**
     * @param  array<string, string>  $ubahan
     */
    #[DataProvider('urutanJam')]
    public function test_the_four_times_must_follow_each_other(array $ubahan, ?string $field, ?string $pesan): void
    {
        $data = [...$this->jamBiasa(), ...$ubahan, 'berlaku_mulai' => '2026-12-07'];

        try {
            $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Senin), $data);
        } catch (ValidationException $exception) {
            $this->assertNotNull($field, 'Valid times were rejected: '.json_encode($exception->errors()));
            $this->assertSame([$field => [$pesan]], $exception->errors());
            $this->assertSame(1, WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Senin->value)->count());

            return;
        }

        $this->assertNull($field, 'Times out of order were saved.');
        $this->assertSame($data['mulai_pulang'].':00', $baru->mulai_pulang);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function jamTidakSah(): array
    {
        return [
            'tanpa nol di depan' => ['7:15'],
            'jam 24' => ['24:00'],
            'menit 60' => ['07:60'],
            'titik' => ['07.15'],
            'teks' => ['pagi'],
        ];
    }

    #[DataProvider('jamTidakSah')]
    public function test_a_time_must_be_written_as_hh_mm(mixed $jam): void
    {
        try {
            $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Senin), [...$this->jamBiasa(), 'batas_masuk' => $jam, 'berlaku_mulai' => '2026-12-07']);
            $this->fail('An invalid time was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['batas_masuk' => ['Batas masuk harus berformat JJ:MM, misalnya 07:15.']], $exception->errors());
        }
    }

    public function test_a_school_day_needs_all_four_times(): void
    {
        try {
            $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Senin), ['hari_sekolah' => true, 'mulai_masuk' => '06:00', 'batas_masuk' => '07:00', 'mulai_pulang' => '', 'berlaku_mulai' => '2026-12-07']);
            $this->fail('A school day without times was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['mulai_pulang', 'batas_pulang'], array_keys($exception->errors()));
        }
    }

    public function test_a_new_version_is_logged_with_its_date_and_times(): void
    {
        $this->actingAs($operator = User::factory()->operator()->create());

        $baru = $this->service()->ubah($this->awal(KelompokPresensi::Siswa, Hari::Senin), [...$this->jamBiasa(), 'batas_masuk' => '07:30', 'berlaku_mulai' => '2026-12-07']);

        $activity = Activity::query()->where('log_name', 'presensi')->sole();
        $this->assertTrue($activity->causer->is($operator));
        $this->assertTrue($activity->subject->is($baru));
        $this->assertSame('Waktu presensi baru dijadwalkan', $activity->description);
        $this->assertSame(['2026-12-07', '07:30:00'], [$activity->attribute_changes['attributes']['berlaku_mulai'], $activity->attribute_changes['attributes']['batas_masuk']]);
    }

    /**
     * @param  array<string, list<string>>  $galat
     */
    private function assertGalat(array $galat, callable $operasi): void
    {
        try {
            $operasi();
            $this->fail('The version was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame($galat, $exception->errors());
        }
    }

    /**
     * @return array{hari_sekolah: bool, mulai_masuk: string, batas_masuk: string, mulai_pulang: string, batas_pulang: string}
     */
    private function jamBiasa(): array
    {
        return ['hari_sekolah' => true, 'mulai_masuk' => '06:00', 'batas_masuk' => '07:15', 'mulai_pulang' => '14:00', 'batas_pulang' => '17:00'];
    }

    /**
     * The version written by the migration.
     */
    private function awal(KelompokPresensi $kelompok, Hari $hari): WaktuPresensi
    {
        return WaktuPresensi::query()->where('kelompok', $kelompok->value)->where('hari', $hari->value)->whereNull('berlaku_mulai')->sole();
    }

    private function service(): WaktuPresensiService
    {
        return app(WaktuPresensiService::class);
    }
}
