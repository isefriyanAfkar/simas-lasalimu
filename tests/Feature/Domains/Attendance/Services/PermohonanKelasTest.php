<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\AturanPoinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Permohonan izin dan sakit terhadap kehadiran kelas dan poin otomatis.
 * Jadwal contoh JadwalMengajarContoh: Senin 7 Desember 2026, jam sekolah
 * 07.10; Andi, Budi, dan Citra di X-A, jam ke-1 diajar Hafida dan Darto.
 */
class PermohonanKelasTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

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

        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
    }

    public function test_guru_menandai_tidak_hadir_lalu_izin_dicatat_siang_tidak_menghasilkan_poin_alpa_maupun_bolos(): void
    {
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);

        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));
        app(PermohonanPresensiService::class)->catat($this->sari->user, [
            'siswa_id' => $this->andi->id, 'jenis' => 'izin', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'alasan' => 'Acara keluarga',
        ]);

        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['izin'], $this->statusKelas($this->andi));
        $this->assertSame([], $this->poinAktif($this->andi));
    }

    /**
     * @param  array<int, string>  $kehadiran
     */
    private function isi(Ptk $guru, array $kehadiran = [], string $tanggal = '2026-12-07', int $jamKe = 1): PertemuanKelas
    {
        $blok = $this->blokPada($guru, $jamKe, $tanggal);

        return app(JurnalMengajarService::class)->isi($guru->user, [
            'tanggal' => $tanggal,
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => $kehadiran,
        ], $this->fotoContoh());
    }

    private function blokPada(Ptk $guru, int $jamKe, string $tanggal): BlokPertemuan
    {
        foreach (app(PertemuanGuru::class)->pada($guru, $tanggal)->blok as $blok) {
            if ($blok->jamMulaiKe === $jamKe) {
                return $blok;
            }
        }

        $this->fail("Tidak ada blok jam ke-{$jamKe} pada {$tanggal}.");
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
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
        app(PenutupanPresensiService::class)->jalankan();
    }

    private function tutupJurnal(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
        app(PenutupanJurnalService::class)->jalankan();
    }

    /**
     * Status kehadiran kelas siswa, urut baris.
     *
     * @return list<string>
     */
    private function statusKelas(Siswa $siswa): array
    {
        return KehadiranKelas::query()->where('siswa_id', $siswa->id)->orderBy('id')->get()
            ->map(fn (KehadiranKelas $baris): string => $baris->status->value)->all();
    }

    /**
     * Pemicu catatan poin aktif siswa itu.
     *
     * @return list<string>
     */
    private function poinAktif(Siswa $siswa): array
    {
        return CatatanPoin::query()->where('siswa_id', $siswa->id)->whereNull('dibatalkan_pada')->orderBy('id')->get()
            ->map(fn (CatatanPoin $catatan): string => (string) $catatan->pemicu?->value)->all();
    }
}
