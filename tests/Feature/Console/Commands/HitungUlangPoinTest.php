<?php

namespace Tests\Feature\Console\Commands;

use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Attendance\Services\RekapPresensiKelas;
use App\Domains\Attendance\Services\SkorsingPresensi;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use App\Domains\Kesiswaan\Services\PoinService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * simas:hitung-ulang-poin: menghitung ulang poin otomatis per siswa per
 * tanggal dalam rentang. Hari ini 26 November 2026, jadi kemarin 25
 * November dan bawaan rentangnya 19 sampai 25 November 2026. Alpa
 * II.B.1 = 5 poin.
 */
class HitungUlangPoinTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
    }

    public function test_bawaan_memproses_tujuh_hari_sampai_kemarin_dan_tidak_menyentuh_hari_ini(): void
    {
        $this->aturMulai('2026-07-13');
        foreach (['2026-11-18', '2026-11-19', '2026-11-25', '2026-11-26'] as $tanggal) {
            $this->presensiAlpa($this->siswa->id, $tanggal);
        }

        $this->artisan('simas:hitung-ulang-poin')
            ->expectsOutputToContain('7 tanggal, 2 siswa diproses, 0 gagal')
            ->assertSuccessful();

        $this->assertSame(['2026-11-19', '2026-11-25'], CatatanPoin::query()->orderBy('tanggal')->get()->map(fn (CatatanPoin $catatan): string => $catatan->tanggal->toDateString())->all());
    }

    public function test_rentang_bawaan_dipangkas_ke_poin_mulai_berlaku(): void
    {
        $this->aturMulai('2026-11-23');
        foreach (['2026-11-22', '2026-11-23', '2026-11-25'] as $tanggal) {
            $this->presensiAlpa($this->siswa->id, $tanggal);
        }

        $this->artisan('simas:hitung-ulang-poin')
            ->expectsOutputToContain('3 tanggal, 2 siswa diproses, 0 gagal')
            ->assertSuccessful();

        $this->assertSame(['2026-11-23', '2026-11-25'], CatatanPoin::query()->orderBy('tanggal')->get()->map(fn (CatatanPoin $catatan): string => $catatan->tanggal->toDateString())->all());
    }

    public function test_pengaturan_kosong_mencetak_pesan_dan_selesai_sukses_tanpa_poin(): void
    {
        $this->presensiAlpa($this->siswa->id, '2026-11-25');

        $this->artisan('simas:hitung-ulang-poin')
            ->expectsOutputToContain('Poin otomatis belum berlaku')
            ->assertSuccessful();

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_dari_dan_sampai_eksplisit_boleh_sampai_hari_ini(): void
    {
        $this->aturMulai('2026-07-13');
        foreach (['2026-11-17', '2026-11-20', '2026-11-26', '2026-11-27'] as $tanggal) {
            $this->presensiAlpa($this->siswa->id, $tanggal);
        }

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-18', '--sampai' => '2026-11-26'])
            ->expectsOutputToContain('9 tanggal, 2 siswa diproses, 0 gagal')
            ->assertSuccessful();

        $this->assertSame(['2026-11-20', '2026-11-26'], CatatanPoin::query()->orderBy('tanggal')->get()->map(fn (CatatanPoin $catatan): string => $catatan->tanggal->toDateString())->all());
    }

    public function test_hanya_dari_memakai_kemarin_sebagai_sampai_dan_hanya_sampai_memakai_tujuh_hari_sebelumnya(): void
    {
        $this->aturMulai('2026-07-13');
        $this->presensiAlpa($this->siswa->id, '2026-11-20');

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24'])
            ->expectsOutputToContain('2 tanggal')
            ->assertSuccessful();
        $this->assertSame(0, CatatanPoin::query()->count());

        $this->artisan('simas:hitung-ulang-poin', ['--sampai' => '2026-11-20'])
            ->expectsOutputToContain('2 tanggal')
            ->assertSuccessful();
        $this->assertSame(1, CatatanPoin::query()->count());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function opsiTidakSah(): array
    {
        return [
            'format dari salah' => [['--dari' => '20-11-2026'], 'Format --dari harus Y-m-d'],
            'format sampai salah' => [['--sampai' => '2026-13-45'], 'Format --sampai harus Y-m-d'],
            'dari sesudah sampai' => [['--dari' => '2026-11-25', '--sampai' => '2026-11-24'], '--dari tidak boleh sesudah --sampai'],
            'rentang lebih dari 400 hari' => [['--dari' => '2025-10-01', '--sampai' => '2026-11-25'], 'paling banyak 400 hari'],
            'sampai sesudah hari ini' => [['--dari' => '2026-11-25', '--sampai' => '2026-11-27'], '--sampai tidak boleh sesudah hari ini'],
        ];
    }

    /**
     * @param  array<string, string>  $opsi
     */
    #[DataProvider('opsiTidakSah')]
    public function test_opsi_tidak_sah_ditolak_dengan_galat_dan_kode_keluar_gagal(array $opsi, string $pesan): void
    {
        $this->aturMulai('2026-07-13');
        $this->presensiAlpa($this->siswa->id, '2026-11-25');

        $this->artisan('simas:hitung-ulang-poin', $opsi)
            ->expectsOutputToContain($pesan)
            ->assertFailed();

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_rentang_tepat_empat_ratus_hari_diterima(): void
    {
        $this->aturMulai('2026-07-13');

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2025-10-22', '--sampai' => '2026-11-25'])
            ->expectsOutputToContain('400 tanggal')
            ->assertSuccessful();
    }

    public function test_menjalankan_dua_kali_tidak_mengubah_apa_pun_pada_lari_kedua(): void
    {
        $this->aturMulai('2026-07-13');
        $this->presensiAlpa($this->siswa->id, '2026-11-24');
        $this->presensiTerlambat($this->siswaBaru()->id, '2026-11-25', 10);

        $this->artisan('simas:hitung-ulang-poin')->assertSuccessful();
        $sesudahPertama = [CatatanPoin::query()->count(), RingkasanPoin::query()->count(), Activity::query()->count()];
        $this->assertSame([2, 2], [$sesudahPertama[0], $sesudahPertama[1]]);

        $this->artisan('simas:hitung-ulang-poin')->assertSuccessful();

        $this->assertSame($sesudahPertama, [CatatanPoin::query()->count(), RingkasanPoin::query()->count(), Activity::query()->count()]);
        $this->assertSame(0, CatatanPoin::query()->whereNotNull('dibatalkan_pada')->count());
    }

    public function test_catatan_aktif_yang_presensinya_dikoreksi_tanpa_event_ikut_dibatalkan(): void
    {
        $this->aturMulai('2026-07-13');
        $this->presensiAlpa($this->siswa->id, '2026-11-24');
        $this->artisan('simas:hitung-ulang-poin')->assertSuccessful();
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);

        PresensiHarian::query()->where('siswa_id', $this->siswa->id)->update(['status' => StatusPresensi::Hadir->value]);
        $this->artisan('simas:hitung-ulang-poin')->assertSuccessful();

        $catatan = CatatanPoin::query()->sole();
        $this->assertSame(PoinService::ALASAN_KOREKSI_PRESENSI, $catatan->alasan_batal);
        $this->assertSame(0, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_rentang_eksplisit_membatalkan_catatan_aktif_sebelum_poin_mulai_berlaku_yang_dimajukan(): void
    {
        $this->aturMulai('2026-07-13');
        $this->presensiAlpa($this->siswa->id, '2026-11-24');
        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-24'])->assertSuccessful();
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);

        $this->aturMulai('2026-11-25');
        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-24'])
            ->expectsOutputToContain('1 tanggal, 1 siswa diproses, 0 gagal')
            ->assertSuccessful();

        $catatan = CatatanPoin::query()->sole();
        $this->assertNotNull($catatan->dibatalkan_pada);
        $this->assertSame(PoinService::ALASAN_DI_LUAR_MASA_BERLAKU, $catatan->alasan_batal);
        $this->assertSame(0, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_mulai_berlaku_pengganti_membatalkan_catatan_tanpa_mengubah_pengaturan_dan_mencetak_jumlahnya(): void
    {
        $this->aturMulai('2026-07-13');
        $this->presensiAlpa($this->siswa->id, '2026-11-24');
        $this->presensiAlpa($this->siswaBaru()->id, '2026-11-24');
        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-24'])
            ->expectsOutputToContain('0 catatan dibatalkan, 0 siswa terdampak')
            ->assertSuccessful();

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-25', '--mulai-berlaku' => '2026-11-25'])
            ->expectsOutputToContain('2 tanggal, 2 siswa diproses, 0 gagal. 2 catatan dibatalkan, 2 siswa terdampak')
            ->assertSuccessful();

        $this->assertSame([PoinService::ALASAN_DI_LUAR_MASA_BERLAKU], CatatanPoin::query()->pluck('alasan_batal')->unique()->values()->all());
        $this->assertSame(0, CatatanPoin::query()->whereNull('dibatalkan_pada')->count());
        app()->forgetInstance(PengaturanPresensi::class);
        $this->assertSame('2026-07-13', app(PengaturanPresensi::class)->poin_mulai_berlaku);
    }

    public function test_mulai_berlaku_pengganti_tidak_membuat_catatan_baru(): void
    {
        $this->aturMulai('2026-07-13');
        $this->presensiAlpa($this->siswa->id, '2026-11-24');

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-25', '--mulai-berlaku' => '2026-11-25'])
            ->expectsOutputToContain('0 catatan dibatalkan, 0 siswa terdampak')
            ->assertSuccessful();

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_mulai_berlaku_pengganti_lebih_awal_dari_yang_tersimpan_ditolak_tanpa_mengubah_apa_pun(): void
    {
        $this->aturMulai('2026-11-20');
        $this->presensiAlpa($this->siswa->id, '2026-11-24');
        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-24'])->assertSuccessful();
        $this->assertSame(1, CatatanPoin::query()->whereNull('dibatalkan_pada')->count());

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-18', '--sampai' => '2026-11-25', '--mulai-berlaku' => '2026-11-19'])
            ->expectsOutputToContain('--mulai-berlaku (2026-11-19) tidak boleh lebih awal dari poin otomatis berlaku mulai yang tersimpan (2026-11-20)')
            ->assertFailed();

        $this->assertSame(1, CatatanPoin::query()->whereNull('dibatalkan_pada')->count());
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_mulai_berlaku_pengganti_sama_dengan_yang_tersimpan_diterima(): void
    {
        $this->aturMulai('2026-11-20');

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-24', '--mulai-berlaku' => '2026-11-20'])
            ->assertSuccessful();
    }

    public function test_mulai_berlaku_pengganti_ditolak_bila_pengaturan_masih_kosong(): void
    {
        $this->presensiAlpa($this->siswa->id, '2026-11-24');

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-24', '--mulai-berlaku' => '2026-11-25'])
            ->expectsOutputToContain('--mulai-berlaku hanya untuk memajukan, sedangkan poin otomatis berlaku mulai belum diisi')
            ->assertFailed();

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_mulai_berlaku_pengganti_dengan_format_salah_ditolak(): void
    {
        $this->aturMulai('2026-07-13');

        $this->artisan('simas:hitung-ulang-poin', ['--mulai-berlaku' => '25-11-2026'])
            ->expectsOutputToContain('Format --mulai-berlaku harus Y-m-d')
            ->assertFailed();
    }

    public function test_tanpa_opsi_mencetak_jumlah_catatan_dibatalkan_dan_siswa_terdampak(): void
    {
        $this->aturMulai('2026-07-13');
        $this->presensiAlpa($this->siswa->id, '2026-11-24');
        $this->artisan('simas:hitung-ulang-poin')->assertSuccessful();
        $this->aturMulai('2026-11-25');

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-25'])
            ->expectsOutputToContain('1 catatan dibatalkan, 1 siswa terdampak')
            ->assertSuccessful();
    }

    public function test_galat_satu_siswa_dilaporkan_tanpa_menghentikan_yang_lain_dan_kode_keluar_gagal(): void
    {
        Exceptions::fake();
        $this->aturMulai('2026-07-13');
        $gagal = $this->siswa;
        $lain = $this->siswaBaru();
        $this->presensiAlpa($gagal->id, '2026-11-25');
        $this->presensiAlpa($lain->id, '2026-11-25');
        $this->app->instance(PoinOtomatisService::class, new class($gagal->id) extends PoinOtomatisService
        {
            public function __construct(private int $idGagal)
            {
                parent::__construct(app(PresensiGerbang::class), app(RekapPresensiKelas::class), app(RombelSiswa::class), app(PeriodeAkademik::class), app(PoinService::class), app(WaktuSekolah::class), app(SkorsingPresensi::class));
            }

            public function hitungUlang(int $siswaId, string $tanggal, ?string $mulaiBerlaku = null): int
            {
                if ($siswaId === $this->idGagal) {
                    throw new RuntimeException('Galat uji');
                }

                return parent::hitungUlang($siswaId, $tanggal, $mulaiBerlaku);
            }
        });

        $this->artisan('simas:hitung-ulang-poin')
            ->expectsOutputToContain('7 tanggal, 2 siswa diproses, 1 gagal')
            ->assertFailed();

        Exceptions::assertReported(fn (RuntimeException $galat): bool => $galat->getMessage() === 'Galat uji');
        $this->assertSame([$lain->id], CatatanPoin::query()->pluck('siswa_id')->all());
    }

    public function test_dijadwalkan_harian_sesudah_penutupan_jurnal_dan_tanpa_tumpang_tindih(): void
    {
        $jadwal = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'simas:hitung-ulang-poin'));

        $this->assertNotNull($jadwal);
        $this->assertSame('30 1 * * *', $jadwal->expression);
        $this->assertTrue($jadwal->withoutOverlapping);
        $this->assertSame(60, $jadwal->expiresAt);
    }

    private function aturMulai(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->poin_mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    private function presensiAlpa(int $siswaId, string $tanggal): void
    {
        PresensiHarian::factory()->create([
            'siswa_id' => $siswaId,
            'tanggal' => $tanggal,
            'status' => StatusPresensi::Alpa,
            'jam_masuk' => null,
            'menit_terlambat' => null,
            'sumber' => SumberPresensi::Otomatis,
            'rombel_id' => $this->rombel->id,
        ]);
    }

    private function presensiTerlambat(int $siswaId, string $tanggal, int $menit): void
    {
        PresensiHarian::factory()->create([
            'siswa_id' => $siswaId,
            'tanggal' => $tanggal,
            'status' => StatusPresensi::Hadir,
            'jam_masuk' => '07:27:00',
            'menit_terlambat' => $menit,
            'sumber' => SumberPresensi::Scan,
            'rombel_id' => $this->rombel->id,
        ]);
    }
}
