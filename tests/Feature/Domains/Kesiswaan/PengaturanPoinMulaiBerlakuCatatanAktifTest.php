<?php

namespace Tests\Feature\Domains\Kesiswaan;

use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PengaturanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Memajukan atau mengisi poin_mulai_berlaku ditolak selama masih ada
 * catatan poin otomatis aktif bertanggal sebelum tanggal baru; yang
 * dimundurkan atau dikosongkan tidak terkena aturan ini. Hari ini 26
 * November 2026; catatan alpa aktif pada 24 November 2026.
 */
class PengaturanPoinMulaiBerlakuCatatanAktifTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        app()->setLocale('id');
    }

    public function test_memajukan_ditolak_bila_masih_ada_catatan_aktif_sebelum_tanggal_baru_dengan_jumlah_dan_perintah(): void
    {
        $this->aturMulai('2026-11-02');
        $this->buatCatatanAktif($this->siswa->id, '2026-11-24');

        $this->assertDitolak('2026-11-30', 'Masih ada 1 catatan poin otomatis aktif sebelum 2026-11-30. Batalkan dulu dengan: php artisan simas:hitung-ulang-poin --dari=2026-11-24 --sampai=2026-11-26 --mulai-berlaku=2026-11-30');

        $this->assertSame('2026-11-02', $this->segar()->poin_mulai_berlaku);
    }

    public function test_pesan_memakai_catatan_terawal_dan_jumlah_semua_catatan_aktif_sebelum_tanggal_baru(): void
    {
        $this->aturMulai('2026-11-02');
        $this->buatCatatanAktif($this->siswa->id, '2026-11-25');
        $this->buatCatatanAktif($this->siswaBaru()->id, '2026-11-23');
        $this->buatCatatanAktif($this->siswaBaru()->id, '2026-11-24');

        $this->assertDitolak('2026-11-27', 'Masih ada 3 catatan poin otomatis aktif sebelum 2026-11-27. Batalkan dulu dengan: php artisan simas:hitung-ulang-poin --dari=2026-11-23 --sampai=2026-11-26 --mulai-berlaku=2026-11-27');
    }

    public function test_tanpa_catatan_aktif_memajukan_diterima(): void
    {
        $this->aturMulai('2026-11-02');

        $this->pengaturanService()->simpan($this->operator(), ['poin_mulai_berlaku' => '2026-11-30']);

        $this->assertSame('2026-11-30', $this->segar()->poin_mulai_berlaku);
    }

    public function test_catatan_pada_tanggal_baru_atau_sesudahnya_tidak_menghalangi(): void
    {
        $this->aturMulai('2026-11-02');
        $this->buatCatatanAktif($this->siswa->id, '2026-11-26');

        $this->pengaturanService()->simpan($this->operator(), ['poin_mulai_berlaku' => '2026-11-26']);

        $this->assertSame('2026-11-26', $this->segar()->poin_mulai_berlaku);
    }

    public function test_catatan_yang_sudah_dibatalkan_tidak_dihitung(): void
    {
        $this->aturMulai('2026-11-02');
        $this->buatCatatanAktif($this->siswa->id, '2026-11-24');
        CatatanPoin::query()->update(['dibatalkan_pada' => now(), 'alasan_batal' => 'koreksi presensi']);

        $this->pengaturanService()->simpan($this->operator(), ['poin_mulai_berlaku' => '2026-11-30']);

        $this->assertSame('2026-11-30', $this->segar()->poin_mulai_berlaku);
    }

    public function test_sesudah_perintah_dengan_mulai_berlaku_simpan_diterima_dan_catatan_baru_di_sela_sela_menolaknya_lagi(): void
    {
        $this->aturMulai('2026-11-02');
        $this->buatCatatanAktif($this->siswa->id, '2026-11-24');
        $this->assertDitolak('2026-11-30', 'Masih ada 1 catatan poin otomatis aktif sebelum 2026-11-30. Batalkan dulu dengan: php artisan simas:hitung-ulang-poin --dari=2026-11-24 --sampai=2026-11-26 --mulai-berlaku=2026-11-30');

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-24', '--sampai' => '2026-11-26', '--mulai-berlaku' => '2026-11-30'])
            ->expectsOutputToContain('1 catatan dibatalkan, 1 siswa terdampak')
            ->assertSuccessful();
        $this->buatCatatanAktif($this->siswaBaru()->id, '2026-11-25');

        $this->assertDitolak('2026-11-30', 'Masih ada 1 catatan poin otomatis aktif sebelum 2026-11-30. Batalkan dulu dengan: php artisan simas:hitung-ulang-poin --dari=2026-11-25 --sampai=2026-11-26 --mulai-berlaku=2026-11-30');

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-11-25', '--sampai' => '2026-11-26', '--mulai-berlaku' => '2026-11-30'])->assertSuccessful();
        $this->pengaturanService()->simpan($this->operator(), ['poin_mulai_berlaku' => '2026-11-30']);

        $this->assertSame('2026-11-30', $this->segar()->poin_mulai_berlaku);
    }

    public function test_mengisi_saat_pengaturan_kosong_ditolak_dan_perintahnya_tanpa_mulai_berlaku(): void
    {
        $this->aturMulai('2026-11-02');
        $this->buatCatatanAktif($this->siswa->id, '2026-11-24');
        $this->aturMulai(null);

        $this->assertDitolak('2026-11-30', 'Masih ada 1 catatan poin otomatis aktif sebelum 2026-11-30. Batalkan dulu dengan: php artisan simas:hitung-ulang-poin --dari=2026-11-24 --sampai=2026-11-26');
    }

    public function test_memundurkan_dan_mengosongkan_tidak_terkena_aturan_ini(): void
    {
        $this->aturMulai('2026-11-02');
        $this->buatCatatanAktif($this->siswa->id, '2026-11-24');
        $this->aturMulai('2026-11-30');

        $this->pengaturanService()->simpan($this->operator(), ['poin_mulai_berlaku' => '2026-11-28']);
        $this->assertSame('2026-11-28', $this->segar()->poin_mulai_berlaku);

        $this->pengaturanService()->simpan($this->operator(), ['poin_mulai_berlaku' => null]);
        $this->assertNull($this->segar()->poin_mulai_berlaku);
    }

    public function test_menyimpan_tanggal_yang_sama_tidak_diperiksa_ulang(): void
    {
        $this->aturMulai('2026-11-02');
        $this->buatCatatanAktif($this->siswa->id, '2026-11-24');
        $this->aturMulai('2026-11-28');

        $this->pengaturanService()->simpan($this->operator(), ['poin_mulai_berlaku' => '2026-11-28']);

        $this->assertSame('2026-11-28', $this->segar()->poin_mulai_berlaku);
    }

    private function assertDitolak(string $tanggalBaru, string $pesan): void
    {
        try {
            $this->pengaturanService()->simpan($this->operator(), ['poin_mulai_berlaku' => $tanggalBaru]);
            $this->fail('Tanggal yang masih punya catatan aktif sebelumnya tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['poin_mulai_berlaku' => [$pesan]], $exception->errors());
        }
    }

    private function buatCatatanAktif(int $siswaId, string $tanggal): void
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
        app(PoinOtomatisService::class)->hitungUlang($siswaId, $tanggal);
    }

    private function aturMulai(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->poin_mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    private function segar(): PengaturanPresensi
    {
        app()->forgetInstance(PengaturanPresensi::class);

        return app(PengaturanPresensi::class);
    }

    private function operator(): User
    {
        return User::factory()->operator()->create();
    }

    private function pengaturanService(): PengaturanPresensiService
    {
        return app(PengaturanPresensiService::class);
    }
}
