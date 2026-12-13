<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\SkorsingPresensi;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Bukti deadlock sungguhan antara skorsing dan penulis presensi, dengan DUA
 * proses PHP yang berjalan bersamaan (data di-commit, DatabaseTerkomit).
 * Satu proses PHP tidak bisa menjalankan dua transaksi yang saling menunggu,
 * jadi satu pihak dijalankan di proses anak (tests/Feature/Database/
 * AnakProses.php, kode Service yang SAMA, bukan SQL tiruan). Urutan
 * ditentukan tanpa tidur: anak memberi sinyal "SIAP" lewat pipa stdout
 * sesudah atau sebelum kueri tertentu, dan test pemanggil membaca pipa itu
 * (pembacaan memblokir); anak yang "tahan" menunggu satu baris di stdin.
 *
 * Hasil yang dibuktikan dicatat di docblock tiap test. MariaDB memilih
 * korban deadlock; test hanya menyatakan siapa korbannya karena itu yang
 * teramati, dan korban itu menentukan apa yang dialami pihak yang selamat.
 *
 * Jadwal contoh JadwalMengajarContoh: Senin 7 Desember 2026 (D) ditutup pada
 * Selasa 8 Desember 08.00; BK adalah Sari; Andi yang diskors.
 */
class SkorsingDeadlockProsesTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }
    use JadwalMengajarContoh;

    private string $koneksiUtama;

    /**
     * @var list<resource>
     */
    private array $prosesTerbuka = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->koneksiUtama = DB::getDefaultConnection();
        $this->siapkanJadwalMengajar();
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => LayananMapel::Bk->value]);
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-07';
        $pengaturan->save();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 10');
    }

    protected function tearDown(): void
    {
        foreach ($this->prosesTerbuka as $proses) {
            if (is_resource($proses)) {
                proc_close($proses);
            }
        }

        DB::setDefaultConnection($this->koneksiUtama);
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = null;
        $pengaturan->jurnal_mulai_berlaku = null;
        $pengaturan->save();

        $this->tearDownTerkomit();
    }

    /**
     * Skenario 1. Penutupan gerbang hari D (proses test) menyisipkan
     * penutupan_presensi(D) dan membaca skorsing dengan kunci bersama;
     * skorsing D+1..D+3 untuk Andi (proses anak), yang belum punya catatan
     * pada D, mengunci rentang presensi_harian(Andi, D+1..D+3), yang
     * next-key-nya mencakup celah (Andi, D). Penutupan lalu menyisipkan alpa
     * Andi pada D dan menunggu celah itu, sementara skorsing menunggu kunci
     * bersama penutupan di skorsing_siswa: siklus, jadi MariaDB menggagalkan
     * salah satunya (1213).
     */
    public function test_penutupan_gerbang_hari_d_dan_skorsing_d_plus_1_sampai_3_untuk_siswa_yang_sama_deadlock(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
        $anak = null;
        $this->pasangPengaitBacaSkorsing(function () use (&$anak): void {
            $anak = $this->mulaiAnak('skorsing_catat', [
                'user_id' => $this->sari->user->id,
                'siswa_id' => $this->andi->id,
                'mulai' => '2026-12-08',
                'selesai' => '2026-12-10',
                'sekarang' => '2026-12-08 08:00:00',
                'sinyal_setelah' => ['presensi_harian', 'for update'],
            ]);
            $this->assertTrue($this->tungguSinyal($anak), 'Anak skorsing tidak sampai mengunci presensi.');
        });
        $galat = null;
        $deadlockSebelum = $this->jumlahDeadlock();

        try {
            app(PenutupanPresensiService::class)->jalankan();
        } catch (QueryException $e) {
            $galat = $e;
        }

        $hasilAnak = $this->selesaikan($anak);

        $this->assertGreaterThanOrEqual(1, $this->jumlahDeadlock() - $deadlockSebelum, 'MariaDB harus mencatat paling sedikit satu deadlock (penghitung global, proses lain boleh ikut menaikkan).');
        $this->assertNotNull($galat, 'Korban deadlock yang teramati adalah penutupan gerbang.');
        $this->assertSame(1213, $galat->errorInfo[1] ?? null);
        $this->assertStringContainsString('Deadlock found', $galat->getMessage());
        $this->assertTrue($hasilAnak['ok'], 'Skorsing, pihak yang selamat, selesai dan commit.');
        $this->assertSame(1, SkorsingSiswa::query()->count());
        $this->assertSame(0, PenutupanPresensi::query()->where('kelompok', 'siswa')->count(), 'Penutupan yang digagalkan ikut rollback, termasuk barisnya.');
        $this->assertSame(0, PresensiHarian::query()->count());

        $lari = array_values(array_filter(app(PenutupanPresensiService::class)->jalankan(), fn (array $hari): bool => $hari['kelompok'] === 'siswa'));

        $this->assertSame('2026-12-07', $lari[0]['tanggal']);
        $this->assertSame(1, PenutupanPresensi::query()->where('kelompok', 'siswa')->where('tanggal', '2026-12-07')->count());
        $this->assertSame(1, PresensiHarian::query()->where('siswa_id', $this->andi->id)->where('tanggal', '2026-12-07')->count());
        $this->assertSame($lari[0]['alpa'], PresensiHarian::query()->where('kelompok', 'siswa')->where('tanggal', '2026-12-07')->count());
    }

    /**
     * Skenario 2. Pembatalan skorsing (proses anak A): sesudah mengunci
     * presensi_harian(Andi, D) (celah, karena catatannya sudah dihapus
     * skorsing) menunggu, lalu memulihkan alpa lewat insertOrIgnore.
     * Presensi manual (proses anak B) untuk Andi pada D yang sama: kunci
     * baris yang belum ada (celah, serasi dengan celah A), lalu insert.
     * Keduanya memegang celah dan masing-masing menyisipkan ke celah
     * lawan.
     */
    public function test_pembatalan_skorsing_dan_presensi_manual_untuk_siswa_dan_tanggal_tertutup_yang_sama(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
        $bk = $this->sari->user;
        $skorsing = app(SkorsingService::class)->catat($bk, ['siswa_id' => $this->andi->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);
        app(PenutupanPresensiService::class)->jalankan();
        $this->assertNull(PresensiHarian::query()->where('siswa_id', $this->andi->id)->first());
        $petugas = Ptk::factory()->create()->user;
        $petugas->assignRole(Peran::PetugasPresensi->value);

        $deadlockSebelum = $this->jumlahDeadlock();
        $a = $this->mulaiAnak('skorsing_batal', [
            'user_id' => $bk->id,
            'skorsing_id' => $skorsing->id,
            'alasan' => 'Salah catat',
            'sekarang' => '2026-12-08 08:00:00',
            'sinyal_setelah' => ['presensi_harian', 'for update'],
            'tahan' => true,
        ]);
        $this->assertTrue($this->tungguSinyal($a), 'Anak pembatalan tidak sampai mengunci presensi.');
        $b = $this->mulaiAnak('presensi_manual', [
            'user_id' => $petugas->id,
            'data' => ['kelompok' => 'siswa', 'orang_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'status' => 'hadir', 'jam_masuk' => '07:00', 'keterangan' => null],
            'sekarang' => '2026-12-08 08:00:00',
            'sinyal_sebelum' => 'insert into `presensi_harian`',
        ]);
        $this->assertTrue($this->tungguSinyal($b), 'Anak presensi manual tidak sampai ke insert.');
        fwrite($a['pipa'][0], "lanjut\n");
        fflush($a['pipa'][0]);

        $hasilA = $this->selesaikan($a);
        $hasilB = $this->selesaikan($b);

        $this->assertGreaterThanOrEqual(1, $this->jumlahDeadlock() - $deadlockSebelum, 'MariaDB harus mencatat paling sedikit satu deadlock (penghitung global, proses lain boleh ikut menaikkan).');
        $this->assertTrue($hasilA['ok'], 'Pembatalan, pihak yang selamat, selesai dan commit.');
        $this->assertFalse($hasilB['ok']);
        $this->assertSame(ValidationException::class, $hasilB['kelas']);
        $this->assertSame(2, $hasilB['transaksi_dimulai'], 'Percobaan pertama digagalkan deadlock dan diulang (attempts 3).');
        $this->assertSame(2, $hasilB['rollback']);
        $this->assertSame(['orang_id' => ['Andi sudah tercatat Alpa pada 2026-12-07. Gunakan Koreksi.']], $hasilB['validasi']);
        $rekap = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();
        $this->assertSame(['alpa', 'otomatis', 1], [$rekap->status->value, $rekap->sumber->value, PresensiHarian::query()->where('siswa_id', $this->andi->id)->count()]);
        $this->assertTrue(SkorsingSiswa::query()->sole()->dibatalkan());
    }

    private function jumlahDeadlock(): int
    {
        return (int) DB::selectOne("show global status like 'Innodb_deadlocks'")->Value;
    }

    /**
     * Pengait yang berjalan sekali, tepat sesudah penutupan (proses ini)
     * membaca skorsing dengan kunci bersama.
     *
     * @param  Closure(): void  $aksi
     */
    private function pasangPengaitBacaSkorsing(Closure $aksi): void
    {
        $jalan = false;
        $setelahBaca = function () use (&$jalan, $aksi): void {
            if ($jalan) {
                return;
            }

            $jalan = true;
            $aksi();
        };

        $this->app->extend(SkorsingPresensi::class, fn (SkorsingPresensi $asli): SkorsingPresensi => new class($asli, $setelahBaca) implements SkorsingPresensi
        {
            public function __construct(private SkorsingPresensi $asli, private Closure $setelahBaca) {}

            public function diskorsPada(int $siswaId, string $tanggal): bool
            {
                $hasil = $this->asli->diskorsPada($siswaId, $tanggal);
                ($this->setelahBaca)();

                return $hasil;
            }

            public function siswaDiskorsPada(string $tanggal, ?array $siswaId = null): array
            {
                $hasil = $this->asli->siswaDiskorsPada($tanggal, $siswaId);
                ($this->setelahBaca)();

                return $hasil;
            }

            public function rentang(?array $siswaId, string $dari, string $sampai): array
            {
                return $this->asli->rentang($siswaId, $dari, $sampai);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $parameter
     * @return array{proses: resource, pipa: array<int, resource>}
     */
    private function mulaiAnak(string $aksi, array $parameter): array
    {
        $lingkungan = array_merge(getenv(), [
            'ANAK_PARAMETER' => json_encode($parameter, JSON_THROW_ON_ERROR),
            'APP_ENV' => 'testing',
            'DB_DATABASE' => (string) config('database.connections.'.config('database.default').'.database'),
            'DB_URL' => '',
        ]);
        $pipa = [];
        $proses = proc_open(
            [PHP_BINARY, base_path('tests/Feature/Database/AnakProses.php'), $aksi],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipa,
            base_path(),
            $lingkungan,
        );
        $this->assertIsResource($proses);
        $this->prosesTerbuka[] = $proses;

        return ['proses' => $proses, 'pipa' => $pipa];
    }

    /**
     * Membaca stdout anak (memblokir) sampai baris "SIAP"; false kalau anak
     * selesai tanpa sinyal.
     *
     * @param  array{proses: resource, pipa: array<int, resource>}  $anak
     */
    private function tungguSinyal(array $anak): bool
    {
        $baris = fgets($anak['pipa'][1]);

        return $baris !== false && trim($baris) === 'SIAP';
    }

    /**
     * Menunggu anak selesai dan mengembalikan hasilnya.
     *
     * @param  array{proses: resource, pipa: array<int, resource>}|null  $anak
     * @return array<string, mixed>
     */
    private function selesaikan(?array $anak): array
    {
        $this->assertNotNull($anak);
        fclose($anak['pipa'][0]);
        $keluaran = (string) stream_get_contents($anak['pipa'][1]);
        $galat = (string) stream_get_contents($anak['pipa'][2]);
        proc_close($anak['proses']);

        foreach (explode("\n", $keluaran) as $baris) {
            if (str_starts_with($baris, 'HASIL ')) {
                /** @var array<string, mixed> */
                return json_decode(substr($baris, 6), true, 512, JSON_THROW_ON_ERROR);
            }
        }

        $this->fail("Anak tidak melapor. stdout: {$keluaran} stderr: {$galat}");
    }
}
