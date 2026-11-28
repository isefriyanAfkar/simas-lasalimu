<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Services\PengecualianWaktuPresensiService;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PengecualianWaktuPresensiServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
    }

    public function test_an_exception_is_saved_with_its_times_and_reason(): void
    {
        $pengecualian = $this->service()->tambah([...$this->dataSah(), 'keterangan' => '  Pulang cepat,   rapat guru ']);

        $this->assertSame(
            ['2026-12-02', KelompokPresensi::Siswa, '06:00:00', '07:15:00', '10:00:00', '12:00:00', 'Pulang cepat, rapat guru'],
            [$pengecualian->tanggal->toDateString(), $pengecualian->kelompok, $pengecualian->mulai_masuk, $pengecualian->batas_masuk, $pengecualian->mulai_pulang, $pengecualian->batas_pulang, $pengecualian->keterangan],
        );
    }

    public function test_a_second_exception_for_the_same_date_and_group_is_rejected(): void
    {
        $this->service()->tambah($this->dataSah());

        try {
            $this->service()->tambah($this->dataSah());
            $this->fail('A second exception for the same date and group was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal' => ['Sudah ada pengecualian jam untuk Siswa pada 2026-12-02. Ubah yang itu saja.']], $exception->errors());
        }

        $this->assertSame(1, PengecualianWaktuPresensi::query()->count());
    }

    public function test_the_same_date_for_the_other_group_is_allowed(): void
    {
        $this->service()->tambah($this->dataSah());
        $this->service()->tambah([...$this->dataSah(), 'kelompok' => 'ptk']);

        $this->assertSame(2, PengecualianWaktuPresensi::query()->count());
    }

    public function test_updating_an_exception_does_not_clash_with_itself(): void
    {
        $pengecualian = $this->service()->tambah($this->dataSah());

        $this->service()->ubah($pengecualian, [...$this->dataSah(), 'mulai_pulang' => '11:00']);

        $this->assertSame('11:00:00', $pengecualian->refresh()->mulai_pulang);
    }

    public function test_moving_an_exception_onto_another_ones_date_is_rejected(): void
    {
        $this->service()->tambah($this->dataSah());
        $lain = $this->service()->tambah([...$this->dataSah(), 'tanggal' => '2026-12-03']);

        $this->expectException(ValidationException::class);

        $this->service()->ubah($lain, $this->dataSah());
    }

    public function test_the_times_must_follow_each_other(): void
    {
        try {
            $this->service()->tambah([...$this->dataSah(), 'batas_pulang' => '09:00']);
            $this->fail('Times out of order were saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['batas_pulang' => ['Batas pulang harus sesudah mulai pulang.']], $exception->errors());
        }
    }

    public function test_reason_date_and_group_are_required(): void
    {
        try {
            $this->service()->tambah([...$this->dataSah(), 'keterangan' => ' ', 'tanggal' => null, 'kelompok' => null]);
            $this->fail('An exception without reason, date and group was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal', 'kelompok', 'keterangan'], array_keys($exception->errors()));
        }
    }

    public function test_a_concurrent_create_with_the_same_date_and_group_ends_as_a_field_error(): void
    {
        PengecualianWaktuPresensi::creating(function (PengecualianWaktuPresensi $pengecualian): void {
            if (PengecualianWaktuPresensi::query()->count() === 0) {
                DB::table('pengecualian_waktu_presensi')->insert([
                    'tanggal' => $pengecualian->tanggal->toDateString(),
                    'kelompok' => $pengecualian->kelompok->value,
                    'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:00:00', 'mulai_pulang' => '10:00:00', 'batas_pulang' => '11:00:00',
                    'keterangan' => 'Kembar', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        try {
            $this->service()->tambah($this->dataSah());
            $this->fail('The twin was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal'], array_keys($exception->errors()));
        }
    }

    public function test_an_exception_is_deleted_and_the_log_keeps_its_name(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $pengecualian = $this->service()->tambah($this->dataSah());

        $this->service()->hapus($pengecualian);

        $this->assertSame(0, PengecualianWaktuPresensi::query()->count());
        $this->assertSame('Jam Siswa 2026-12-02', Activity::query()->where('log_name', 'presensi')->latest('id')->firstOrFail()->getProperty('label'));
        $this->assertSame('Pengecualian jam presensi dihapus', Activity::query()->where('log_name', 'presensi')->latest('id')->firstOrFail()->description);
    }

    /**
     * @return array<string, string>
     */
    private function dataSah(): array
    {
        return [
            'tanggal' => '2026-12-02', 'kelompok' => 'siswa',
            'mulai_masuk' => '06:00', 'batas_masuk' => '07:15', 'mulai_pulang' => '10:00', 'batas_pulang' => '12:00',
            'keterangan' => 'Pulang cepat, rapat guru',
        ];
    }

    private function service(): PengecualianWaktuPresensiService
    {
        return app(PengecualianWaktuPresensiService::class);
    }
}
