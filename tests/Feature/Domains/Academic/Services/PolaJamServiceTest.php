<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\SlotPolaJam;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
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

class PolaJamServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->operator = User::factory()->operator()->create();
    }

    public function test_creates_a_pattern_with_its_slots_numbered_in_order_of_start(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Jumat', 'slot' => [
            ['jenis' => 'istirahat', 'mulai' => '09:15', 'selesai' => '09:30'],
            ['jenis' => 'apel', 'mulai' => '06:45', 'selesai' => '07:00'],
            ['jenis' => 'pelajaran', 'mulai' => '07:00:00', 'selesai' => '07:45:00'],
        ]]);

        $this->assertSame([
            [1, '06:45:00', '07:00:00', 'apel'],
            [2, '07:00:00', '07:45:00', 'pelajaran'],
            [3, '09:15:00', '09:30:00', 'istirahat'],
        ], $this->slotTersimpan($pola));
    }

    public function test_the_lesson_number_counts_only_the_lesson_slots(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::slotSenin()]);

        $this->assertSame([
            ['jamKe' => null, 'mulai' => '07:00', 'selesai' => '08:00', 'jenis' => JenisSlotJam::Upacara],
            ['jamKe' => 1, 'mulai' => '08:00', 'selesai' => '08:45', 'jenis' => JenisSlotJam::Pelajaran],
            ['jamKe' => 2, 'mulai' => '08:45', 'selesai' => '09:30', 'jenis' => JenisSlotJam::Pelajaran],
            ['jamKe' => 3, 'mulai' => '09:30', 'selesai' => '10:15', 'jenis' => JenisSlotJam::Pelajaran],
            ['jamKe' => null, 'mulai' => '10:15', 'selesai' => '10:30', 'jenis' => JenisSlotJam::Istirahat],
            ['jamKe' => 4, 'mulai' => '10:30', 'selesai' => '11:15', 'jenis' => JenisSlotJam::Pelajaran],
            ['jamKe' => 5, 'mulai' => '11:15', 'selesai' => '12:00', 'jenis' => JenisSlotJam::Pelajaran],
            ['jamKe' => 6, 'mulai' => '12:00', 'selesai' => '12:45', 'jenis' => JenisSlotJam::Pelajaran],
            ['jamKe' => 7, 'mulai' => '12:45', 'selesai' => '13:30', 'jenis' => JenisSlotJam::Pelajaran],
            ['jamKe' => null, 'mulai' => '13:30', 'selesai' => '13:45', 'jenis' => JenisSlotJam::Apel],
        ], $pola->fresh()->slotBernomor());
    }

    public function test_the_name_is_trimmed_and_its_inner_whitespace_collapsed(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => "\u{00A0} Senin  \t Ramadan ", 'slot' => self::satuSlot()]);

        $this->assertSame('Senin Ramadan', $pola->fresh()->nama);
    }

    /**
     * An existing pattern is named "Senin".
     *
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function dataTidakSah(): array
    {
        return [
            'nama kosong' => [['nama' => '  '], 'nama'],
            'nama 51 karakter' => [['nama' => str_repeat('a', 51)], 'nama'],
            'nama kembar beda huruf' => [['nama' => ' SENIN '], 'nama'],
            'tanpa slot' => [['slot' => []], 'slot'],
            'slot bukan daftar' => [['slot' => 'pelajaran'], 'slot'],
            '21 slot' => [['slot' => self::slotBerurutan(21)], 'slot'],
            'jenis tidak dikenal' => [['slot' => [['jenis' => 'ujian', 'mulai' => '07:00', 'selesai' => '07:45']]], 'slot.0.jenis'],
            'jam mulai 24:00' => [['slot' => [['jenis' => 'pelajaran', 'mulai' => '24:00', 'selesai' => '07:45']]], 'slot.0.mulai'],
            'jam mulai berdetik' => [['slot' => [['jenis' => 'pelajaran', 'mulai' => '07:00:30', 'selesai' => '07:45']]], 'slot.0.mulai'],
            'jam selesai kosong' => [['slot' => [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '']]], 'slot.0.selesai'],
            'selesai sama dengan mulai' => [['slot' => [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:00']]], 'slot.0.selesai'],
            'selesai sebelum mulai' => [['slot' => [['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '07:00']]], 'slot.0.selesai'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('dataTidakSah')]
    public function test_create_refuses_invalid_data(array $override, string $field): void
    {
        $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);

        $this->assertValidationError($field, fn () => $this->service()->buat($this->operator, [
            'nama' => 'Reguler',
            'slot' => self::satuSlot(),
            ...$override,
        ]));

        $this->assertSame(1, PolaJam::query()->count());
    }

    public function test_twenty_slots_and_a_fifty_character_name_are_accepted(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => str_repeat('a', 50), 'slot' => self::slotBerurutan(20)]);

        $this->assertSame(20, $pola->slot()->count());
    }

    public function test_slots_that_touch_are_accepted(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'],
            ['jenis' => 'pelajaran', 'mulai' => '08:45', 'selesai' => '09:30'],
        ]]);

        $this->assertSame(2, $pola->slot()->count());
    }

    /**
     * The error goes to the slot that starts later, under the key the form
     * gave it, and names the slot it runs into.
     */
    public function test_an_overlap_of_one_minute_is_refused_on_the_later_slot_naming_the_other(): void
    {
        try {
            $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => [
                'b' => ['jenis' => 'istirahat', 'mulai' => '08:44', 'selesai' => '09:00'],
                'a' => ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'],
            ]]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['slot.b.mulai' => ['Bertabrakan dengan Pelajaran 08.00–08.45. Mulailah paling cepat 08.45.']], $exception->errors());
        }

        $this->assertSame(0, PolaJam::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, list<string>>}>
     */
    public static function pesanSusunan(): array
    {
        return [
            'tanpa jam' => [['slot' => []], ['slot' => ['Isi paling sedikit satu jam.']]],
            '21 baris' => [['slot' => self::slotBerurutan(21)], ['slot' => ['Paling banyak 20 baris jam.']]],
            'jenis kosong' => [['slot' => [['jenis' => '', 'mulai' => '07:00', 'selesai' => '07:45']]], ['slot.0.jenis' => ['Pilih jenis.']]],
            'jenis tidak dikenal' => [['slot' => [['jenis' => 'ujian', 'mulai' => '07:00', 'selesai' => '07:45']]], ['slot.0.jenis' => ['Jenis tidak dikenal.']]],
            'jam di dalam jam lain' => [['slot' => [['jenis' => 'upacara', 'mulai' => '07:00', 'selesai' => '09:00'], ['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '08:00']]], ['slot.1.mulai' => ['Bertabrakan dengan Upacara 07.00–09.00. Mulailah paling cepat 09.00.']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<string>>  $galat
     */
    #[DataProvider('pesanSusunan')]
    public function test_the_messages_speak_of_lesson_hours_and_say_what_to_do(array $data, array $galat): void
    {
        try {
            $this->service()->buat($this->operator, ['nama' => 'Senin', ...$data]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame($galat, $exception->errors());
        }
    }

    public function test_two_slots_with_the_same_start_are_refused(): void
    {
        $this->assertValidationError('slot.1.mulai', fn () => $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'],
            ['jenis' => 'apel', 'mulai' => '08:00', 'selesai' => '08:15'],
        ]]));
    }

    public function test_a_slot_inside_another_is_refused(): void
    {
        $this->assertValidationError('slot.1.mulai', fn () => $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => [
            ['jenis' => 'upacara', 'mulai' => '07:00', 'selesai' => '09:00'],
            ['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '08:00'],
        ]]));
    }

    public function test_the_name_held_by_another_pattern_is_refused_with_a_message(): void
    {
        $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);

        try {
            $this->service()->buat($this->operator, ['nama' => 'senin', 'slot' => self::satuSlot()]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['nama' => ['Nama ini sudah dipakai pola jam lain.']], $exception->errors());
        }
    }

    public function test_a_concurrent_create_with_the_same_name_ends_as_a_field_error(): void
    {
        PolaJam::creating(function (PolaJam $pola): void {
            DB::table('pola_jam')->insert(['nama' => $pola->nama]);
        });

        $this->assertValidationError('nama', fn () => $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]));

        $this->assertSame(0, PolaJam::query()->count());
    }

    public function test_update_replaces_the_slots_and_the_name(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::slotSenin()]);

        $this->service()->ubah($this->operator, $pola, ['nama' => 'Senin Baru', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:15', 'selesai' => '08:00'],
            ['jenis' => 'apel', 'mulai' => '07:00', 'selesai' => '07:15'],
        ]]);

        $this->assertSame('Senin Baru', $pola->fresh()->nama);
        $this->assertSame([
            [1, '07:00:00', '07:15:00', 'apel'],
            [2, '07:15:00', '08:00:00', 'pelajaran'],
        ], $this->slotTersimpan($pola));
        $this->assertSame(2, SlotPolaJam::query()->count());
    }

    public function test_update_applies_the_same_rules(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);
        $this->service()->buat($this->operator, ['nama' => 'Reguler', 'slot' => self::satuSlot()]);

        $this->assertValidationError('nama', fn () => $this->service()->ubah($this->operator, $pola, ['nama' => 'Reguler', 'slot' => self::satuSlot()]));
        $this->assertValidationError('slot.1.mulai', fn () => $this->service()->ubah($this->operator, $pola, ['nama' => 'Senin', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '08:15'],
        ]]));

        $this->assertSame([[1, '07:00:00', '07:45:00', 'pelajaran']], $this->slotTersimpan($pola));
    }

    public function test_a_slot_change_is_logged_with_the_old_and_new_slots(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Jumat', 'slot' => self::satuSlot()]);

        $this->service()->ubah($this->operator, $pola, ['nama' => 'Jumat', 'slot' => [
            ['jenis' => 'apel', 'mulai' => '06:45', 'selesai' => '07:00'],
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
        ]]);

        $log = Activity::query()->where('event', 'pola_jam_slot_diubah')->latest('id')->firstOrFail();
        $this->assertSame('Susunan jam diubah', $log->description);
        $this->assertSame('akademik', $log->log_name);
        $this->assertTrue($log->causer->is($this->operator));
        $this->assertSame(['06.45–07.00 Apel', '07.00–07.45 Pelajaran'], $log->attribute_changes['attributes']['slot']);
        $this->assertSame(['07.00–07.45 Pelajaran'], $log->attribute_changes['old']['slot']);
        $this->assertSame('Pola jam Jumat', $log->properties['label']);
    }

    public function test_saving_the_same_slots_logs_no_slot_change(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Jumat', 'slot' => self::satuSlot()]);
        $jumlah = Activity::query()->where('event', 'pola_jam_slot_diubah')->count();

        $this->service()->ubah($this->operator, $pola, ['nama' => 'Jumat', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:00:00', 'selesai' => '07:45']]]);

        $this->assertSame($jumlah, Activity::query()->where('event', 'pola_jam_slot_diubah')->count());
    }

    public function test_creating_logs_the_name_and_the_first_slots(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Jumat', 'slot' => self::satuSlot()]);

        $dibuat = Activity::query()->where('event', 'created')->where('subject_type', $pola->getMorphClass())->sole();
        $this->assertSame('Pola jam dibuat', $dibuat->description);
        $this->assertSame('Pola jam Jumat', $dibuat->properties['label']);

        $slot = Activity::query()->where('event', 'pola_jam_slot_diubah')->sole();
        $this->assertSame(['07.00–07.45 Pelajaran'], $slot->attribute_changes['attributes']['slot']);
        $this->assertSame([], $slot->attribute_changes['old']['slot']);
    }

    public function test_copying_makes_an_editable_pattern_with_the_same_slots(): void
    {
        $senin = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::slotSenin()]);

        $salinan = $this->service()->salin($this->operator, $senin);

        $this->assertFalse($salinan->is($senin));
        $this->assertSame('Salinan Senin', $salinan->fresh()->nama);
        $this->assertSame($this->slotTersimpan($senin), $this->slotTersimpan($salinan));

        $this->service()->ubah($this->operator, $salinan, ['nama' => 'Senin Ramadan', 'slot' => self::satuSlot()]);
        $this->assertSame(10, $senin->slot()->count());
    }

    public function test_copies_are_numbered_and_the_name_kept_within_fifty_characters(): void
    {
        $senin = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);
        $panjang = $this->service()->buat($this->operator, ['nama' => str_repeat('b', 50), 'slot' => self::satuSlot()]);

        $this->assertSame('Salinan Senin', $this->service()->salin($this->operator, $senin)->nama);
        $this->assertSame('Salinan Senin (2)', $this->service()->salin($this->operator, $senin)->nama);
        $this->assertSame('Salinan Senin (3)', $this->service()->salin($this->operator, $senin)->nama);
        $this->assertSame('Salinan '.str_repeat('b', 42), $this->service()->salin($this->operator, $panjang)->nama);
        $this->assertSame('Salinan '.str_repeat('b', 38).' (2)', $this->service()->salin($this->operator, $panjang)->nama);
    }

    public function test_copying_is_logged_naming_the_source(): void
    {
        $senin = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);

        $salinan = $this->service()->salin($this->operator, $senin);

        $log = Activity::query()->where('event', 'pola_jam_disalin')->sole();
        $this->assertSame('Pola jam disalin', $log->description);
        $this->assertTrue($log->subject->is($salinan));
        $this->assertSame(['id' => $senin->getKey(), 'label' => 'Pola jam Senin'], $log->properties['sumber']);
    }

    public function test_deleting_removes_the_pattern_and_its_slots_and_keeps_its_label_in_the_log(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::slotSenin()]);
        $lain = $this->service()->buat($this->operator, ['nama' => 'Jumat', 'slot' => self::satuSlot()]);

        $this->service()->hapus($this->operator, $pola);

        $this->assertNull($pola->fresh());
        $this->assertSame(1, SlotPolaJam::query()->count());
        $this->assertSame(1, $lain->slot()->count());
        $log = Activity::query()->where('event', 'deleted')->where('subject_type', $pola->getMorphClass())->sole();
        $this->assertSame('Pola jam Senin', $log->properties['label']);
    }

    /**
     * Today is Monday 2026-12-07. A version dated today or earlier has
     * started; one dated later has not.
     *
     * @return array<string, array{string, bool}>
     */
    public static function versiPemakai(): array
    {
        return [
            'versi lampau' => ['2026-11-02', true],
            'versi hari ini' => ['2026-12-07', true],
            'versi terjadwal besok' => ['2026-12-08', false],
        ];
    }

    #[DataProvider('versiPemakai')]
    public function test_the_slots_of_a_pattern_in_force_cannot_change(string $berlakuMulai, bool $terkunci): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'Asia/Jakarta'));
        $pola = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => $berlakuMulai, 'pola_jam_id' => $pola->getKey()]);
        $baru = [['jenis' => 'pelajaran', 'mulai' => '07:15', 'selesai' => '08:00']];

        $this->assertSame($terkunci, $this->service()->terkunci($pola));

        try {
            $this->service()->ubah($this->operator, $pola, ['nama' => 'Senin', 'slot' => $baru]);
            $this->assertFalse($terkunci, 'Expected the slot change to be refused.');
            $this->assertSame([[1, '07:15:00', '08:00:00', 'pelajaran']], $this->slotTersimpan($pola));
        } catch (ValidationException $exception) {
            $this->assertTrue($terkunci, 'Errors: '.json_encode($exception->errors()));
            $this->assertSame(['slot' => ['Pola jam ini sudah dipakai jadwal yang mulai berlaku, jadi susunan jamnya tidak bisa diubah. Salin pola ini, ubah salinannya, lalu jadwalkan salinan itu.']], $exception->errors());
            $this->assertSame([[1, '07:00:00', '07:45:00', 'pelajaran']], $this->slotTersimpan($pola));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_a_pattern_in_force_may_still_be_renamed(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $pola->getKey()]);

        $this->service()->ubah($this->operator, $pola, ['nama' => 'Senin Upacara', 'slot' => self::satuSlot()]);

        $this->assertSame('Senin Upacara', $pola->fresh()->nama);
    }

    public function test_a_pattern_used_by_any_weekly_version_cannot_be_deleted(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $pola->getKey()]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2099-01-05', 'pola_jam_id' => $pola->getKey()]);

        try {
            $this->service()->hapus($this->operator, $pola);
            $this->fail('Expected the deletion to be refused.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Pola jam Senin dipakai oleh 2 jadwal mingguan, jadi tidak bisa dihapus.', $exception->getMessage());
        }

        $this->assertNotNull($pola->fresh());
        $this->assertSame(1, SlotPolaJam::query()->count());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function periodePemakai(): array
    {
        return [
            'periode yang sudah mulai' => ['2026-12-01', true],
            'periode mulai hari ini' => ['2026-12-07', true],
            'periode terjadwal' => ['2026-12-14', false],
        ];
    }

    #[DataProvider('periodePemakai')]
    public function test_the_slots_of_a_pattern_used_by_a_started_period_cannot_change(string $mulai, bool $terkunci): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'Asia/Jakarta'));
        $pola = $this->service()->buat($this->operator, ['nama' => 'Ramadan', 'slot' => self::satuSlot()]);
        $this->periodeMemakai($pola, $mulai);

        $this->assertSame($terkunci, $this->service()->terkunci($pola));

        try {
            $this->service()->ubah($this->operator, $pola, ['nama' => 'Ramadan', 'slot' => [['jenis' => 'pelajaran', 'mulai' => '07:15', 'selesai' => '08:00']]]);
            $this->assertFalse($terkunci, 'Expected the slot change to be refused.');
        } catch (ValidationException $exception) {
            $this->assertTrue($terkunci, 'Errors: '.json_encode($exception->errors()));
            $this->assertSame(['slot' => [PolaJamService::PESAN_TERKUNCI]], $exception->errors());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /**
     * Dipakai berarti dirujuk jadwal mingguan atau periode khusus mana pun,
     * termasuk yang terjadwal; aturan yang sama dengan hapus.
     */
    public function test_a_pattern_is_in_use_when_any_version_or_period_refers_to_it(): void
    {
        $mingguan = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);
        $periode = $this->service()->buat($this->operator, ['nama' => 'Ramadan', 'slot' => self::satuSlot()]);
        $bebas = $this->service()->buat($this->operator, ['nama' => 'Cadangan', 'slot' => self::satuSlot()]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2099-01-05', 'pola_jam_id' => $mingguan->getKey()]);
        $this->periodeMemakai($periode, '2099-02-01');

        $this->assertTrue($this->service()->dipakai($mingguan));
        $this->assertTrue($this->service()->dipakai($periode));
        $this->assertFalse($this->service()->dipakai($bebas));
    }

    public function test_the_choices_are_every_pattern_by_name(): void
    {
        $reguler = $this->service()->buat($this->operator, ['nama' => 'Reguler', 'slot' => self::satuSlot()]);
        $jumat = $this->service()->buat($this->operator, ['nama' => 'Jumat', 'slot' => self::satuSlot()]);
        $senin = $this->service()->buat($this->operator, ['nama' => 'Senin', 'slot' => self::satuSlot()]);

        $this->assertSame(
            [$jumat->getKey() => 'Jumat', $reguler->getKey() => 'Reguler', $senin->getKey() => 'Senin'],
            $this->service()->pilihan(),
        );
    }

    public function test_the_deletion_message_names_both_kinds_of_use(): void
    {
        $pola = $this->service()->buat($this->operator, ['nama' => 'Ramadan', 'slot' => self::satuSlot()]);
        $this->periodeMemakai($pola, '2099-02-01');

        try {
            $this->service()->hapus($this->operator, $pola);
            $this->fail('Expected the deletion to be refused.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Pola jam Ramadan dipakai oleh 1 periode khusus, jadi tidak bisa dihapus.', $exception->getMessage());
        }

        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2099-01-05', 'pola_jam_id' => $pola->getKey()]);

        try {
            $this->service()->hapus($this->operator, $pola);
            $this->fail('Expected the deletion to be refused.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Pola jam Ramadan dipakai oleh 1 jadwal mingguan dan 1 periode khusus, jadi tidak bisa dihapus.', $exception->getMessage());
        }

        $this->assertNotNull($pola->fresh());
    }

    /**
     * A period of one week from $mulai whose Monday uses $pola, stored
     * directly as a fixture.
     */
    private function periodeMemakai(PolaJam $pola, string $mulai): void
    {
        $periode = PeriodeKhusus::query()->create(['nama' => 'Ramadan', 'tanggal_mulai' => $mulai, 'tanggal_selesai' => CarbonImmutable::parse($mulai)->addDays(6)->toDateString()]);

        foreach (Hari::cases() as $hari) {
            HariPeriodeKhusus::query()->create(['periode_khusus_id' => $periode->getKey(), 'hari' => $hari, 'pola_jam_id' => $hari === Hari::Senin ? $pola->getKey() : null]);
        }
    }

    /**
     * The Senin pattern of the test data, in order.
     *
     * @return list<array{jenis: string, mulai: string, selesai: string}>
     */
    private static function slotSenin(): array
    {
        return [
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
        ];
    }

    /**
     * @return list<array{jenis: string, mulai: string, selesai: string}>
     */
    private static function satuSlot(): array
    {
        return [['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45']];
    }

    /**
     * $jumlah lessons of 30 minutes from 06:00, one after another.
     *
     * @return list<array{jenis: string, mulai: string, selesai: string}>
     */
    private static function slotBerurutan(int $jumlah): array
    {
        $slot = [];

        for ($i = 0; $i < $jumlah; $i++) {
            $slot[] = [
                'jenis' => 'pelajaran',
                'mulai' => sprintf('%02d:%02d', 6 + intdiv($i * 30, 60), ($i * 30) % 60),
                'selesai' => sprintf('%02d:%02d', 6 + intdiv(($i + 1) * 30, 60), (($i + 1) * 30) % 60),
            ];
        }

        return $slot;
    }

    /**
     * @return list<array<int, int|string>>
     */
    private function slotTersimpan(PolaJam $pola): array
    {
        return SlotPolaJam::query()
            ->where('pola_jam_id', $pola->getKey())
            ->orderBy('urutan')
            ->get()
            ->map(fn (SlotPolaJam $slot): array => [$slot->urutan, $slot->mulai, $slot->selesai, $slot->jenis->value])
            ->all();
    }

    private function service(): PolaJamService
    {
        return app(PolaJamService::class);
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
