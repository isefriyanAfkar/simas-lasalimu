<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Events\TahapPoinTercapai;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\TahapanPoin;
use App\Domains\Kesiswaan\Services\TindakLanjutService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Tahapan dan tindak lanjut otomatis (TahapanPoin), diuji lewat PoinService
 * yang memanggilnya di bawah kunci ringkasan. Hari ini 26 November 2026.
 * Total diatur lewat bobot aturan I.A.1 yang diubah sebelum dicatat: bobot
 * disalin ke catatan, jadi catatan lama tidak ikut berubah.
 */
class TahapanPoinTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        // Pembatalan pelanggaran hanya boleh oleh guru BK.
        $this->pelaku = $this->akunGuruBk();
    }

    public function test_reaching_the_first_threshold_creates_one_waiting_follow_up(): void
    {
        $this->tambah(25);

        $tugas = $this->satuTugas();
        $this->assertSame($this->siswa->id, $tugas->siswa_id);
        $this->assertSame($this->tahunAjaran->id, $tugas->tahun_ajaran_id);
        $this->assertSame(TahapPoin::Tahap25, $tugas->tahap);
        $this->assertSame(StatusTindakLanjut::Menunggu, $tugas->status);
        $this->assertSame(25, $tugas->total_saat_tercapai);
        $this->assertSame('2026-11-26 09:00:00', $tugas->tercapai_pada->format('Y-m-d H:i:s'));
        $this->assertNull($tugas->alasan_gugur);
        $this->assertNull($tugas->gugur_pada);
    }

    public function test_below_the_first_threshold_nothing_is_created(): void
    {
        $this->tambah(24);

        $this->assertSame(0, TindakLanjutPoin::query()->count());
    }

    public function test_the_opening_balance_also_creates_the_follow_up(): void
    {
        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 30, 'Dari aplikasi lama');

        $tugas = $this->satuTugas();
        $this->assertSame([TahapPoin::Tahap25, 30], [$tugas->tahap, $tugas->total_saat_tercapai]);
    }

    public function test_a_jump_creates_only_the_highest_reached_threshold(): void
    {
        $this->tambah(75);

        $tugas = $this->satuTugas();
        $this->assertSame([TahapPoin::Tahap70, 75], [$tugas->tahap, $tugas->total_saat_tercapai]);
        $this->assertSame(StatusTindakLanjut::Menunggu, $tugas->status);
    }

    public function test_a_waiting_follow_up_is_superseded_when_a_higher_threshold_is_reached(): void
    {
        $this->tambah(55);
        $this->travelTo('2026-11-26 10:00:00');

        $this->tambah(20);

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([TahapPoin::Tahap50, TahapPoin::Tahap70], $semua->pluck('tahap')->all());
        $this->assertSame([StatusTindakLanjut::Gugur, StatusTindakLanjut::Menunggu], $semua->pluck('status')->all());
        $this->assertSame('Dilampaui tahap 70', $semua[0]->alasan_gugur);
        $this->assertSame('2026-11-26 10:00:00', $semua[0]->gugur_pada->format('Y-m-d H:i:s'));
        $this->assertSame(75, $semua[1]->total_saat_tercapai);
        $this->assertNull($semua[1]->alasan_gugur);
    }

    public function test_a_finished_follow_up_stays_finished_when_a_higher_threshold_is_reached(): void
    {
        $this->tambah(55);
        // Fixture: BK menandai tugas selesai; layar penanganannya belum ada, jadi diset lewat model.
        $this->satuTugas()->update(['status' => StatusTindakLanjut::Selesai, 'tanggal_tindakan' => '2026-11-26']);

        $this->tambah(20);

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([StatusTindakLanjut::Selesai, StatusTindakLanjut::Menunggu], $semua->pluck('status')->all());
        $this->assertNull($semua[0]->alasan_gugur);
        $this->assertNull($semua[0]->gugur_pada);
    }

    public function test_falling_below_the_threshold_drops_the_waiting_follow_up(): void
    {
        $catatan = $this->tambah(25);

        $this->service()->batal($this->pelaku, $catatan, 'Salah catat');

        $tugas = $this->satuTugas();
        $this->assertSame(StatusTindakLanjut::Gugur, $tugas->status);
        $this->assertSame('Total poin turun di bawah ambang', $tugas->alasan_gugur);
        $this->assertNotNull($tugas->gugur_pada);
    }

    /**
     * Total 30 lalu 50 lalu kembali 30: tahap 25 sempat gugur karena
     * dilampaui, lalu tercapai lagi sebagai tahap tertinggi, jadi barisnya
     * diaktifkan kembali (bukan baris baru). Tahap 50 gugur karena total
     * turun di bawah ambang.
     */
    public function test_falling_to_a_lower_threshold_reactivates_that_row_and_drops_the_higher_one(): void
    {
        $this->tambah(30);
        $naik = $this->tambah(20);
        $this->assertSame(['gugur', 'menunggu'], TindakLanjutPoin::query()->orderBy('tahap')->pluck('status')->map(fn ($status) => $status->value)->all());

        $this->service()->batal($this->pelaku, $naik, 'Salah catat');

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([TahapPoin::Tahap25, TahapPoin::Tahap50], $semua->pluck('tahap')->all());
        $this->assertSame([StatusTindakLanjut::Menunggu, StatusTindakLanjut::Gugur], $semua->pluck('status')->all());
        $this->assertSame([30, null], [$semua[0]->total_saat_tercapai, $semua[0]->alasan_gugur]);
        $this->assertSame('Total poin turun di bawah ambang', $semua[1]->alasan_gugur);
    }

    /**
     * Skenario: total 30 membuat tahap 25; naik ke 50 membuat tahap 50 dan
     * menggugurkan tahap 25 (dilampaui). Tahap 50 ditandai selesai, lalu
     * total turun ke 30: status tahap mengikuti total saat ini, jadi tahap
     * 25 diaktifkan kembali (menunggu) dan tahap 50 yang selesai tidak
     * disentuh.
     */
    public function test_a_dropped_lower_threshold_is_reactivated_even_when_a_higher_one_is_finished(): void
    {
        $this->tambah(30);
        $naik = $this->tambah(20);
        // Fixture: BK menandai tahap 50 selesai; layar penanganannya belum ada, jadi diset lewat model.
        TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap50)->update(['status' => StatusTindakLanjut::Selesai]);

        $this->service()->batal($this->pelaku, $naik, 'Salah catat');

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([TahapPoin::Tahap25, TahapPoin::Tahap50], $semua->pluck('tahap')->all());
        $this->assertSame([StatusTindakLanjut::Menunggu, StatusTindakLanjut::Selesai], $semua->pluck('status')->all());
        $this->assertSame(1, $semua->where('status', StatusTindakLanjut::Menunggu)->count());
        $this->assertSame(1, Activity::query()->where('event', 'tahap_poin_diaktifkan_kembali')->count());
    }

    /**
     * Skenario: tahap 25 tidak pernah ada (total langsung 55 membuat tahap
     * 50). Tahap 50 selesai, catatan dibatalkan (total 0), lalu total 30:
     * tahap 25 yang belum pernah ada dibuat menunggu, tahap 50 yang selesai
     * tidak disentuh.
     */
    public function test_a_lower_threshold_is_created_even_when_a_higher_one_is_finished(): void
    {
        $besar = $this->tambah(55);
        // Fixture: tahap 50 ditandai selesai lewat model (layar penanganan belum ada).
        $this->satuTugas()->update(['status' => StatusTindakLanjut::Selesai]);
        $this->service()->batal($this->pelaku, $besar, 'Salah catat');

        $this->tambah(30);

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertCount(2, $semua);
        $this->assertSame([TahapPoin::Tahap25, TahapPoin::Tahap50], $semua->pluck('tahap')->all());
        $this->assertSame([StatusTindakLanjut::Menunggu, StatusTindakLanjut::Selesai], $semua->pluck('status')->all());
        $this->assertSame(30, $semua[0]->total_saat_tercapai);
    }

    /**
     * Skenario pengguna: tahap 70 selesai ditindak, lalu pelanggaran 50
     * dibatalkan sehingga total kembali 25. Tahap 25 yang sempat gugur
     * (dilampaui) hidup lagi di antrean BK, tahap 70 tetap selesai.
     */
    public function test_a_lower_threshold_returns_to_the_queue_after_the_higher_one_was_handled(): void
    {
        $this->tambah(25);
        $naik = $this->tambah(50);
        $semuaSebelum = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([StatusTindakLanjut::Gugur, StatusTindakLanjut::Menunggu], $semuaSebelum->pluck('status')->all());
        $this->assertSame('Dilampaui tahap 70', $semuaSebelum[0]->alasan_gugur);

        app(TindakLanjutService::class)->selesaikan($this->pelaku, $semuaSebelum[1], [
            'tanggal_tindakan' => '2026-11-26',
            'hasil' => 'Orang tua dipanggil',
        ]);
        Event::fake([TahapPoinTercapai::class]);

        $this->service()->batal($this->pelaku, $naik, 'Salah catat');

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([TahapPoin::Tahap25, TahapPoin::Tahap70], $semua->pluck('tahap')->all());
        $this->assertSame([StatusTindakLanjut::Menunggu, StatusTindakLanjut::Selesai], $semua->pluck('status')->all());
        $this->assertSame(25, $semua[0]->total_saat_tercapai);
        $this->assertNull($semua[0]->alasan_gugur);
        $this->assertSame('Orang tua dipanggil', $semua[1]->hasil);
        $this->assertSame('2026-11-26', $semua[1]->tanggal_tindakan->format('Y-m-d'));
        $this->assertNull($semua[1]->alasan_gugur);

        $antrean = app(PoinSiswa::class)->queryTindakLanjut($this->pelaku, StatusTindakLanjut::Menunggu)->get();
        $this->assertSame([$semua[0]->id], $antrean->pluck('id')->all());

        Event::assertDispatchedTimes(TahapPoinTercapai::class, 1);
        Event::assertDispatched(TahapPoinTercapai::class, fn (TahapPoinTercapai $e): bool => $e->tahap === TahapPoin::Tahap25 && $e->total === 25);
    }

    /**
     * Pembanding skenario di atas tanpa menyelesaikan tahap 70: tahap 25
     * sudah menunggu kembali sejak sebelum aturan baru.
     */
    public function test_the_lower_threshold_also_returns_when_the_higher_one_is_still_waiting(): void
    {
        $this->tambah(25);
        $naik = $this->tambah(50);

        $this->service()->batal($this->pelaku, $naik, 'Salah catat');

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([StatusTindakLanjut::Menunggu, StatusTindakLanjut::Gugur], $semua->pluck('status')->all());
        $this->assertSame(25, $semua[0]->total_saat_tercapai);
        $this->assertSame('Total poin turun di bawah ambang', $semua[1]->alasan_gugur);
    }

    /**
     * Lanjutan skenario pengguna: total turun lagi dari 25 ke 20, tahap 25
     * yang menunggu gugur karena total turun di bawah ambang.
     */
    public function test_the_returned_lower_threshold_drops_when_the_total_falls_below_it(): void
    {
        $this->tambah(20);
        $lima = $this->tambah(5);
        $naik = $this->tambah(50);
        $this->satuTugasSelesaiDiAtas();

        $this->service()->batal($this->pelaku, $naik, 'Salah catat');
        $this->assertSame(StatusTindakLanjut::Menunggu, TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap25)->sole()->status);

        $this->service()->batal($this->pelaku, $lima, 'Salah catat');

        $tahap25 = TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap25)->sole();
        $this->assertSame(StatusTindakLanjut::Gugur, $tahap25->status);
        $this->assertSame('Total poin turun di bawah ambang', $tahap25->alasan_gugur);
        $this->assertSame(StatusTindakLanjut::Selesai, TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap70)->sole()->status);
    }

    /**
     * Tahap 25 gugur karena dilampaui, tahap 70 selesai, total turun ke 50
     * (alasan menjadi "Dilampaui tahap 50"), lalu langsung ke 5: alasan gugur
     * tahap 25 diperbarui menjadi "turun di bawah ambang" (status dan waktu
     * gugur tetap), dengan satu log per pembaruan dan tanpa event tahap
     * tercapai.
     */
    public function test_a_superseded_row_gets_its_reason_updated_when_the_total_falls_below_its_threshold(): void
    {
        $this->tambah(5);
        $dua = $this->tambah(25);
        $tiga = $this->tambah(45);
        $this->satuTugasSelesaiDiAtas();
        $this->service()->batal($this->pelaku, $dua, 'Salah catat');
        $tahap25Sebelum = TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap25)->sole();
        $this->assertSame('Dilampaui tahap 50', $tahap25Sebelum->alasan_gugur);
        Event::fake([TahapPoinTercapai::class]);

        $this->service()->batal($this->pelaku, $tiga, 'Salah catat');

        $tahap25 = TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap25)->sole();
        $this->assertSame(StatusTindakLanjut::Gugur, $tahap25->status);
        $this->assertSame('Total poin turun di bawah ambang', $tahap25->alasan_gugur);
        $this->assertEquals($tahap25Sebelum->gugur_pada, $tahap25->gugur_pada);
        $this->assertSame(StatusTindakLanjut::Selesai, TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap70)->sole()->status);

        $this->assertSame(2, Activity::query()->where('event', 'tahap_poin_alasan_gugur_diperbarui')->count());
        $log = Activity::query()->where('event', 'tahap_poin_alasan_gugur_diperbarui')->orderByDesc('id')->firstOrFail();
        $this->assertSame('Alasan gugur tindak lanjut poin diperbarui', $log->description);
        $this->assertSame([
            'tindak_lanjut_poin_id' => $tahap25->id,
            'tahap' => 25,
            'status_lama' => 'gugur',
            'status_baru' => 'gugur',
            'total' => 5,
            'alasan_gugur' => 'Total poin turun di bawah ambang',
        ], $log->properties->all());
        Event::assertNotDispatched(TahapPoinTercapai::class);

        $this->tambah(1);
        $this->assertSame(2, Activity::query()->where('event', 'tahap_poin_alasan_gugur_diperbarui')->count());
    }

    /**
     * Total 25, turun ke 20 (tahap 25 gugur karena total turun), lalu naik
     * melewati tahap 50 ke 55: status tahap 25 tetap gugur, tetapi alasannya
     * kini "Dilampaui tahap 50", bukan "turun di bawah ambang" yang basi.
     */
    public function test_the_reason_follows_the_current_total_when_it_falls_and_then_rises_past_a_higher_threshold(): void
    {
        $this->tambah(20);
        $lima = $this->tambah(5);
        $this->service()->batal($this->pelaku, $lima, 'Salah catat');
        $this->assertSame('Total poin turun di bawah ambang', TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap25)->sole()->alasan_gugur);

        $this->tambah(35);

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([TahapPoin::Tahap25, TahapPoin::Tahap50], $semua->pluck('tahap')->all());
        $this->assertSame([StatusTindakLanjut::Gugur, StatusTindakLanjut::Menunggu], $semua->pluck('status')->all());
        $this->assertSame('Dilampaui tahap 50', $semua[0]->alasan_gugur);
        $this->assertNull($semua[1]->alasan_gugur);
        $this->assertSame(1, Activity::query()->where('event', 'tahap_poin_alasan_gugur_diperbarui')->count());
    }

    /**
     * Tahap 25 gugur karena dilampaui tahap 70; total turun ke 65 (tahap
     * tertinggi sekarang 50): alasan tahap 25 menjadi "Dilampaui tahap 50".
     */
    public function test_a_superseded_reason_names_the_current_highest_threshold_when_the_total_falls_to_a_middle_stage(): void
    {
        $this->tambah(20);
        $lima = $this->tambah(5);
        $this->tambah(45);
        $this->assertSame('Dilampaui tahap 70', TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap25)->sole()->alasan_gugur);

        $this->service()->batal($this->pelaku, $lima, 'Salah catat');

        $tahap25 = TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap25)->sole();
        $this->assertSame(StatusTindakLanjut::Gugur, $tahap25->status);
        $this->assertSame('Dilampaui tahap 50', $tahap25->alasan_gugur);
        $this->assertSame(StatusTindakLanjut::Menunggu, TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap50)->sole()->status);
        $this->assertSame('Total poin turun di bawah ambang', TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap70)->sole()->alasan_gugur);
    }

    public function test_a_higher_threshold_is_created_after_falling_below_a_finished_one(): void
    {
        $this->tambah(30);
        $naik = $this->tambah(20);
        // Fixture: tahap 50 ditandai selesai lewat model (layar penanganan belum ada).
        TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap50)->update(['status' => StatusTindakLanjut::Selesai]);
        $this->service()->batal($this->pelaku, $naik, 'Salah catat');
        Event::fake([TahapPoinTercapai::class]);

        $this->tambah(40);

        $semua = TindakLanjutPoin::query()->orderBy('tahap')->get();
        $this->assertSame([TahapPoin::Tahap25, TahapPoin::Tahap50, TahapPoin::Tahap70], $semua->pluck('tahap')->all());
        $this->assertSame([StatusTindakLanjut::Gugur, StatusTindakLanjut::Selesai, StatusTindakLanjut::Menunggu], $semua->pluck('status')->all());
        Event::assertDispatchedTimes(TahapPoinTercapai::class, 1);
        Event::assertDispatched(TahapPoinTercapai::class, fn (TahapPoinTercapai $e): bool => $e->tahap === TahapPoin::Tahap70 && $e->total === 70);
    }

    public function test_a_finished_follow_up_is_never_touched_when_the_total_falls(): void
    {
        $catatan = $this->tambah(25);
        // Fixture: tugas ditandai selesai lewat model (layar penanganan belum ada).
        $this->satuTugas()->update(['status' => StatusTindakLanjut::Selesai]);

        $this->service()->batal($this->pelaku, $catatan, 'Salah catat');

        $tugas = $this->satuTugas();
        $this->assertSame(StatusTindakLanjut::Selesai, $tugas->status);
        $this->assertNull($tugas->alasan_gugur);
        $this->assertNull($tugas->gugur_pada);
    }

    /**
     * Koreksi A: tahap yang gugur lalu tercapai lagi memakai baris yang
     * sama (unik per siswa, tahun ajaran, dan tahap), dengan total dan
     * waktu baru, dan alasan gugur dikosongkan.
     */
    public function test_reaching_a_dropped_threshold_again_reactivates_the_same_row(): void
    {
        $pertama = $this->tambah(50);
        $this->service()->batal($this->pelaku, $pertama, 'Salah catat');
        $this->assertSame(StatusTindakLanjut::Gugur, $this->satuTugas()->status);
        $this->travelTo('2026-11-26 11:30:00');

        $this->tambah(55);

        $tugas = $this->satuTugas();
        $this->assertSame(TahapPoin::Tahap50, $tugas->tahap);
        $this->assertSame(StatusTindakLanjut::Menunggu, $tugas->status);
        $this->assertSame(55, $tugas->total_saat_tercapai);
        $this->assertSame('2026-11-26 11:30:00', $tugas->tercapai_pada->format('Y-m-d H:i:s'));
        $this->assertNull($tugas->alasan_gugur);
        $this->assertNull($tugas->gugur_pada);

        $log = Activity::query()->whereIn('event', ['tahap_poin_dibuat', 'tahap_poin_gugur', 'tahap_poin_diaktifkan_kembali'])->orderBy('id')->get();
        $this->assertSame(['tahap_poin_dibuat', 'tahap_poin_gugur', 'tahap_poin_diaktifkan_kembali'], $log->pluck('event')->all());
    }

    public function test_the_log_records_the_facts_without_actor_or_violation_details(): void
    {
        $catatan = $this->tambah(25);
        $this->service()->batal($this->pelaku, $catatan, 'Alasan batal');
        $tugas = $this->satuTugas();

        $dibuat = Activity::query()->where('event', 'tahap_poin_dibuat')->sole();
        $this->assertSame('kesiswaan', $dibuat->log_name);
        $this->assertSame('Tindak lanjut poin dibuat', $dibuat->description);
        $this->assertNull($dibuat->causer);
        $this->assertTrue($dibuat->subject->is($this->siswa));
        $this->assertSame([
            'tindak_lanjut_poin_id' => $tugas->id,
            'tahap' => 25,
            'status_lama' => null,
            'status_baru' => 'menunggu',
            'total' => 25,
        ], $dibuat->properties->all());

        $gugur = Activity::query()->where('event', 'tahap_poin_gugur')->sole();
        $this->assertSame('Tindak lanjut poin gugur', $gugur->description);
        $this->assertSame([
            'tindak_lanjut_poin_id' => $tugas->id,
            'tahap' => 25,
            'status_lama' => 'menunggu',
            'status_baru' => 'gugur',
            'total' => 0,
            'alasan_gugur' => 'Total poin turun di bawah ambang',
        ], $gugur->properties->all());
    }

    public function test_a_finished_follow_up_is_not_recreated_after_falling_and_rising_again(): void
    {
        $pertama = $this->tambah(25);
        // Fixture: tugas ditandai selesai lewat model (layar penanganan belum ada).
        $this->satuTugas()->update(['status' => StatusTindakLanjut::Selesai]);
        $this->service()->batal($this->pelaku, $pertama, 'Salah catat');

        $this->tambah(30);

        $tugas = $this->satuTugas();
        $this->assertSame(StatusTindakLanjut::Selesai, $tugas->status);
        $this->assertSame(25, $tugas->total_saat_tercapai);
        $this->assertSame(0, Activity::query()->where('event', 'tahap_poin_diaktifkan_kembali')->count());
    }

    public function test_the_event_is_fired_on_create_and_reactivation_only(): void
    {
        Event::fake([TahapPoinTercapai::class]);

        $pertama = $this->tambah(25);
        Event::assertDispatchedTimes(TahapPoinTercapai::class, 1);
        Event::assertDispatched(TahapPoinTercapai::class, fn (TahapPoinTercapai $e): bool => $e->tindakLanjutPoinId === $this->satuTugas()->id
            && $e->siswaId === $this->siswa->id
            && $e->tahunAjaranId === $this->tahunAjaran->id
            && $e->tahap === TahapPoin::Tahap25
            && $e->total === 25);

        $this->tambah(5);
        Event::assertDispatchedTimes(TahapPoinTercapai::class, 1);

        $this->service()->batal($this->pelaku, $pertama, 'Salah catat');
        Event::assertDispatchedTimes(TahapPoinTercapai::class, 1);

        $this->tambah(25);
        Event::assertDispatchedTimes(TahapPoinTercapai::class, 2);
    }

    /**
     * Event::fake menghormati ShouldDispatchAfterCommit (EventFake::fakeEvent
     * menunda ke callback commit), tetapi di sini dibuktikan juga dengan
     * pendengar sungguhan: event tidak sampai selama transaksi luar belum
     * commit, dan dibuang kalau transaksi luar di-rollback.
     */
    public function test_the_event_reaches_listeners_only_after_the_outer_transaction_commits(): void
    {
        $diterima = [];
        Event::listen(TahapPoinTercapai::class, function (TahapPoinTercapai $event) use (&$diterima): void {
            $diterima[] = $event->tahap;
        });

        try {
            DB::transaction(function (): void {
                $this->tambah(25);

                throw new RuntimeException('Gagal setelah poin dicatat');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $diterima, 'Event tidak boleh terpancar dari transaksi yang di-rollback.');
        $this->assertSame(0, TindakLanjutPoin::query()->count());

        DB::transaction(function () use (&$diterima): void {
            $this->tambah(25);

            $this->assertSame([], $diterima, 'Event tidak boleh terpancar sebelum commit.');
        });

        $this->assertSame([TahapPoin::Tahap25], $diterima);
    }

    public function test_the_faked_event_is_also_discarded_on_rollback_and_kept_on_commit(): void
    {
        Event::fake([TahapPoinTercapai::class]);

        try {
            DB::transaction(function (): void {
                $this->tambah(25);

                throw new RuntimeException('Gagal setelah poin dicatat');
            });
        } catch (RuntimeException) {
        }

        Event::assertNotDispatched(TahapPoinTercapai::class);

        DB::transaction(fn () => $this->tambah(25));

        Event::assertDispatchedTimes(TahapPoinTercapai::class, 1);
    }

    /**
     * Prasyarat kunci: hanya PoinService (di bawah kunci ringkasan) yang
     * boleh memanggil TahapanPoin::sesuaikan.
     */
    public function test_only_the_point_service_calls_the_adjuster(): void
    {
        $pemanggil = [];

        foreach (File::allFiles(base_path('app')) as $berkas) {
            if (str_contains($berkas->getContents(), 'tahapanPoin->sesuaikan(') && $berkas->getFilename() !== 'TahapanPoin.php') {
                $pemanggil[] = $berkas->getFilename();
            }
        }

        $this->assertSame(['PoinService.php'], $pemanggil);
        $this->assertTrue(method_exists(TahapanPoin::class, 'sesuaikan'));
    }

    /**
     * Satu-satunya tugas siswa ini; gagal sebagai assertion kalau tidak
     * tepat satu.
     */
    private function satuTugas(): TindakLanjutPoin
    {
        $semua = TindakLanjutPoin::query()->get();
        $this->assertCount(1, $semua, 'Seharusnya tepat satu tindak lanjut.');

        return $semua->firstOrFail();
    }

    /**
     * Menyelesaikan tindak lanjut tahap 70 lewat TindakLanjutService (BK).
     */
    private function satuTugasSelesaiDiAtas(): void
    {
        $tahap70 = TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap70)->sole();

        app(TindakLanjutService::class)->selesaikan($this->pelaku, $tahap70, [
            'tanggal_tindakan' => '2026-11-26',
            'hasil' => 'Orang tua dipanggil',
        ]);
    }

    /**
     * Mencatat pelanggaran bernilai tepat $poin (bobot I.A.1 diubah dulu,
     * lalu disalin ke catatan).
     */
    private function tambah(int $poin): CatatanPoin
    {
        AturanPoin::query()->where('kode', 'I.A.1')->update(['poin' => $poin]);

        return $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), CarbonImmutable::now()->format('Y-m-d'), null);
    }
}
