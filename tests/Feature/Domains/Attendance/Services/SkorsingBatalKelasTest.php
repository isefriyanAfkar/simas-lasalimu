<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Database\Seeders\AturanPoinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\Feature\Domains\Attendance\TapKios;
use Tests\TestCase;

/**
 * Kehadiran kelas sesudah skorsing dibatalkan, dengan poin otomatis berlaku.
 * Jadwal contoh JadwalMengajarContoh: Senin 7 Desember 2026, jam sekolah
 * 07.10; X-A jam ke-1 sampai ke-2 (07.00–08.30) diajar Hafida dan Darto,
 * jam ke-4 (09.15–10.00) diajar Darto. Andi yang diskors hari itu.
 */
class SkorsingBatalKelasTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;
    use TapKios;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $this->seed(AturanPoinSeeder::class);

        foreach (['mulai_berlaku', 'jurnal_mulai_berlaku', 'poin_mulai_berlaku'] as $kolom) {
            $pengaturan = app(PengaturanPresensi::class);
            $pengaturan->{$kolom} = '2026-12-07';
            $pengaturan->save();
        }
    }

    public function test_skorsing_dibatalkan_lalu_siswa_tap_tidak_menghasilkan_bolos(): void
    {
        $skorsing = $this->skors();
        $this->isi($this->hafida);
        $this->batalSkorsing($skorsing);

        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['hadir'], $this->statusKelas());
        $this->assertSame(['terlambat'], $this->poinAktif());
    }

    public function test_siswa_tap_lalu_skorsing_dibatalkan_tidak_menghasilkan_bolos(): void
    {
        $skorsing = $this->skors();
        $this->isi($this->hafida);
        $this->tapKios($this->andi, '2026-12-07 07:20:00');

        $this->batalSkorsing($skorsing);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['hadir'], $this->statusKelas());
        $this->assertSame(['terlambat'], $this->poinAktif());
    }

    public function test_tap_sesudah_blok_berakhir_tetap_hadir_seperti_tap_sebelum_skorsing_dibatalkan(): void
    {
        $skorsing = $this->skors();
        $this->isi($this->hafida);
        $this->pukul('2026-12-07 08:45:00');
        $this->batalSkorsing($skorsing);

        $this->tapKios($this->andi, '2026-12-07 08:50:00');

        $this->assertSame(['hadir'], $this->statusKelas());
    }

    public function test_skorsing_dibatalkan_sesudah_hari_ditutup_lalu_gerbang_dikoreksi_hadir_tidak_menghasilkan_bolos(): void
    {
        $this->tutupHariSelamaSkorsingLaluBatalkan();
        $this->assertSame(['alpa'], $this->statusKelas());
        $this->assertSame(['alpa'], $this->poinAktif());

        $this->koreksiGerbangHadir();

        $this->assertSame(['hadir'], $this->statusKelas());
        $this->assertSame([], $this->poinAktif());
    }

    public function test_menyimpan_ulang_jurnal_sesudah_skorsing_dibatalkan_tidak_membuka_jalan_bolos(): void
    {
        $this->tutupHariSelamaSkorsingLaluBatalkan();

        // Form guru menampilkan alpa sebagai tidak hadir dan mengirimnya kembali apa adanya.
        app(JurnalMengajarService::class)->bukaKunci($this->operator, PertemuanKelas::query()->where('jam_mulai_ke', 1)->sole(), ['alasan' => 'Melengkapi materi']);
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        $this->assertSame(['alpa'], $this->statusKelas());
        $this->koreksiGerbangHadir();

        $this->assertSame(['hadir'], $this->statusKelas());
        $this->assertNotContains('bolos', $this->poinAktif());
    }

    public function test_tanpa_tap_menjadi_alpa_lalu_koreksi_sesudah_penutupan_tidak_menjadi_bolos(): void
    {
        $skorsing = $this->skors();
        $this->isi($this->hafida);
        $this->batalSkorsing($skorsing);
        $this->assertSame(['tidak_hadir'], $this->statusKelas());
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->assertSame(['alpa'], $this->statusKelas());

        $this->pukul('2026-12-08 09:00:00');
        $this->koreksiGerbangHadir();

        $this->assertSame(['hadir'], $this->statusKelas());
        $this->assertNotContains('bolos', $this->poinAktif());
    }

    public function test_tidak_hadir_dari_guru_sesudah_skorsing_dibatalkan_tetap_bolos(): void
    {
        $skorsing = $this->skors();
        $this->isi($this->hafida);
        $this->pukul('2026-12-07 08:45:00');
        $this->batalSkorsing($skorsing);
        $this->tapKios($this->andi, '2026-12-07 08:50:00');

        $this->pukul('2026-12-07 09:20:00');
        $this->isi($this->darto, [$this->andi->id => 'tidak_hadir'], jamKe: 4);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['bolos'], $this->statusKelas(jamKe: 4));
        $this->assertContains('bolos', $this->poinAktif());
    }

    public function test_tidak_hadir_dari_guru_sebelum_skorsing_kembali_sesudah_skorsing_dibatalkan(): void
    {
        $this->tapKios($this->andi, '2026-12-07 07:05:00');
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        $skorsing = $this->skors();
        // Guru lain menyimpan ulang jurnal selama skorsing: pengamatan tadi tidak boleh hilang.
        $this->isi($this->darto);
        $this->assertSame(['skorsing'], $this->statusKelas());

        $this->batalSkorsing($skorsing);
        $this->assertSame(['tidak_hadir'], $this->statusKelas());
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['bolos'], $this->statusKelas());
        $this->assertContains('bolos', $this->poinAktif());
    }

    public function test_bolos_sebelum_skorsing_kembali_sesudah_skorsing_dibatalkan_pada_hari_tertutup(): void
    {
        $this->tapKios($this->andi, '2026-12-07 07:05:00');
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->assertSame(['bolos'], $this->statusKelas());

        $this->pukul('2026-12-08 09:00:00');
        $skorsing = $this->skors();
        $this->assertSame(['skorsing'], $this->statusKelas());
        $this->assertNotContains('bolos', $this->poinAktif());
        $this->batalSkorsing($skorsing);

        $this->assertSame(['bolos'], $this->statusKelas());
        $this->assertContains('bolos', $this->poinAktif());
    }

    /**
     * Skorsing hari itu, jurnal diisi, gerbang dan jurnal ditutup, lalu
     * skorsing dibatalkan besok paginya.
     */
    private function tutupHariSelamaSkorsingLaluBatalkan(): void
    {
        $skorsing = $this->skors();
        $this->isi($this->hafida);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->pukul('2026-12-08 09:00:00');
        $this->batalSkorsing($skorsing);
    }

    /**
     * Skorsing Andi pada 7 Desember, dicatat Sari sebagai guru BK.
     */
    private function skors(): SkorsingSiswa
    {
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => LayananMapel::Bk->value]);

        return app(SkorsingService::class)->catat($this->sari->user, [
            'siswa_id' => $this->andi->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07',
        ]);
    }

    private function batalSkorsing(SkorsingSiswa $skorsing): void
    {
        app(SkorsingService::class)->batal($this->sari->user, $skorsing, 'Salah catat');
    }

    private function koreksiGerbangHadir(): void
    {
        $rekap = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();

        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Lupa tap']);
    }

    private function pukul(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
    }

    /**
     * Mengisi atau menyimpan ulang jurnal blok tanggal 7 Desember.
     *
     * @param  array<int, string>  $kehadiran
     */
    private function isi(Ptk $guru, array $kehadiran = [], int $jamKe = 1): PertemuanKelas
    {
        $blok = $this->blokPada($guru, $jamKe);

        return app(JurnalMengajarService::class)->isi($guru->user, [
            'tanggal' => '2026-12-07',
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => $kehadiran,
        ], $this->fotoContoh());
    }

    private function blokPada(Ptk $guru, int $jamKe): BlokPertemuan
    {
        foreach (app(PertemuanGuru::class)->pada($guru, '2026-12-07')->blok as $blok) {
            if ($blok->jamMulaiKe === $jamKe) {
                return $blok;
            }
        }

        $this->fail("Tidak ada blok jam ke-{$jamKe}.");
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }

    private function tutupGerbang(string $waktu): void
    {
        $this->pukul($waktu);
        app(PenutupanPresensiService::class)->jalankan();
    }

    private function tutupJurnal(string $waktu): void
    {
        $this->pukul($waktu);
        app(PenutupanJurnalService::class)->jalankan();
    }

    /**
     * Status kehadiran kelas Andi di jurnal yang mulai jam ke-$jamKe.
     *
     * @return list<string>
     */
    private function statusKelas(int $jamKe = 1): array
    {
        return KehadiranKelas::query()
            ->where('siswa_id', $this->andi->id)
            ->whereIn('pertemuan_kelas_id', PertemuanKelas::query()->where('jam_mulai_ke', $jamKe)->where('status', 'terlaksana')->select('id'))
            ->get()
            ->map(fn (KehadiranKelas $baris): string => $baris->status->value)->all();
    }

    /**
     * Pemicu catatan poin aktif Andi.
     *
     * @return list<string>
     */
    private function poinAktif(): array
    {
        return CatatanPoin::query()->where('siswa_id', $this->andi->id)->whereNull('dibatalkan_pada')->orderBy('id')->get()
            ->map(fn (CatatanPoin $catatan): string => (string) $catatan->pemicu?->value)->all();
    }
}
