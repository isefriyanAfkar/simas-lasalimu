<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class RombelServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->setJenjang(Jenjang::Sma);
        $this->tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
    }

    public function test_creates_a_rombel_whose_name_is_built_from_tingkat_and_penanda(): void
    {
        $rombel = $this->create(['tingkat' => 11, 'penanda' => 'C', 'kapasitas' => 36]);

        $rombel = $rombel->fresh();
        $this->assertSame(Tingkat::XI, $rombel->tingkat);
        $this->assertSame('C', $rombel->penanda);
        $this->assertNull($rombel->nomor);
        $this->assertSame(36, $rombel->kapasitas);
        $this->assertSame('XI-C', $rombel->nama);
        $this->assertTrue($rombel->tahunAjaran->is($this->tahunAjaran));
    }

    /**
     * @return array<string, array{Tingkat, string, string}>
     */
    public static function names(): array
    {
        return [
            'I-1' => [Tingkat::I, '1', 'I-1'],
            'IV-12' => [Tingkat::IV, '12', 'IV-12'],
            'X-A' => [Tingkat::X, 'A', 'X-A'],
            'XI-C' => [Tingkat::XI, 'C', 'XI-C'],
            'XII-IPA' => [Tingkat::XII, 'IPA', 'XII-IPA'],
            'XII-C1' => [Tingkat::XII, 'C1', 'XII-C1'],
        ];
    }

    #[DataProvider('names')]
    public function test_the_standard_name_is_roman_tingkat_dash_penanda(Tingkat $tingkat, string $penanda, string $expected): void
    {
        $this->assertSame($expected, Rombel::namaDari($tingkat, $penanda));
        $this->assertSame($expected, Rombel::factory()->make(['tingkat' => $tingkat, 'penanda' => $penanda])->nama);
    }

    public function test_cannot_create_a_rombel_while_the_school_level_is_empty(): void
    {
        $this->setJenjang(null);

        try {
            $this->create(['tingkat' => 10, 'penanda' => '1']);
            $this->fail('A rombel was created without a school level.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Jenjang sekolah belum diisi. Isi dulu di menu Pengaturan Sekolah.'], $exception->errors()['tingkat']);
        }

        $this->assertSame(0, Rombel::query()->count());
    }

    /**
     * @return array<string, array{Jenjang, int}>
     */
    public static function tingkatOutsideJenjang(): array
    {
        return [
            'SD tingkat 7' => [Jenjang::Sd, 7],
            'SMP tingkat 6' => [Jenjang::Smp, 6],
            'SMP tingkat 10' => [Jenjang::Smp, 10],
            'SMA tingkat 9' => [Jenjang::Sma, 9],
            'SMK tingkat 13' => [Jenjang::Smk, 13],
            'SMA tingkat 0' => [Jenjang::Sma, 0],
        ];
    }

    #[DataProvider('tingkatOutsideJenjang')]
    public function test_rejects_a_tingkat_outside_the_school_level(Jenjang $jenjang, int $tingkat): void
    {
        $this->setJenjang($jenjang);

        $this->assertValidationError('tingkat', fn () => $this->create(['tingkat' => $tingkat, 'penanda' => '1']));

        $this->assertSame(0, Rombel::query()->count());
    }

    /**
     * @return array<string, array{Jenjang, int}>
     */
    public static function tingkatOnTheEdgesOfJenjang(): array
    {
        return [
            'SD tingkat 1' => [Jenjang::Sd, 1],
            'SD tingkat 6' => [Jenjang::Sd, 6],
            'SMP tingkat 7' => [Jenjang::Smp, 7],
            'SMP tingkat 9' => [Jenjang::Smp, 9],
            'SMA tingkat 10' => [Jenjang::Sma, 10],
            'SMK tingkat 12' => [Jenjang::Smk, 12],
        ];
    }

    #[DataProvider('tingkatOnTheEdgesOfJenjang')]
    public function test_accepts_a_tingkat_on_the_edges_of_the_school_level(Jenjang $jenjang, int $tingkat): void
    {
        $this->setJenjang($jenjang);

        $rombel = $this->create(['tingkat' => $tingkat, 'penanda' => '1']);

        $this->assertSame($tingkat, $rombel->fresh()->tingkat->value);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function outOfRange(): array
    {
        return [
            'penanda kosong' => ['penanda', ''],
            'penanda hanya spasi' => ['penanda', '   '],
            'penanda tidak diisi' => ['penanda', null],
            'penanda 4 karakter' => ['penanda', 'ABCD'],
            'penanda dengan tanda hubung' => ['penanda', 'A-1'],
            'penanda dengan spasi di tengah' => ['penanda', 'A B'],
            'penanda huruf beraksen' => ['penanda', 'É'],
            'penanda tanda baca' => ['penanda', 'A!'],
            'kapasitas 0' => ['kapasitas', 0],
            'kapasitas 100' => ['kapasitas', 100],
            'kapasitas bukan bilangan bulat' => ['kapasitas', '30.5'],
        ];
    }

    #[DataProvider('outOfRange')]
    public function test_rejects_a_penanda_or_kapasitas_out_of_range(string $field, mixed $value): void
    {
        $this->assertValidationError($field, fn () => $this->create(['tingkat' => 10, 'penanda' => '1', 'kapasitas' => 30, $field => $value]));

        $this->assertSame(0, Rombel::query()->count());
    }

    public function test_an_invalid_penanda_says_what_is_allowed(): void
    {
        try {
            $this->create(['tingkat' => 10, 'penanda' => 'A-1']);
            $this->fail('An invalid penanda was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Penanda rombel harus 1 sampai 3 huruf atau angka, misalnya A atau 1.'], $exception->errors()['penanda']);
        }
    }

    /**
     * @return array<string, array{string, int|null, string}>
     */
    public static function inRange(): array
    {
        return [
            'penanda 1, kapasitas kosong' => ['1', null, '1'],
            'penanda A, kapasitas 1' => ['A', 1, 'A'],
            'penanda 3 huruf, kapasitas 99' => ['IPA', 99, 'IPA'],
            'penanda huruf dan angka' => ['C1', 36, 'C1'],
            'penanda 999' => ['999', 36, '999'],
            'huruf kecil dan spasi di tepi' => [' xi ', 36, 'XI'],
        ];
    }

    #[DataProvider('inRange')]
    public function test_accepts_penanda_and_kapasitas_on_their_edges(string $penanda, ?int $kapasitas, string $tersimpan): void
    {
        $rombel = $this->create(['tingkat' => 10, 'penanda' => $penanda, 'kapasitas' => $kapasitas]);

        $this->assertSame([$tersimpan, $kapasitas], [$rombel->fresh()->penanda, $rombel->fresh()->kapasitas]);
    }

    public function test_rejects_the_same_rombel_twice_in_one_school_year(): void
    {
        $this->create(['tingkat' => 10, 'penanda' => 'A']);

        try {
            $this->create(['tingkat' => 10, 'penanda' => 'a']);
            $this->fail('A duplicate rombel was created.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Rombel X-A sudah ada di tahun ajaran 2026/2027.'], $exception->errors()['penanda']);
        }

        $this->assertSame(1, Rombel::query()->count());
    }

    public function test_the_same_penanda_may_be_used_in_another_tingkat(): void
    {
        $this->create(['tingkat' => 10, 'penanda' => 'A']);
        $this->create(['tingkat' => 11, 'penanda' => 'A']);

        $this->assertSame(2, Rombel::query()->count());
    }

    public function test_the_same_rombel_may_exist_in_another_school_year(): void
    {
        $this->create(['tingkat' => 10, 'penanda' => '1']);
        $lain = app(TahunAjaranService::class)->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);

        $this->create(['tahun_ajaran_id' => $lain->id, 'tingkat' => 10, 'penanda' => '1']);

        $this->assertSame(2, Rombel::query()->count());
    }

    /**
     * Pilihan tahun ajaran di form rombel: semua tahun ajaran, terbaru
     * dulu, karena Service menerima tahun ajaran apa pun yang ada.
     */
    public function test_opsi_tahun_ajaran_semua_tahun_ajaran_terbaru_dulu(): void
    {
        $lama = app(TahunAjaranService::class)->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        $baru = app(TahunAjaranService::class)->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);

        $this->assertSame([
            $baru->id => '2027/2028',
            $this->tahunAjaran->id => '2026/2027',
            $lama->id => '2025/2026',
        ], $this->service()->opsiTahunAjaran());
    }

    public function test_a_rombel_may_be_created_for_a_school_year_that_is_not_active(): void
    {
        $this->assertFalse($this->tahunAjaran->fresh()->status_aktif);

        $this->create(['tingkat' => 10, 'penanda' => '1']);

        $this->assertSame(1, $this->tahunAjaran->rombel()->count());
    }

    public function test_rejects_a_school_year_that_does_not_exist(): void
    {
        $this->assertValidationError('tahun_ajaran_id', fn () => $this->create(['tahun_ajaran_id' => 999999, 'tingkat' => 10, 'penanda' => '1']));
    }

    public function test_a_concurrent_create_of_the_same_rombel_ends_as_a_field_error(): void
    {
        Rombel::creating(function (Rombel $rombel): void {
            DB::table('rombel')->insert([
                'tahun_ajaran_id' => $rombel->tahun_ajaran_id,
                'tingkat' => $rombel->tingkat->value,
                'penanda' => $rombel->penanda,
            ]);
        });

        $this->assertValidationError('penanda', fn () => $this->create(['tingkat' => 10, 'penanda' => '1']));

        $this->assertSame(0, Rombel::query()->count());
    }

    public function test_update_may_keep_its_own_combination_and_rejects_another_rombels(): void
    {
        $this->create(['tingkat' => 10, 'penanda' => '1']);
        $rombel = $this->create(['tingkat' => 10, 'penanda' => '2']);

        $this->service()->update($rombel, $this->data(['tingkat' => 10, 'penanda' => '2', 'kapasitas' => 32]));
        $this->assertSame(32, $rombel->fresh()->kapasitas);

        $this->assertValidationError('penanda', fn () => $this->service()->update($rombel, $this->data(['tingkat' => 10, 'penanda' => '1'])));
        $this->assertSame('2', $rombel->fresh()->penanda);
    }

    public function test_an_old_rombel_outside_a_changed_school_level_may_still_change_its_penanda_and_kapasitas(): void
    {
        $rombel = $this->create(['tingkat' => 10, 'penanda' => '1']);
        $this->setJenjang(Jenjang::Smp);

        $this->service()->update($rombel, $this->data(['tingkat' => 10, 'penanda' => 'B', 'kapasitas' => 30]));

        $this->assertSame(['B', 30], [$rombel->fresh()->penanda, $rombel->fresh()->kapasitas]);
    }

    public function test_the_school_level_is_checked_again_when_tingkat_changes(): void
    {
        $rombel = $this->create(['tingkat' => 10, 'penanda' => '1']);
        $this->setJenjang(Jenjang::Smp);

        $this->assertValidationError('tingkat', fn () => $this->service()->update($rombel, $this->data(['tingkat' => 11, 'penanda' => '1'])));

        $this->assertSame(Tingkat::X, $rombel->fresh()->tingkat);
    }

    public function test_the_school_level_is_checked_again_when_the_school_year_changes(): void
    {
        $rombel = $this->create(['tingkat' => 10, 'penanda' => '1']);
        $lain = app(TahunAjaranService::class)->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);
        $this->setJenjang(null);

        $this->assertValidationError('tingkat', fn () => $this->service()->update($rombel, $this->data(['tahun_ajaran_id' => $lain->id, 'tingkat' => 10, 'penanda' => '1'])));

        $this->assertTrue($rombel->fresh()->tahunAjaran->is($this->tahunAjaran));
    }

    public function test_create_update_and_delete_are_logged_by_the_trait(): void
    {
        $rombel = $this->create(['tingkat' => 10, 'penanda' => '1', 'kapasitas' => 36]);
        $this->service()->update($rombel, $this->data(['tingkat' => 10, 'penanda' => '2', 'kapasitas' => 36]));
        $this->service()->delete($rombel);

        $this->assertNull(Rombel::query()->find($rombel->id));
        $events = Activity::query()->where('subject_type', $rombel->getMorphClass())->where('subject_id', $rombel->id)->orderBy('id')->pluck('event')->all();
        $this->assertSame(['created', 'updated', 'deleted'], $events);

        $updated = Activity::query()->where('event', 'updated')->where('subject_type', $rombel->getMorphClass())->sole();
        $this->assertSame(['penanda' => '2'], $updated->attribute_changes['attributes']);
    }

    public function test_display_order_is_by_tingkat_then_penanda_with_numbers_in_number_order(): void
    {
        $xi1 = $this->create(['tingkat' => 11, 'penanda' => '1']);
        $x10 = $this->create(['tingkat' => 10, 'penanda' => '10']);
        $x2 = $this->create(['tingkat' => 10, 'penanda' => '2']);

        $this->assertSame([$x2->id, $x10->id, $xi1->id], Rombel::query()->urutanTampilan()->pluck('id')->all());
    }

    public function test_display_order_puts_letters_in_alphabetical_order(): void
    {
        $xiiB = $this->create(['tingkat' => 12, 'penanda' => 'B']);
        $xiiA = $this->create(['tingkat' => 12, 'penanda' => 'A']);
        $xiiC = $this->create(['tingkat' => 12, 'penanda' => 'C']);

        $this->assertSame([$xiiA->id, $xiiB->id, $xiiC->id], Rombel::query()->urutanTampilan()->pluck('id')->all());
    }

    public function test_the_school_year_of_a_rombel_with_assignments_or_a_homeroom_history_stays(): void
    {
        $denganPenugasan = $this->create(['tingkat' => 10, 'penanda' => 'A']);
        $denganWali = $this->create(['tingkat' => 10, 'penanda' => 'B']);
        $ganjil = $this->tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        PenugasanMengajar::factory()->create(['semester_id' => $ganjil->id, 'rombel_id' => $denganPenugasan->id]);
        WaliKelas::factory()->create(['rombel_id' => $denganWali->id]);
        $lain = app(TahunAjaranService::class)->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24']);

        foreach ([
            [$denganPenugasan, 'Tahun ajaran rombel ini tidak bisa diubah karena sudah punya 1 penugasan mengajar.'],
            [$denganWali, 'Tahun ajaran rombel ini tidak bisa diubah karena sudah punya 1 riwayat wali kelas.'],
        ] as [$rombel, $pesan]) {
            try {
                $this->service()->update($rombel, $this->data(['tahun_ajaran_id' => $lain->id, 'tingkat' => 10, 'penanda' => $rombel->penanda]));
                $this->fail('The school year of a rombel in use was changed.');
            } catch (ValidationException $exception) {
                $this->assertSame([$pesan], $exception->errors()['tahun_ajaran_id']);
            }

            $this->assertSame($this->tahunAjaran->id, $rombel->fresh()->tahun_ajaran_id);
        }
    }

    public function test_cannot_delete_a_school_year_that_has_rombel(): void
    {
        $this->create(['tingkat' => 10, 'penanda' => '1']);
        $this->create(['tingkat' => 10, 'penanda' => '2']);

        try {
            app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $this->tahunAjaran);
            $this->fail('A school year with rombel was deleted.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Tahun ajaran 2026/2027 sudah dipakai oleh 2 rombel. Hapus rombelnya dulu.', $exception->getMessage());
        }

        $this->assertNotNull($this->tahunAjaran->fresh());
        $this->assertSame(2, $this->tahunAjaran->semester()->count());
    }

    private function service(): RombelService
    {
        return app(RombelService::class);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(array $override): array
    {
        return ['tahun_ajaran_id' => $this->tahunAjaran->id, 'kapasitas' => null, ...$override];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function create(array $override): Rombel
    {
        return $this->service()->create($this->data($override));
    }

    private function setJenjang(?Jenjang $jenjang): void
    {
        $settings = app(PengaturanSekolah::class);
        $settings->jenjang = $jenjang;
        $settings->save();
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
