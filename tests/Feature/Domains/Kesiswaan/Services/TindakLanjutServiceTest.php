<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\TindakLanjutService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * TindakLanjutService: BK menyelesaikan tindak lanjut tahap. Hari ini 26
 * November 2026. Siswa contoh punya satu pelanggaran 30 poin (I.A.1), jadi
 * ada satu tindak lanjut tahap 25 berstatus menunggu.
 */
class TindakLanjutServiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private User $bk;

    private CatatanPoin $catatan;

    private TindakLanjutPoin $tugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        $this->aturan('I.A.1')->update(['poin' => 30]);
        $this->bk = $this->akunGuruBk();
        $this->catatan = $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'Pemicu');
        $this->tugas = TindakLanjutPoin::query()->sole();
    }

    private function penangan(): TindakLanjutService
    {
        return app(TindakLanjutService::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function isian(): array
    {
        return ['tanggal_tindakan' => '2026-11-25', 'hasil' => 'Surat peringatan diberikan', 'catatan' => 'Orang tua hadir', 'nomor_surat' => '421/SP/XI/2026'];
    }

    public function test_it_completes_a_waiting_follow_up_and_fills_the_columns(): void
    {
        $this->assertSame(StatusTindakLanjut::Menunggu, $this->tugas->status);

        $this->penangan()->selesaikan($this->bk, $this->tugas, $this->isian());

        $tugas = $this->tugas->fresh();
        $this->assertSame(StatusTindakLanjut::Selesai, $tugas->status);
        $this->assertSame('2026-11-25', $tugas->tanggal_tindakan?->toDateString());
        $this->assertSame($this->bk->id, $tugas->ditangani_oleh);
        $this->assertSame('Surat peringatan diberikan', $tugas->hasil);
        $this->assertSame('Orang tua hadir', $tugas->catatan);
        $this->assertSame('421/SP/XI/2026', $tugas->nomor_surat);
        $this->assertSame(TahapPoin::Tahap25, $tugas->tahap);
    }

    public function test_optional_columns_may_be_left_empty_and_today_is_allowed(): void
    {
        $this->penangan()->selesaikan($this->bk, $this->tugas, ['tanggal_tindakan' => '2026-11-26', 'hasil' => '  Dibina  ', 'catatan' => '   ', 'nomor_surat' => '']);

        $tugas = $this->tugas->fresh();
        $this->assertSame(StatusTindakLanjut::Selesai, $tugas->status);
        $this->assertSame('Dibina', $tugas->hasil);
        $this->assertNull($tugas->catatan);
        $this->assertNull($tugas->nomor_surat);
    }

    public function test_a_completed_follow_up_is_refused_a_second_time_and_stays_unchanged(): void
    {
        $this->penangan()->selesaikan($this->bk, $this->tugas, $this->isian());

        try {
            $this->penangan()->selesaikan($this->bk, $this->tugas, ['tanggal_tindakan' => '2026-11-26', 'hasil' => 'Ditimpa']);
            $this->fail('Penyelesaian kedua seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('hasil', $exception->errors());
        }

        $this->assertSame('Surat peringatan diberikan', $this->tugas->fresh()->hasil);
        $this->assertSame(1, Activity::query()->where('event', 'tindak_lanjut_diselesaikan')->count());
    }

    public function test_a_follow_up_that_dropped_out_is_refused_even_with_a_stale_model(): void
    {
        $basi = TindakLanjutPoin::query()->sole();
        $this->service()->batal($this->bk, $this->catatan, 'Salah catat');
        $this->assertSame(StatusTindakLanjut::Gugur, $this->tugas->fresh()->status);
        $this->assertSame(StatusTindakLanjut::Menunggu, $basi->status);

        try {
            $this->penangan()->selesaikan($this->bk, $basi, $this->isian());
            $this->fail('Tindak lanjut yang gugur seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('hasil', $exception->errors());
        }

        $tugas = $this->tugas->fresh();
        $this->assertSame(StatusTindakLanjut::Gugur, $tugas->status);
        $this->assertNull($tugas->hasil);
        $this->assertNull($tugas->ditangani_oleh);
    }

    /**
     * @param  array<string, mixed>  $perubahan
     */
    #[DataProvider('isianTidakSah')]
    public function test_invalid_input_is_refused_on_its_field_and_nothing_is_written(array $perubahan, string $field): void
    {
        try {
            $this->penangan()->selesaikan($this->bk, $this->tugas, array_merge($this->isian(), $perubahan));
            $this->fail('Isian tidak sah seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame(StatusTindakLanjut::Menunggu, $this->tugas->fresh()->status);
        $this->assertSame(0, Activity::query()->where('event', 'tindak_lanjut_diselesaikan')->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function isianTidakSah(): array
    {
        return [
            'tanpa hasil' => [['hasil' => '   '], 'hasil'],
            'hasil terlalu panjang' => [['hasil' => str_repeat('a', 2001)], 'hasil'],
            'tanpa tanggal' => [['tanggal_tindakan' => null], 'tanggal_tindakan'],
            'tanggal sesudah hari ini' => [['tanggal_tindakan' => '2026-11-27'], 'tanggal_tindakan'],
            'tanggal tidak sah' => [['tanggal_tindakan' => '2026-02-31'], 'tanggal_tindakan'],
            'nomor surat terlalu panjang' => [['nomor_surat' => str_repeat('1', 101)], 'nomor_surat'],
        ];
    }

    public function test_the_log_names_the_fact_but_carries_none_of_the_free_text(): void
    {
        $this->penangan()->selesaikan($this->bk, $this->tugas, $this->isian());

        $log = Activity::query()->where('event', 'tindak_lanjut_diselesaikan')->sole();
        $this->assertSame('kesiswaan', $log->log_name);
        $this->assertSame($this->bk->id, $log->causer_id);
        $this->assertSame($this->siswa->id, $log->subject_id);
        $this->assertSame('Tindak lanjut poin diselesaikan', $log->description);
        $this->assertSame(['tindak_lanjut_poin_id' => $this->tugas->id, 'tahap' => 25, 'status_baru' => 'selesai'], $log->properties->all());
        $json = (string) json_encode($log->getAttributes());
        foreach (['Surat peringatan', 'Orang tua hadir', '421/SP', '2026-11-25'] as $teks) {
            $this->assertStringNotContainsString($teks, $json);
        }
    }

    public function test_a_completed_follow_up_is_not_touched_by_a_later_recalculation(): void
    {
        $this->penangan()->selesaikan($this->bk, $this->tugas, $this->isian());
        $this->service()->batal($this->bk, $this->catatan, 'Salah catat');

        $this->assertSame(StatusTindakLanjut::Selesai, $this->tugas->fresh()->status);
    }
}
