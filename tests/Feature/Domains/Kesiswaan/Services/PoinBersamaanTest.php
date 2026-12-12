<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Dua penulis poin untuk siswa yang sama di dua sesi database sungguhan.
 * Datanya di-commit (DatabaseTerkomit), tanpa transaksi test yang
 * membungkus, seperti di produksi. Yang dibuktikan: penulis kedua menunggu
 * kunci baris ringkasan_poin (gagal karena lock wait timeout, bukan
 * deadlock) dan tidak menulis apa pun sebelum kunci itu didapat.
 */
class PoinBersamaanTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }
    use PoinContoh;

    private string $koneksiUtama;

    protected function setUp(): void
    {
        parent::setUp();

        $this->koneksiUtama = DB::getDefaultConnection();
        $this->siapkanPoin();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->koneksiUtama);
        $this->tearDownTerkomit();
    }

    /**
     * Sesi kedua memegang kunci eksklusif baris ringkasan. Penulis utama
     * menunggunya lalu gagal karena lock wait timeout; tidak ada catatan
     * yang tertulis separuh. Sesudah kunci dilepas penulisan berhasil, dan
     * hasil akhirnya dua catatan dengan total gabungan.
     */
    public function test_a_writer_waits_for_the_summary_lock_of_another_session_and_succeeds_after_it_is_released(): void
    {
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $kedua = DB::connection($this->koneksiKedua());
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $kedua->beginTransaction();
        $kedua->table('ringkasan_poin')->where('siswa_id', $this->siswa->id)->lockForUpdate()->get();

        $galat = null;

        try {
            $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null);
        } catch (QueryException $e) {
            $galat = $e;
        } finally {
            $kedua->rollBack();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $this->assertNotNull($galat, 'Penulis utama seharusnya menunggu kunci sesi kedua.');
        $this->assertStringContainsString('Lock wait timeout exceeded', $galat->getMessage());
        $this->assertStringNotContainsString('Deadlock', $galat->getMessage());
        $this->assertSame(1, CatatanPoin::query()->count());
        $this->assertSame(10, $this->ringkasan()->total_pelanggaran);

        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null);

        $this->assertSame(2, CatatanPoin::query()->count());
        $this->assertSame(20, $this->ringkasan()->total_pelanggaran);
    }

    /**
     * Sesi kedua hanya memegang kunci bersama baris ringkasan, yang tidak
     * menghalangi insertOrIgnore. Hanya lockForUpdate yang menunggu, jadi
     * penulis utama harus berhenti di kunci itu sebelum menulis catatan.
     */
    public function test_the_summary_is_locked_before_any_record_is_written(): void
    {
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $kedua = DB::connection($this->koneksiKedua());
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $kedua->beginTransaction();
        $kedua->table('ringkasan_poin')->where('siswa_id', $this->siswa->id)->sharedLock()->get();
        $kueri = $this->rekamKueri($this->koneksiUtama);

        $galat = null;

        try {
            $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null);
        } catch (QueryException $e) {
            $galat = $e;
        } finally {
            $kedua->rollBack();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $this->assertNotNull($galat, 'Penulis utama seharusnya menunggu kunci ringkasan.');
        $this->assertStringContainsString('Lock wait timeout exceeded', $galat->getMessage());
        $this->assertSame([], $this->kueriMengandung($kueri(), 'into `catatan_poin`'), 'Tidak boleh ada tulisan ke catatan_poin sebelum kunci didapat.');
        $this->assertSame(1, CatatanPoin::query()->count());
    }

    /**
     * Penulis kedua (sesi lain) mulai saat penulis pertama sudah menulis
     * catatannya tetapi belum commit. Penulis kedua menunggu di kunci
     * ringkasan dan gagal karena lock wait timeout tanpa menyentuh
     * ringkasan_poin atau catatan_poin; sesudah yang pertama commit, ia
     * berhasil dan totalnya mencakup keduanya.
     */
    public function test_two_writers_for_the_same_student_take_turns_and_the_total_covers_both(): void
    {
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.4'), '2026-11-19', null);
        $this->koneksiKedua();
        $kueri = $this->rekamKueri(self::KONEKSI_KEDUA);
        $galatKedua = null;
        $sudah = false;
        CatatanPoin::created(function () use (&$sudah, &$galatKedua): void {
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

        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);

        $this->assertTrue($sudah);
        $this->assertNotNull($galatKedua, 'Penulis kedua seharusnya menunggu kunci penulis pertama.');
        $this->assertStringContainsString('Lock wait timeout exceeded', $galatKedua->getMessage());
        $this->assertStringNotContainsString('Deadlock', $galatKedua->getMessage());
        $this->assertSame([], $this->kueriMengandung($kueri(), 'catatan_poin', 'ringkasan_poin'));
        $this->assertSame(2, CatatanPoin::query()->count());

        $this->sebagaiSesiKedua(fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null));

        $this->assertSame(3, CatatanPoin::query()->count());
        $this->assertSame(25, $this->ringkasan()->total_pelanggaran);
        $this->assertSame(TahapPoin::Tahap25, $this->ringkasan()->tahap);
    }

    /**
     * TahapanPoin berjalan di bawah kunci ringkasan: penulis pertama
     * melewati ambang 25 dan membuat tugas tahap 25 (belum commit); penulis
     * kedua menunggu kunci tanpa menyentuh tindak_lanjut_poin. Sesudah yang
     * pertama commit, penulis kedua berhasil dan tetap hanya ada satu tugas
     * tahap 25.
     */
    public function test_two_writers_crossing_the_same_threshold_produce_exactly_one_follow_up(): void
    {
        AturanPoin::query()->where('kode', 'I.A.1')->update(['poin' => 25]);
        $this->koneksiKedua();
        $kueri = $this->rekamKueri(self::KONEKSI_KEDUA);
        $galatKedua = null;
        $sudah = false;
        CatatanPoin::created(function () use (&$sudah, &$galatKedua): void {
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

        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);

        $this->assertNotNull($galatKedua, 'Penulis kedua seharusnya menunggu kunci penulis pertama.');
        $this->assertStringContainsString('Lock wait timeout exceeded', $galatKedua->getMessage());
        $this->assertSame([], $this->kueriMengandung($kueri(), 'tindak_lanjut_poin'));
        $this->assertSame(1, TindakLanjutPoin::query()->count());

        $this->sebagaiSesiKedua(fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null));

        $tugas = TindakLanjutPoin::query()->sole();
        $this->assertSame(TahapPoin::Tahap25, $tugas->tahap);
        $this->assertSame(25, $tugas->total_saat_tercapai);
        $this->assertSame(35, $this->ringkasan()->total_pelanggaran);
    }

    /**
     * Dua sesi mencatat saldo awal untuk siswa yang sama: yang kedua
     * menunggu kunci ringkasan, jadi tidak bisa memeriksa "belum ada saldo
     * awal" di tengah tulisan yang pertama. Sesudah yang pertama commit, yang
     * kedua ditolak dengan pesan biasa, dan hanya satu saldo awal tercatat.
     */
    public function test_the_opening_balance_cannot_be_recorded_twice_at_the_same_time(): void
    {
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.4'), '2026-11-19', null);
        $this->koneksiKedua();
        $kueri = $this->rekamKueri(self::KONEKSI_KEDUA);
        $galatKedua = null;
        $sudah = false;
        CatatanPoin::created(function () use (&$sudah, &$galatKedua): void {
            if ($sudah) {
                return;
            }
            $sudah = true;

            try {
                $this->sebagaiSesiKedua(fn () => $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 40, 'Sesi kedua'));
            } catch (QueryException $e) {
                $galatKedua = $e;
            }
        });

        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 30, 'Sesi pertama');

        $this->assertNotNull($galatKedua, 'Penulis kedua seharusnya menunggu kunci penulis pertama.');
        $this->assertStringContainsString('Lock wait timeout exceeded', $galatKedua->getMessage());
        $this->assertSame([], $this->kueriMengandung($kueri(), 'catatan_poin', 'ringkasan_poin'));

        try {
            $this->sebagaiSesiKedua(fn () => $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 40, 'Sesi kedua'));
            $this->fail('Saldo awal kedua seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('poin', $e->errors());
        }

        $saldoAwalId = AturanPoin::query()->where('kode', AturanPoin::KODE_SALDO_AWAL)->value('id');
        $this->assertSame(1, CatatanPoin::query()->where('aturan_poin_id', $saldoAwalId)->count());
        $this->assertSame(35, $this->ringkasan()->total_pelanggaran);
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
     * Kueri yang memuat salah satu potongan.
     *
     * @param  list<string>  $kueri
     * @return list<string>
     */
    private function kueriMengandung(array $kueri, string ...$potongan): array
    {
        return array_values(array_filter($kueri, function (string $sql) use ($potongan): bool {
            foreach ($potongan as $bagian) {
                if (str_contains($sql, $bagian)) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function ringkasan(): RingkasanPoin
    {
        return RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->where('tahun_ajaran_id', $this->tahunAjaran->id)->sole();
    }
}
