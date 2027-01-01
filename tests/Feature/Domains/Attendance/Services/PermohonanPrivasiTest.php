<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;
use Throwable;

/**
 * Pesan galat database memuat isi query, dan jejak galat memuat argumen.
 * Alasan izin dan alasan penolakan tidak boleh ikut ke berkas log lewat
 * keduanya. Setiap test memaksa galat saat menulis, melaporkan galat yang
 * lolos seperti yang dilakukan aplikasi, lalu membaca berkas lognya.
 */
class PermohonanPrivasiTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private const ALASAN = 'ZZRAHASIA7 dirawat di rumah sakit';

    private const PENOLAKAN = 'ZZTOLAK88 surat dokternya palsu';

    private const PESAN = 'Permohonan gagal disimpan karena galat sistem. Coba lagi; bila berulang, hubungi operator.';

    private string $berkasLog;

    private string $argumenJejak;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);

        $this->berkasLog = storage_path('framework/testing/privasi-'.bin2hex(random_bytes(6)).'.log');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->berkasLog, 'logging.channels.single.level' => 'debug']);
        Log::forgetChannel('single');

        // Keadaan terburuk: jejak galat ikut memuat argumen.
        $this->argumenJejak = (string) ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->argumenJejak);
        File::delete($this->berkasLog);

        parent::tearDown();
    }

    public function test_galat_database_saat_mencatat_tidak_menulis_alasan_izin_ke_log(): void
    {
        PermohonanPresensi::creating(fn (PermohonanPresensi $permohonan) => $permohonan->setAttribute('kolom_tidak_ada', 1));

        $galat = $this->galatDari(fn () => $this->catat());

        $this->assertLogAman('Penulisan permohonan gagal.', '"permohonan_id":null', 'QueryException', '42S22');
        $this->assertGalatSimpan('alasan', $galat);
        $this->assertSame(0, PermohonanPresensi::query()->count());
    }

    public function test_galat_database_saat_menolak_tidak_menulis_alasan_penolakan_ke_log(): void
    {
        $permohonan = $this->catat();
        PermohonanPresensi::updating(fn (PermohonanPresensi $satu) => $satu->setAttribute('kolom_tidak_ada', 1));

        $galat = $this->galatDari(fn () => app(PermohonanPresensiService::class)->tolak($this->operator, $permohonan, self::PENOLAKAN));

        $this->assertLogAman('Penulisan permohonan gagal.', '"permohonan_id":'.$permohonan->id.',', 'QueryException', '42S22');
        $this->assertGalatSimpan('alasan', $galat);
        $this->assertNull($permohonan->refresh()->alasan_penolakan);
    }

    public function test_galat_database_saat_mengonfirmasi_hanya_mencatat_nomor_kelas_dan_kode(): void
    {
        $permohonan = $this->catat();
        PermohonanPresensi::updating(fn (PermohonanPresensi $satu) => $satu->setAttribute('kolom_tidak_ada', 1));

        $galat = $this->galatDari(fn () => app(PermohonanPresensiService::class)->konfirmasi($this->operator, $permohonan));

        $this->assertLogAman('Penulisan permohonan gagal.', '"permohonan_id":'.$permohonan->id.',', 'QueryException', '42S22');
        $this->assertGalatSimpan('permohonan', $galat);
    }

    public function test_galat_database_saat_membatalkan_hanya_mencatat_nomor_kelas_dan_kode(): void
    {
        $permohonan = $this->catat();
        PermohonanPresensiHari::updating(fn (PermohonanPresensiHari $hari) => $hari->setAttribute('kolom_tidak_ada', 1));

        $galat = $this->galatDari(fn () => app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan));

        $this->assertLogAman('Penulisan permohonan gagal.', '"permohonan_id":'.$permohonan->id.',', 'QueryException', '42S22');
        $this->assertGalatSimpan('permohonan', $galat);
        $this->assertNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_galat_lain_saat_menolak_tidak_menulis_alasan_penolakan_lewat_jejak_galat(): void
    {
        $permohonan = $this->catat();
        PermohonanPresensi::updating(fn () => throw new RuntimeException('Rusak di tengah jalan.'));

        $galat = $this->galatDari(fn () => app(PermohonanPresensiService::class)->tolak($this->operator, $permohonan, self::PENOLAKAN));

        $this->assertInstanceOf(RuntimeException::class, $galat);
        $this->assertLogAman('Rusak di tengah jalan.', '[stacktrace]');
    }

    private function catat(): PermohonanPresensi
    {
        return app(PermohonanPresensiService::class)->catat($this->sari->user, [
            'siswa_id' => $this->andi->id, 'jenis' => 'sakit', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'alasan' => self::ALASAN,
        ]);
    }

    private function galatDari(Closure $kerja): Throwable
    {
        try {
            $kerja();
        } catch (Throwable $galat) {
            report($galat);

            return $galat;
        }

        $this->fail('Tulisan seharusnya gagal.');
    }

    private function assertGalatSimpan(string $kolom, Throwable $galat): void
    {
        $this->assertInstanceOf(ValidationException::class, $galat);
        $this->assertSame([$kolom => [self::PESAN]], $galat->errors());
    }

    /**
     * Log tidak memuat penanda kedua alasan maupun isi query, dan memuat
     * setiap potongan di $harusAda.
     */
    private function assertLogAman(string ...$harusAda): void
    {
        $isi = File::exists($this->berkasLog) ? File::get($this->berkasLog) : '';

        $this->assertSame([], array_values(array_filter(['ZZRAHASIA7', 'ZZTOLAK88', 'SQL:'], fn (string $potongan): bool => str_contains($isi, $potongan))), 'Bocor ke log.');
        $this->assertSame([], array_values(array_filter($harusAda, fn (string $potongan): bool => ! str_contains($isi, $potongan))), 'Tidak ada di log.');
    }
}
