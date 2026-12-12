<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\KategoriPoin;
use App\Domains\Kesiswaan\Services\AturanPoinService;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * AturanPoinService: satu-satunya penulis aturan_poin dari layar Aturan Poin.
 * Butir saldo awal tidak bisa diubah, dinonaktifkan, atau dibuat; butir
 * berpemicu otomatis tidak bisa dinonaktifkan.
 */
class AturanPoinServiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
    }

    private function kategori(string $kode, string $bab = ''): KategoriPoin
    {
        return KategoriPoin::query()->where('kode', $kode)->where('bab', $bab)->firstOrFail();
    }

    /**
     * @return array{kategori_poin_id: int, kode: string, uraian: string, poin: int}
     */
    private function dataBaru(string $kode = 'I.A.9'): array
    {
        return ['kategori_poin_id' => (int) $this->kategori('A', 'I')->getKey(), 'kode' => $kode, 'uraian' => 'Butir baru', 'poin' => 15];
    }

    private function layani(): AturanPoinService
    {
        return app(AturanPoinService::class);
    }

    private function assertDitolakDi(string $field, Closure $aksi): void
    {
        try {
            $aksi();
            $this->fail("Seharusnya ditolak pada {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_a_new_rule_goes_to_the_end_of_its_category_and_is_active_without_a_trigger(): void
    {
        $aturan = $this->layani()->buat([...$this->dataBaru(), 'uraian' => '  Butir   baru  ']);

        $aturan = $aturan->fresh();
        $this->assertSame('I.A.9', $aturan->kode);
        $this->assertSame('Butir baru', $aturan->uraian);
        $this->assertSame(15, $aturan->poin);
        $this->assertSame(9, $aturan->urutan, 'I.A punya 8 butir, jadi butir baru di urutan 9.');
        $this->assertNull($aturan->pemicu_otomatis);
        $this->assertTrue($aturan->aktif());
        $this->assertSame($this->kategori('A', 'I')->id, $aturan->kategori_poin_id);
    }

    public function test_the_order_follows_the_last_rule_of_the_category(): void
    {
        $pertama = $this->layani()->buat($this->dataBaru('I.A.9'));
        $kedua = $this->layani()->buat($this->dataBaru('I.A.10'));

        $this->assertSame(10, $kedua->fresh()->urutan);
        $this->assertSame(9, $pertama->fresh()->urutan);
    }

    public function test_the_code_is_trimmed_and_made_upper_case(): void
    {
        $this->assertSame('I.A.11', $this->layani()->buat($this->dataBaru('  i.a.11 '))->kode);
    }

    public function test_a_duplicate_code_is_refused_naming_the_owner(): void
    {
        try {
            $this->layani()->buat($this->dataBaru('I.A.1'));
            $this->fail('Kode kembar seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('I.A.1', $e->errors()['kode'][0]);
        }
    }

    public function test_a_deactivated_owner_of_the_code_still_blocks_it(): void
    {
        $this->aturan('I.A.1')->update(['dinonaktifkan_pada' => now()]);

        $this->assertDitolakDi('kode', fn () => $this->layani()->buat($this->dataBaru('I.A.1')));
    }

    #[DataProvider('kodeTidakSah')]
    public function test_an_invalid_code_is_refused(mixed $kode): void
    {
        $this->assertDitolakDi('kode', fn () => $this->layani()->buat([...$this->dataBaru(), 'kode' => $kode]));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function kodeTidakSah(): array
    {
        return [
            'kosong' => [''],
            'null' => [null],
            'spasi di tengah' => ['I A 9'],
            'terlalu panjang' => [str_repeat('A', 21)],
            'simbol' => ['I.A.9;'],
        ];
    }

    #[DataProvider('poinTidakSah')]
    public function test_points_outside_1_to_100_are_refused(mixed $poin): void
    {
        $this->assertDitolakDi('poin', fn () => $this->layani()->buat([...$this->dataBaru(), 'poin' => $poin]));
        $this->assertDitolakDi('poin', fn () => $this->layani()->ubah($this->aturan('I.A.1'), ['uraian' => 'Sama', 'poin' => $poin]));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function poinTidakSah(): array
    {
        return ['nol' => [0], 'seratus satu' => [101], 'negatif' => [-5], 'pecahan' => ['1.5'], 'huruf' => ['abc'], 'kosong' => [null]];
    }

    #[DataProvider('poinSah')]
    public function test_the_edges_1_and_100_are_accepted(int $poin): void
    {
        $this->assertSame($poin, $this->layani()->buat([...$this->dataBaru(), 'poin' => $poin])->fresh()->poin);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function poinSah(): array
    {
        return ['batas bawah' => [1], 'batas atas' => [100]];
    }

    public function test_an_empty_description_is_refused(): void
    {
        $this->assertDitolakDi('uraian', fn () => $this->layani()->buat([...$this->dataBaru(), 'uraian' => '   ']));
        $this->assertDitolakDi('uraian', fn () => $this->layani()->ubah($this->aturan('I.A.1'), ['uraian' => '', 'poin' => 10]));
    }

    public function test_the_opening_balance_category_cannot_be_chosen_for_a_new_rule(): void
    {
        $this->assertDitolakDi('kategori_poin_id', fn () => $this->layani()->buat([...$this->dataBaru(), 'kategori_poin_id' => $this->kategori('S')->id]));
    }

    public function test_an_unknown_category_is_refused(): void
    {
        $this->assertDitolakDi('kategori_poin_id', fn () => $this->layani()->buat([...$this->dataBaru(), 'kategori_poin_id' => 999999]));
        $this->assertDitolakDi('kategori_poin_id', fn () => $this->layani()->buat([...$this->dataBaru(), 'kategori_poin_id' => null]));
    }

    public function test_an_automatic_trigger_cannot_be_filled_for_a_new_rule(): void
    {
        $this->assertDitolakDi('pemicu_otomatis', fn () => $this->layani()->buat([...$this->dataBaru(), 'pemicu_otomatis' => PemicuPoin::Alpa->value]));
        $this->assertSame(0, AturanPoin::query()->where('kode', 'I.A.9')->count());
    }

    public function test_a_prestasi_rule_can_be_added_to_the_prestasi_category(): void
    {
        $aturan = $this->layani()->buat([...$this->dataBaru('P.9'), 'kategori_poin_id' => $this->kategori('P')->id]);

        $this->assertSame(9, $aturan->fresh()->urutan);
    }

    public function test_updating_changes_only_the_description_and_the_points(): void
    {
        $aturan = $this->aturan('II.B.1');
        $kategoriAsal = $aturan->kategori_poin_id;

        $this->layani()->ubah($aturan, [
            'uraian' => '  Uraian   baru ', 'poin' => 7,
            'kode' => 'X.X.X', 'kategori_poin_id' => $this->kategori('P')->id, 'pemicu_otomatis' => null, 'urutan' => 99,
        ]);

        $baru = $this->aturan('II.B.1');
        $this->assertSame('Uraian baru', $baru->uraian);
        $this->assertSame(7, $baru->poin);
        $this->assertSame($kategoriAsal, $baru->kategori_poin_id);
        $this->assertSame(PemicuPoin::Alpa, $baru->pemicu_otomatis);
        $this->assertNotSame(99, $baru->urutan);
        $this->assertSame(0, AturanPoin::query()->where('kode', 'X.X.X')->count());
    }

    public function test_a_rule_already_used_by_records_may_change_weight_and_old_records_keep_their_copy(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);

        $this->layani()->ubah($this->aturan('I.A.1'), ['uraian' => 'Uraian lain', 'poin' => 40]);

        $this->assertSame(40, $this->aturan('I.A.1')->poin);
        $this->assertSame(10, $catatan->fresh()->poin);
    }

    public function test_the_opening_balance_rule_cannot_be_updated_deactivated_or_duplicated(): void
    {
        $saldo = $this->aturan(AturanPoin::KODE_SALDO_AWAL);

        $this->assertDitolakDi('aturan', fn () => $this->layani()->ubah($saldo, ['uraian' => 'X', 'poin' => 5]));
        $this->assertDitolakDi('aturan', fn () => $this->layani()->nonaktifkan($this->pelaku, $saldo));
        $this->assertDitolakDi('kategori_poin_id', fn () => $this->layani()->buat([...$this->dataBaru('SALDO-AWAL-2'), 'kategori_poin_id' => $saldo->kategori_poin_id]));
        $this->assertTrue($saldo->fresh()->aktif());
        $this->assertSame(0, $saldo->fresh()->poin);
    }

    #[DataProvider('kodeBerpemicu')]
    public function test_a_rule_with_an_automatic_trigger_cannot_be_deactivated(string $kode): void
    {
        $this->assertDitolakDi('aturan', fn () => $this->layani()->nonaktifkan($this->pelaku, $this->aturan($kode)));
        $this->assertTrue($this->aturan($kode)->aktif());
        $this->assertSame(0, Activity::query()->where('event', 'aturan_dinonaktifkan')->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function kodeBerpemicu(): array
    {
        return ['terlambat' => ['II.A.1'], 'alpa' => ['II.B.1'], 'bolos' => ['II.B.4']];
    }

    public function test_a_rule_with_an_automatic_trigger_may_still_be_updated(): void
    {
        $this->layani()->ubah($this->aturan('II.B.1'), ['uraian' => 'Alpa', 'poin' => 8]);

        $this->assertSame(8, $this->aturan('II.B.1')->poin);
    }

    public function test_deactivating_and_activating_are_logged_explicitly_once_each(): void
    {
        $aturan = $this->aturan('I.A.1');

        $this->layani()->nonaktifkan($this->pelaku, $aturan);

        $this->assertFalse($this->aturan('I.A.1')->aktif());
        $log = Activity::query()->where('event', 'aturan_dinonaktifkan')->sole();
        $this->assertSame('Aturan poin dinonaktifkan', $log->description);
        $this->assertSame('kesiswaan', $log->log_name);
        $this->assertTrue($log->causer->is($this->pelaku));
        $this->assertTrue($log->subject->is($aturan));
        $this->assertSame('I.A.1', $log->properties['kode']);
        $this->assertSame(0, Activity::query()->where('subject_type', $aturan->getMorphClass())->where('subject_id', $aturan->id)->where('event', 'updated')->count(), 'Tidak ada log ganda dari trait LogsActivity.');

        $this->layani()->aktifkan($this->pelaku, $this->aturan('I.A.1'));

        $this->assertTrue($this->aturan('I.A.1')->aktif());
        $this->assertSame(1, Activity::query()->where('event', 'aturan_diaktifkan')->count());
        $this->assertSame(0, Activity::query()->where('subject_type', $aturan->getMorphClass())->where('subject_id', $aturan->id)->where('event', 'updated')->count());
    }

    public function test_repeating_deactivate_or_activate_does_nothing_and_logs_nothing(): void
    {
        $this->layani()->aktifkan($this->pelaku, $this->aturan('I.A.1'));
        $this->assertSame(0, Activity::query()->where('event', 'aturan_diaktifkan')->count());

        $this->layani()->nonaktifkan($this->pelaku, $this->aturan('I.A.1'));
        $this->layani()->nonaktifkan($this->pelaku, $this->aturan('I.A.1'));
        $this->assertSame(1, Activity::query()->where('event', 'aturan_dinonaktifkan')->count());
    }

    public function test_creating_and_updating_are_logged_by_the_model(): void
    {
        $aturan = $this->layani()->buat($this->dataBaru());
        $this->layani()->ubah($aturan, ['uraian' => 'Butir baru', 'poin' => 30]);

        $this->assertSame(1, Activity::query()->where('subject_id', $aturan->id)->where('description', 'Aturan poin dibuat')->count());
        $this->assertSame(1, Activity::query()->where('subject_id', $aturan->id)->where('event', 'updated')->count());
    }

    public function test_category_choices_leave_out_the_opening_balance_and_follow_the_order(): void
    {
        $pilihan = $this->layani()->pilihanKategori();

        $this->assertArrayNotHasKey($this->kategori('S')->id, $pilihan);
        $this->assertCount(KategoriPoin::query()->count() - 1, $pilihan);
        $this->assertSame('I.A KEPRIBADIAN', $pilihan[$this->kategori('A', 'I')->id]);
        $this->assertSame('Prestasi', $pilihan[$this->kategori('P')->id]);
        $this->assertSame($this->kategori('A', 'I')->id, array_key_first($pilihan));
    }
}
