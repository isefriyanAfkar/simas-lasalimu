<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\TindakLanjutService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Penyelesaian tindak lanjut (TindakLanjutService::selesaikan) berpapasan
 * dengan penulisan poin yang membuat TahapanPoin menyentuh tugas yang sama,
 * di dua sesi database sungguhan (data di-commit, DatabaseTerkomit). Urutan
 * ditentukan tetap: sesi pertama berhenti di tengah transaksinya (sesudah
 * memegang kunci ringkasan_poin) lewat event model, dan sesi kedua dijalankan
 * di titik itu. Yang dibuktikan: sesi kedua menunggu kunci ringkasan
 * (lock wait timeout, bukan deadlock) tanpa menyentuh catatan_poin,
 * ringkasan_poin, atau tindak_lanjut_poin; sesudah sesi pertama commit, sesi
 * kedua berjalan dan keadaan akhirnya sesuai urutan itu.
 */
class TindakLanjutBersamaanTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }
    use PoinContoh;

    private string $koneksiUtama;

    private User $guruBk;

    private CatatanPoin $catatan25;

    private TindakLanjutPoin $tugas25;

    protected function setUp(): void
    {
        parent::setUp();

        $this->koneksiUtama = DB::getDefaultConnection();
        $this->siapkanPoin();
        AturanPoin::query()->where('kode', 'I.A.1')->update(['poin' => 25]);
        AturanPoin::query()->where('kode', 'I.A.2')->update(['poin' => 25]);
        $this->guruBk = $this->akunGuruBk();
        $this->catatan25 = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->tugas25 = TindakLanjutPoin::query()->sole();
        $this->koneksiKedua();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->koneksiUtama);
        $this->tearDownTerkomit();
    }

    /**
     * Penyelesaian lebih dulu: pembatalan di sesi lain menunggu kunci
     * ringkasan. Sesudah penyelesaian commit, pembatalan menurunkan total ke
     * 0, tetapi tugas yang sudah selesai tidak digugurkan.
     */
    public function test_a_cancellation_during_completion_waits_and_the_completed_task_is_not_dropped(): void
    {
        $kueri = $this->rekamKueri(self::KONEKSI_KEDUA);
        $galatKedua = null;
        $sudah = false;
        TindakLanjutPoin::updated(function () use (&$sudah, &$galatKedua): void {
            if ($sudah) {
                return;
            }
            $sudah = true;

            try {
                $this->sebagaiSesiKedua(fn () => $this->service()->batal($this->guruBk, $this->catatan25, 'Salah catat'));
            } catch (QueryException $e) {
                $galatKedua = $e;
            }
        });

        $this->selesaikan();

        $this->assertTrue($sudah);
        $this->assertTimeoutTanpaDeadlock($galatKedua);
        $this->assertSame([], $this->kueriTerlarang($kueri()));
        $this->assertSame(StatusTindakLanjut::Selesai, $this->tugasTerkini($this->tugas25)->status);

        $this->sebagaiSesiKedua(fn () => $this->service()->batal($this->guruBk, $this->catatan25, 'Salah catat'));

        $tugas = $this->tugasTerkini($this->tugas25);
        $this->assertSame(StatusTindakLanjut::Selesai, $tugas->status);
        $this->assertNull($tugas->gugur_pada);
        $this->assertNull($tugas->alasan_gugur);
        $this->assertSame(0, $this->ringkasan()->total_pelanggaran);
        $this->assertNotNull($this->catatan25->fresh()->dibatalkan_pada);
    }

    /**
     * Pembatalan lebih dulu: penyelesaian di sesi lain (dengan model tugas
     * yang usang, masih menunggu) menunggu kunci ringkasan tanpa menyentuh
     * tugas. Sesudah pembatalan commit, tugas gugur dan penyelesaian ditolak.
     */
    public function test_a_completion_during_cancellation_waits_and_is_then_rejected_because_the_task_dropped(): void
    {
        $kueri = $this->rekamKueri(self::KONEKSI_KEDUA);
        $galatKedua = null;
        $sudah = false;
        CatatanPoin::updated(function () use (&$sudah, &$galatKedua): void {
            if ($sudah) {
                return;
            }
            $sudah = true;

            try {
                $this->sebagaiSesiKedua(fn () => $this->selesaikan());
            } catch (QueryException $e) {
                $galatKedua = $e;
            }
        });

        $this->service()->batal($this->guruBk, $this->catatan25, 'Salah catat');

        $this->assertTrue($sudah);
        $this->assertTimeoutTanpaDeadlock($galatKedua);
        $this->assertSame([], $this->kueriTerlarang($kueri()));
        $this->assertSame(StatusTindakLanjut::Gugur, $this->tugasTerkini($this->tugas25)->status);

        try {
            $this->sebagaiSesiKedua(fn () => $this->selesaikan());
            $this->fail('Penyelesaian tugas yang gugur seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sudah gugur', $e->errors()['hasil'][0]);
        }

        $tugas = $this->tugasTerkini($this->tugas25);
        $this->assertSame(StatusTindakLanjut::Gugur, $tugas->status);
        $this->assertNull($tugas->tanggal_tindakan);
        $this->assertNull($tugas->hasil);
        $this->assertSame('Total poin turun di bawah ambang', $tugas->alasan_gugur);
    }

    /**
     * Penyelesaian lebih dulu: pencatatan yang menaikkan total ke tahap 50 di
     * sesi lain menunggu. Sesudah commit, tugas tahap 25 yang sudah selesai
     * tidak "dilampaui" dan tahap 50 menjadi tugas baru yang menunggu.
     */
    public function test_a_record_reaching_a_higher_stage_during_completion_waits_and_leaves_the_completed_task(): void
    {
        $kueri = $this->rekamKueri(self::KONEKSI_KEDUA);
        $galatKedua = null;
        $sudah = false;
        TindakLanjutPoin::updated(function () use (&$sudah, &$galatKedua): void {
            if ($sudah) {
                return;
            }
            $sudah = true;

            try {
                $this->sebagaiSesiKedua(fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null));
            } catch (QueryException $e) {
                $galatKedua = $e;
            }
        });

        $this->selesaikan();

        $this->assertTrue($sudah);
        $this->assertTimeoutTanpaDeadlock($galatKedua);
        $this->assertSame([], $this->kueriTerlarang($kueri()));
        $this->assertSame(1, CatatanPoin::query()->count());

        $this->sebagaiSesiKedua(fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null));

        $this->assertSame(StatusTindakLanjut::Selesai, $this->tugasTerkini($this->tugas25)->status);
        $baru = TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap50->value)->sole();
        $this->assertSame(StatusTindakLanjut::Menunggu, $baru->status);
        $this->assertSame(50, $this->ringkasan()->total_pelanggaran);
    }

    /**
     * Pencatatan ke tahap 50 lebih dulu: penyelesaian di sesi lain menunggu
     * kunci ringkasan tanpa menyentuh tugas. Sesudah commit, tugas tahap 25
     * gugur karena dilampaui dan penyelesaian ditolak.
     */
    public function test_a_completion_during_a_record_reaching_a_higher_stage_waits_and_is_then_rejected(): void
    {
        $kueri = $this->rekamKueri(self::KONEKSI_KEDUA);
        $galatKedua = null;
        $sudah = false;
        CatatanPoin::created(function () use (&$sudah, &$galatKedua): void {
            if ($sudah) {
                return;
            }
            $sudah = true;

            try {
                $this->sebagaiSesiKedua(fn () => $this->selesaikan());
            } catch (QueryException $e) {
                $galatKedua = $e;
            }
        });

        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null);

        $this->assertTrue($sudah);
        $this->assertTimeoutTanpaDeadlock($galatKedua);
        $this->assertSame([], $this->kueriTerlarang($kueri()));

        try {
            $this->sebagaiSesiKedua(fn () => $this->selesaikan());
            $this->fail('Penyelesaian tugas yang gugur seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sudah gugur', $e->errors()['hasil'][0]);
        }

        $tugas = $this->tugasTerkini($this->tugas25);
        $this->assertSame(StatusTindakLanjut::Gugur, $tugas->status);
        $this->assertSame('Dilampaui tahap 50', $tugas->alasan_gugur);
        $this->assertNull($tugas->hasil);
        $this->assertSame(StatusTindakLanjut::Menunggu, TindakLanjutPoin::query()->where('tahap', TahapPoin::Tahap50->value)->sole()->status);
    }

    /**
     * Menyelesaikan tugas tahap 25 memakai model yang dimuat sebelum urutan
     * dimulai (bisa usang).
     */
    private function selesaikan(): TindakLanjutPoin
    {
        return app(TindakLanjutService::class)->selesaikan($this->guruBk, $this->tugas25, [
            'tanggal_tindakan' => '2026-11-26',
            'hasil' => 'Siswa dipanggil dan dibina',
        ]);
    }

    private function assertTimeoutTanpaDeadlock(?QueryException $galat): void
    {
        $this->assertNotNull($galat, 'Sesi kedua seharusnya menunggu kunci sesi pertama.');
        $this->assertStringContainsString('Lock wait timeout exceeded', $galat->getMessage());
        $this->assertStringNotContainsString('Deadlock', $galat->getMessage());
    }

    private function tugasTerkini(TindakLanjutPoin $tugas): TindakLanjutPoin
    {
        return TindakLanjutPoin::query()->whereKey($tugas->getKey())->sole();
    }

    private function ringkasan(): RingkasanPoin
    {
        return RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->where('tahun_ajaran_id', $this->tahunAjaran->id)->sole();
    }

    /**
     * Menjalankan $kerja dengan koneksi kedua sebagai koneksi bawaan, jadi
     * model dan DB::transaction memakai sesi database yang lain.
     */
    private function sebagaiSesiKedua(callable $kerja): mixed
    {
        $semula = DB::getDefaultConnection();
        DB::setDefaultConnection(self::KONEKSI_KEDUA);

        try {
            return $kerja();
        } finally {
            DB::setDefaultConnection($semula);
        }
    }

    /**
     * Merekam SQL yang berhasil dijalankan koneksi $nama; hasilnya diambil
     * dengan memanggil fungsi yang dikembalikan.
     *
     * @return callable(): list<string>
     */
    private function rekamKueri(string $nama): callable
    {
        $kueri = [];
        DB::listen(function (QueryExecuted $query) use ($nama, &$kueri): void {
            if ($query->connectionName === $nama) {
                $kueri[] = $query->sql;
            }
        });

        return function () use (&$kueri): array {
            return $kueri;
        };
    }

    /**
     * Kueri sesi kedua yang menyentuh tabel yang dijaga kunci ringkasan.
     *
     * @param  list<string>  $kueri
     * @return list<string>
     */
    private function kueriTerlarang(array $kueri): array
    {
        return array_values(array_filter($kueri, fn (string $sql): bool => str_contains($sql, 'catatan_poin')
            || str_contains($sql, 'ringkasan_poin')
            || str_contains($sql, 'tindak_lanjut_poin')));
    }
}
