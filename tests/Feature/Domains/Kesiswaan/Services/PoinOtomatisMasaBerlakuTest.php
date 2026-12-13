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
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use App\Domains\Kesiswaan\Services\PoinService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Masa berlaku poin otomatis (PengaturanPresensi::poin_mulai_berlaku) pada
 * PoinOtomatisService::hitungUlang, dan daftar siswa yang perlu dihitung
 * pada satu tanggal. Hari ini 26 November 2026; semua kejadian pada
 * 24 November 2026 (alpa II.B.1 = 5 poin).
 */
class PoinOtomatisMasaBerlakuTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private const string HARI = '2026-11-24';

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
    }

    public function test_pengaturan_kosong_berarti_poin_otomatis_belum_berlaku_dan_tidak_menulis_apa_pun(): void
    {
        $this->presensiAlpa($this->siswa->id);
        $jumlahLog = Activity::query()->count();

        $this->hitung($this->siswa->id);

        $this->assertSame([0, 0, $jumlahLog], [CatatanPoin::query()->count(), RingkasanPoin::query()->count(), Activity::query()->count()]);
    }

    public function test_tanggal_sebelum_mulai_berlaku_tidak_menghasilkan_poin(): void
    {
        $this->aturMulai('2026-11-25');
        $this->presensiAlpa($this->siswa->id);

        $this->hitung($this->siswa->id);

        $this->assertSame([0, 0], [CatatanPoin::query()->count(), RingkasanPoin::query()->count()]);
    }

    public function test_tanggal_pada_atau_sesudah_mulai_berlaku_menghasilkan_poin(): void
    {
        $this->aturMulai(self::HARI);
        $this->presensiAlpa($this->siswa->id);

        $this->hitung($this->siswa->id);

        $this->assertSame([5], CatatanPoin::query()->pluck('poin')->all());
    }

    public function test_mulai_dimajukan_sesudah_catatan_ada_membatalkan_catatan_dengan_alasan_di_luar_masa_berlaku(): void
    {
        $this->aturMulai(self::HARI);
        $this->presensiAlpa($this->siswa->id);
        $this->hitung($this->siswa->id);
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);

        $this->aturMulai('2026-11-25');
        $this->hitung($this->siswa->id);

        $catatan = CatatanPoin::query()->sole();
        $this->assertNotNull($catatan->dibatalkan_pada);
        $this->assertNull($catatan->dibatalkan_oleh);
        $this->assertSame('di luar masa berlaku poin otomatis', $catatan->alasan_batal);
        $this->assertSame('di luar masa berlaku poin otomatis', PoinService::ALASAN_DI_LUAR_MASA_BERLAKU);
        $this->assertSame(0, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_pengaturan_dikosongkan_kembali_membatalkan_catatan_aktif(): void
    {
        $this->aturMulai(self::HARI);
        $this->presensiAlpa($this->siswa->id);
        $this->hitung($this->siswa->id);

        $this->aturMulai(null);
        $this->hitung($this->siswa->id);

        $this->assertSame('di luar masa berlaku poin otomatis', CatatanPoin::query()->sole()->alasan_batal);
    }

    public function test_batas_pengganti_membatalkan_catatan_tanpa_mengubah_pengaturan_dan_mengembalikan_jumlahnya(): void
    {
        $this->aturMulai(self::HARI);
        $this->presensiAlpa($this->siswa->id);
        $this->assertSame(0, $this->hitung($this->siswa->id));
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);

        $jumlah = app(PoinOtomatisService::class)->hitungUlang($this->siswa->id, self::HARI, '2026-11-25');

        $this->assertSame(1, $jumlah);
        $catatan = CatatanPoin::query()->sole();
        $this->assertSame(PoinService::ALASAN_DI_LUAR_MASA_BERLAKU, $catatan->alasan_batal);
        $this->assertSame(0, RingkasanPoin::query()->sole()->total_pelanggaran);
        app()->forgetInstance(PengaturanPresensi::class);
        $this->assertSame(self::HARI, app(PengaturanPresensi::class)->poin_mulai_berlaku);
        $this->assertSame(0, app(PoinOtomatisService::class)->hitungUlang($this->siswa->id, self::HARI, '2026-11-25'));
    }

    public function test_batas_pengganti_tidak_membuat_catatan_pada_tanggal_sebelumnya(): void
    {
        $this->aturMulai('2026-11-01');
        $this->presensiAlpa($this->siswa->id);

        $jumlah = app(PoinOtomatisService::class)->hitungUlang($this->siswa->id, self::HARI, '2026-11-25');

        $this->assertSame([0, 0, 0], [$jumlah, CatatanPoin::query()->count(), RingkasanPoin::query()->count()]);
    }

    public function test_hitung_ulang_biasa_mengembalikan_jumlah_catatan_yang_dibatalkan_karena_koreksi(): void
    {
        $this->aturMulai(self::HARI);
        $this->presensiAlpa($this->siswa->id);
        $this->hitung($this->siswa->id);
        PresensiHarian::query()->where('siswa_id', $this->siswa->id)->update(['status' => StatusPresensi::Hadir->value]);

        $this->assertSame(1, $this->hitung($this->siswa->id));
        $this->assertSame(PoinService::ALASAN_KOREKSI_PRESENSI, CatatanPoin::query()->sole()->alasan_batal);
    }

    public function test_siswa_yang_perlu_dihitung_adalah_gabungan_alpa_terlambat_bolos_dan_catatan_aktif_tanpa_ganda(): void
    {
        $this->aturMulai(self::HARI);
        $alpa = $this->siswa;
        $terlambat = $this->siswaBaru();
        $bolos = $this->siswaBaru();
        $hadirTepat = $this->siswaBaru();
        $dikoreksi = $this->siswaBaru();
        $this->presensiAlpa($alpa->id);
        $this->presensiTerlambat($terlambat->id, 12);
        $this->presensiTerlambat($hadirTepat->id, 0);
        $this->presensiAlpa($alpa->id, '2026-11-23');
        $this->bolos($bolos->id);
        $this->bolos($alpa->id);
        $this->presensiAlpa($dikoreksi->id);
        $this->hitung($dikoreksi->id);
        PresensiHarian::query()->where('siswa_id', $dikoreksi->id)->update(['status' => StatusPresensi::Hadir->value]);

        $hasil = app(PoinOtomatisService::class)->siswaYangPerluDihitung(self::HARI);

        $diharapkan = [$alpa->id, $terlambat->id, $bolos->id, $dikoreksi->id];
        sort($diharapkan);
        $this->assertSame($diharapkan, $hasil);
    }

    private function aturMulai(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->poin_mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    private function hitung(int $siswaId): int
    {
        return app(PoinOtomatisService::class)->hitungUlang($siswaId, self::HARI);
    }

    private function presensiAlpa(int $siswaId, string $tanggal = self::HARI): void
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

    private function presensiTerlambat(int $siswaId, int $menit): void
    {
        PresensiHarian::factory()->create([
            'siswa_id' => $siswaId,
            'tanggal' => self::HARI,
            'status' => StatusPresensi::Hadir,
            'jam_masuk' => '07:27:00',
            'menit_terlambat' => $menit,
            'sumber' => SumberPresensi::Scan,
            'rombel_id' => $this->rombel->id,
        ]);
    }

    private function bolos(int $siswaId): void
    {
        $pertemuan = PertemuanKelas::query()->where('tanggal', self::HARI)->where('jam_mulai_ke', 1)->where('rombel_id', $this->rombel->id)->first()
            ?? PertemuanKelas::factory()->create(['semester_id' => $this->semester->id, 'tanggal' => self::HARI, 'jam_mulai_ke' => 1, 'jam_selesai_ke' => 1, 'rombel_id' => $this->rombel->id]);
        KehadiranKelas::query()->create(['pertemuan_kelas_id' => $pertemuan->id, 'siswa_id' => $siswaId, 'rombel_id' => $this->rombel->id, 'status' => 'bolos']);
    }
}
