<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Attendance\Services\PesertaPertemuan;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Test pengaman: siswa yang diskors tidak pernah tampil Hadir di kehadiran
 * kelas, apa pun jalur gerbangnya (Koreksi presensi atau scan kios) dan
 * apa pun urutannya terhadap pembuatan jurnal dan penutupan hari. Skorsing
 * mendahului status gerbang di kehadiran kelas. Jadwal contoh
 * JadwalMengajarContoh (Senin 7 Desember 2026, pukul 07.10); Andi diskors
 * 7 sampai 8 Desember 2026. Perilaku gerbang kios (tap tetap tercatat Hadir
 * di gerbang) tidak diubah dan ditegaskan di sini.
 */
class SkorsingGerbangKeKelasTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->jurnal_mulai_berlaku = '2026-12-07';
        $pengaturan->save();

        foreach ([$this->budi, $this->citra, $this->eka] as $siswa) {
            PresensiHarian::factory()->create(['siswa_id' => $siswa->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '06:50:00']);
        }

        SkorsingSiswa::factory()->create(['siswa_id' => $this->andi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-08']);
    }

    public function test_koreksi_menjadi_hadir_sebelum_jurnal_dibuat_tidak_menampilkan_hadir_di_kelas(): void
    {
        $this->koreksiAndiMenjadiHadir();

        $this->assertSame('skorsing', $this->barisPeserta()[0][1]);

        $this->isi($this->hafida);

        $this->assertSame('Andi skorsing skorsing', $this->kehadiranKelas()[0]);
    }

    public function test_koreksi_menjadi_hadir_sesudah_jurnal_dibuat_tidak_mengubah_baris_skorsing(): void
    {
        $this->isi($this->hafida);
        $this->assertSame('Andi skorsing skorsing', $this->kehadiranKelas()[0]);

        $this->koreksiAndiMenjadiHadir();

        $this->assertSame('Andi skorsing skorsing', $this->kehadiranKelas()[0]);
        $this->assertSame('skorsing', $this->barisPeserta()[0][1]);

        $this->isi($this->hafida, [$this->andi->id => 'hadir']);

        $this->assertSame('Andi skorsing skorsing', $this->kehadiranKelas()[0]);
    }

    public function test_koreksi_menjadi_hadir_sesudah_penutupan_hari_tidak_mengubah_baris_skorsing(): void
    {
        $this->isi($this->hafida);
        $this->tutup('2026-12-08 00:10:00');
        $this->assertSame('Andi skorsing skorsing', $this->kehadiranKelas()[0]);

        $this->koreksiAndiMenjadiHadir('2026-12-08 09:00:00');

        $this->assertSame(['Andi skorsing skorsing', 'Budi hadir guru', 'Citra hadir guru'], $this->kehadiranKelas());
    }

    public function test_scan_kios_hadir_di_gerbang_tetapi_kelas_tetap_skorsing_sebelum_jurnal(): void
    {
        $this->scanKiosAndi();

        $this->assertSame(StatusPresensi::Hadir, PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole()->status);
        $this->assertSame('skorsing', $this->barisPeserta()[0][1]);

        $this->isi($this->hafida);

        $this->assertSame('Andi skorsing skorsing', $this->kehadiranKelas()[0]);
    }

    public function test_scan_kios_sesudah_jurnal_dan_sesudah_penutupan_tidak_mengubah_baris_skorsing(): void
    {
        $this->isi($this->hafida);
        $this->scanKiosAndi();
        $this->assertSame('Andi skorsing skorsing', $this->kehadiranKelas()[0]);

        $this->tutup('2026-12-08 00:10:00');

        $this->assertSame('Andi skorsing skorsing', $this->kehadiranKelas()[0]);
    }

    private function koreksiAndiMenjadiHadir(?string $waktu = null): void
    {
        PresensiHarian::query()->where('siswa_id', $this->andi->id)->delete();
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);

        if ($waktu !== null) {
            $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
        }

        $hasil = app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'hadir', 'jam_masuk' => '06:50', 'alasan' => 'Kartu belum terbaca saat masuk.']);

        $this->assertSame(StatusPresensi::Hadir, $hasil->status);
    }

    private function scanKiosAndi(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $this->andi->id]);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 07:00:00', 'Asia/Jakarta'));

        $hasil = app(PresensiGerbangService::class)->pindai($perangkat, '0012345678');

        $this->assertTrue($hasil->diterima);
    }

    /**
     * @return list<array{string, string, string|null, string|null}>
     */
    private function barisPeserta(): array
    {
        return array_map(fn (PesertaPertemuan $peserta): array => [
            $peserta->siswa->user->name, $peserta->status->value, $peserta->penanda?->value, $peserta->penanda?->keterangan(),
        ], app(PertemuanGuru::class)->peserta($this->blokContoh($this->hafida, 1)));
    }

    /**
     * @param  array<int, string>  $kehadiran
     */
    private function isi(Ptk $guru, array $kehadiran = []): PertemuanKelas
    {
        $blok = $this->blokContoh($guru, 1);

        return app(JurnalMengajarService::class)->isi($guru->user, [
            'tanggal' => $blok->tanggal,
            'blok' => $blok->kunci(),
            'versi' => $blok->jurnal?->updated_at?->format('Y-m-d H:i:s'),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => $kehadiran,
        ], $this->fotoContoh());
    }

    /**
     * "Nama status asal" setiap kehadiran di jurnal jam ke-1, urut nama.
     *
     * @return list<string>
     */
    private function kehadiranKelas(): array
    {
        return KehadiranKelas::query()->with('siswa.user')
            ->whereIn('pertemuan_kelas_id', PertemuanKelas::query()->where('jam_mulai_ke', 1)->select('id'))
            ->get()
            ->map(fn (KehadiranKelas $baris): string => $baris->siswa->user->name.' '.$baris->status->value.' '.($baris->asal_status->value ?? '-'))
            ->sort()->values()->all();
    }

    private function tutup(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));

        app(PenutupanJurnalService::class)->jalankan();
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
