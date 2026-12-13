<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use App\Domains\Kesiswaan\Services\PoinService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Hari skorsing tidak menghasilkan poin otomatis (PoinOtomatisService::
 * hitungUlang membaca skorsing lewat kontrak SkorsingPresensi), dan catatan
 * otomatis aktif pada hari itu dibatalkan dengan alasan "hari skorsing".
 * Hari ini 26 November 2026; kejadian pada 24 November 2026 (alpa II.B.1 = 5,
 * terlambat II.A.1 = 2). Skorsing dibuat dengan factory, jadi tidak ada event
 * yang memicu hitung ulang di luar pemanggilan test.
 */
class PoinOtomatisSkorsingTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private const string HARI = '2026-11-24';

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        $this->aturMulai('2026-07-13');
    }

    public function test_alpa_pada_hari_skorsing_tidak_menghasilkan_poin(): void
    {
        $this->presensi(StatusPresensi::Alpa, SumberPresensi::Manual, null);
        $this->skorsing('2026-11-23', '2026-11-27');

        $jumlah = $this->hitung();

        $this->assertSame([0, 0, 0], [$jumlah, CatatanPoin::query()->count(), RingkasanPoin::query()->count()]);
    }

    public function test_terlambat_dari_tap_kios_pada_hari_skorsing_tidak_menghasilkan_poin(): void
    {
        $this->presensi(StatusPresensi::Hadir, SumberPresensi::Scan, 10);
        $this->skorsing('2026-11-24', '2026-11-24');

        $this->hitung();

        $this->assertSame([0, 0], [CatatanPoin::query()->count(), RingkasanPoin::query()->count()]);
    }

    public function test_bolos_tersimpan_pada_hari_skorsing_tidak_menghasilkan_poin(): void
    {
        $pertemuan = PertemuanKelas::factory()->create(['semester_id' => $this->semester->id, 'tanggal' => self::HARI, 'jam_mulai_ke' => 1, 'jam_selesai_ke' => 1, 'rombel_id' => $this->rombel->id]);
        KehadiranKelas::query()->create(['pertemuan_kelas_id' => $pertemuan->id, 'siswa_id' => $this->siswa->id, 'rombel_id' => $this->rombel->id, 'status' => 'bolos']);
        $this->skorsing('2026-11-24', '2026-11-25');

        $this->hitung();

        $this->assertSame([0, 0], [CatatanPoin::query()->count(), RingkasanPoin::query()->count()]);
    }

    public function test_catatan_otomatis_aktif_dibatalkan_dengan_alasan_hari_skorsing(): void
    {
        $this->presensi(StatusPresensi::Alpa, SumberPresensi::Otomatis, null);
        $this->hitung();
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);
        $this->skorsing('2026-11-24', '2026-11-26');

        $jumlah = $this->hitung();

        $catatan = CatatanPoin::query()->sole();
        $this->assertSame([1, 'hari skorsing', null], [$jumlah, $catatan->alasan_batal, $catatan->dibatalkan_oleh]);
        $this->assertNotNull($catatan->dibatalkan_pada);
        $this->assertSame('hari skorsing', PoinService::ALASAN_SKORSING);
        $this->assertSame(0, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_hari_di_luar_rentang_skorsing_tetap_berpoin(): void
    {
        $this->presensi(StatusPresensi::Alpa, SumberPresensi::Otomatis, null);
        $this->skorsing('2026-11-25', '2026-11-27');

        $this->hitung();

        $this->assertSame([5], CatatanPoin::query()->whereNull('dibatalkan_pada')->pluck('poin')->all());
    }

    public function test_skorsing_yang_dibatalkan_tidak_menghalangi_poin(): void
    {
        $this->presensi(StatusPresensi::Alpa, SumberPresensi::Otomatis, null);
        SkorsingSiswa::factory()->dibatalkan()->create(['siswa_id' => $this->siswa->id, 'rombel_id' => $this->rombel->id, 'tanggal_mulai' => '2026-11-23', 'tanggal_selesai' => '2026-11-27']);

        $this->hitung();

        $this->assertSame([5], CatatanPoin::query()->whereNull('dibatalkan_pada')->pluck('poin')->all());
    }

    public function test_di_luar_masa_berlaku_tetap_memakai_alasan_masa_berlaku(): void
    {
        $this->presensi(StatusPresensi::Alpa, SumberPresensi::Otomatis, null);
        $this->hitung();
        $this->skorsing('2026-11-24', '2026-11-24');
        $this->aturMulai('2026-11-25');

        $this->hitung();

        $this->assertSame('di luar masa berlaku poin otomatis', CatatanPoin::query()->sole()->alasan_batal);
    }

    public function test_skorsing_tanpa_catatan_aktif_dan_tanpa_pemicu_tidak_menulis_apa_pun(): void
    {
        $this->skorsing('2026-11-24', '2026-11-24');

        $this->assertSame(0, $this->hitung());
        $this->assertSame([0, 0], [CatatanPoin::query()->count(), RingkasanPoin::query()->count()]);
    }

    private function skorsing(string $mulai, string $selesai): SkorsingSiswa
    {
        return SkorsingSiswa::factory()->create(['siswa_id' => $this->siswa->id, 'rombel_id' => $this->rombel->id, 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);
    }

    private function aturMulai(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->poin_mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    private function hitung(): int
    {
        return app(PoinOtomatisService::class)->hitungUlang($this->siswa->id, self::HARI);
    }

    private function presensi(StatusPresensi $status, SumberPresensi $sumber, ?int $menitTerlambat): PresensiHarian
    {
        return PresensiHarian::factory()->create([
            'siswa_id' => $this->siswa->id,
            'tanggal' => self::HARI,
            'status' => $status,
            'jam_masuk' => $status === StatusPresensi::Hadir ? '07:27:00' : null,
            'menit_terlambat' => $menitTerlambat,
            'sumber' => $sumber,
            'rombel_id' => $this->rombel->id,
        ]);
    }
}
