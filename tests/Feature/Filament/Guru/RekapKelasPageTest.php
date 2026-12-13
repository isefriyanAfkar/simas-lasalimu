<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Filament\Guru\Pages\RekapKelas;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Halaman Rekap di panel guru (/guru/rekap), dengan jadwal contoh
 * JadwalMengajarContoh: Hafida wali X-A, Darto kepala sekolah, Sari guru BK
 * X-B, Rudi guru biasa. Senin 7 Desember 2026 sudah ditutup: Budi alpa di
 * Matematika jam ke-1–2, Citra sakit.
 */
class RekapKelasPageTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private Ptk $rudi;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('id');
        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        Filament::setCurrentPanel('guru');
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => 'bk']);
        app(WaliKelasService::class)->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = $this->darto->id;
        $sekolah->save();
        $presensi = app(PengaturanPresensi::class);
        $presensi->jurnal_mulai_berlaku = '2026-12-07';
        $presensi->save();
        $this->rudi = $this->guruContoh('Rudi');

        $this->travelTo(CarbonImmutable::parse('2026-12-07 11:30:00', 'Asia/Jakarta'));
        $blok = $this->blokContoh($this->hafida, 1);
        app(JurnalMengajarService::class)->isi($this->hafida->user, [
            'tanggal' => $blok->tanggal,
            'blok' => $blok->kunci(),
            'versi' => null,
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => [$this->budi->id => 'tidak_hadir', $this->citra->id => 'sakit'],
        ], $this->fotoContoh());
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:10:00', 'Asia/Jakarta'));
        app(PenutupanJurnalService::class)->jalankan();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
    }

    public function test_guru_biasa_ditolak_dan_menu_rekap_tidak_tampil(): void
    {
        $this->actingAs($this->rudi->user)->get('/guru/rekap')->assertForbidden();
        $this->assertFalse(RekapKelas::shouldRegisterNavigation());

        $this->actingAs($this->hafida->user)->get('/guru/rekap')->assertOk()->assertSeeText('Rekap kehadiran kelas');
        $this->assertTrue(RekapKelas::shouldRegisterNavigation());
        $this->assertSame('Rekap', RekapKelas::getNavigationLabel());
    }

    public function test_wali_kelas_melihat_rombelnya_lengkap_dan_kehadiran_gerbang_semester(): void
    {
        PresensiHarian::factory()->create(['siswa_id' => $this->citra->id, 'tanggal' => '2026-11-02', 'status' => StatusPresensi::Sakit, 'rombel_id' => $this->xa->id]);
        $this->actingAs($this->hafida->user);

        Livewire::test(RekapKelas::class)
            ->assertSet('rombel', $this->xa->id)
            ->assertSet('dari', '2026-12-01')
            ->assertSet('sampai', '2026-12-08')
            ->assertViewHas('pilihanRombel', [$this->xa->id => 'X-A'])
            ->assertViewHas('kolom', ['hadir' => 'Hadir', 'sakit' => 'Sakit', 'izin' => 'Izin', 'dispensasi' => 'Dispensasi', 'tidak_hadir' => 'Tidak hadir', 'alpa' => 'Alpa', 'bolos' => 'Bolos', 'skorsing' => 'Skorsing'])
            ->assertSeeText('Budi')
            ->assertSeeText('Pertemuan')
            ->assertViewHas('pertemuan', fn (?array $baris): bool => $baris !== null && array_column($baris, 'jam') === ['Jam ke-1–2', 'Jam ke-4'])
            ->assertSeeText('Kehadiran harian (gerbang) semester ini')
            ->assertSeeHtml('<th class="angka">Bolos</th><th class="angka">Skorsing</th></tr></thead>')
            ->assertViewHas('gerbang', fn (?array $gerbang): bool => $gerbang !== null && $gerbang[0]['siswa_id'] === $this->citra->id && $gerbang[0]['sakit'] === 1)
            ->assertDontSeeText('Semua rombel')
            ->assertDontSeeText('Jam tidak terisi per guru');
    }

    public function test_rombel_lain_lewat_alamat_ditolak(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::withQueryParams(['rombel' => $this->xb->id])->test(RekapKelas::class)->assertForbidden();
    }

    public function test_guru_bk_hanya_melihat_alpa_dan_bolos(): void
    {
        $this->actingAs($this->sari->user);

        Livewire::test(RekapKelas::class)
            ->assertViewHas('pilihanRombel', [$this->xa->id => 'X-A', $this->xb->id => 'X-B'])
            ->assertViewHas('kolom', ['alpa' => 'Alpa', 'bolos' => 'Bolos'])
            ->assertViewHas('pertemuan', null)
            ->assertSeeText('Alpa dan bolos')
            ->assertSeeText('Budi')
            ->assertDontSeeText('Citra')
            ->assertSeeText('Semua rombel')
            ->assertDontSeeText('Jam tidak terisi per guru')
            ->assertDontSeeText('Kehadiran harian (gerbang) semester ini');
    }

    public function test_kepala_sekolah_melihat_jam_tidak_terisi_per_guru(): void
    {
        $this->actingAs($this->darto->user);

        Livewire::test(RekapKelas::class)
            ->assertSeeText('Semua rombel')
            ->assertSeeText('Jam tidak terisi per guru')
            ->assertViewHas('jamTidakTerisi', fn (?array $baris): bool => $baris !== null && array_column($baris, 'nama') === ['Darto', 'Hafida', 'Sari'])
            ->assertDontSeeText('Kehadiran harian (gerbang) semester ini');
    }

    public function test_daftar_rinci_dibatasi_62_hari_dan_ringkasan_satu_semester(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::test(RekapKelas::class)
            ->set('isianDari', '2026-07-13')
            ->call('terapkan')
            ->assertSeeText('Daftar rinci paling panjang 62 hari. Persempit rentang tanggalnya.')
            ->assertViewHas('pertemuan', null)
            ->assertViewHas('perSiswa', fn (?array $baris): bool => $baris !== null && count($baris) === 3)
            ->set('isianSampai', '2027-01-20')
            ->call('terapkan')
            ->assertSeeText('Ringkasan paling panjang 186 hari (satu semester). Persempit rentang tanggalnya.')
            ->assertViewHas('perSiswa', null);
    }

    public function test_tanggal_baru_berlaku_sesudah_tombol_terapkan(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::test(RekapKelas::class)
            ->assertSet('isianDari', '2026-12-01')
            ->assertSet('isianSampai', '2026-12-08')
            ->assertSeeHtml('wire:click="terapkan"')
            ->assertDontSeeHtml('wire:model.live="dari"')
            ->set('isianDari', '2026-12-08')
            ->set('isianSampai', '2026-12-08')
            ->assertSet('dari', '2026-12-01')
            ->assertViewHas('pertemuan', fn (?array $baris): bool => $baris !== null && count($baris) === 2)
            ->call('terapkan')
            ->assertSet('dari', '2026-12-08')
            ->assertSet('sampai', '2026-12-08')
            ->assertViewHas('pertemuan', []);
    }

    public function test_halaman_tidak_dibuatkan_izin_shield(): void
    {
        $this->assertContains(RekapKelas::class, config('filament-shield.pages.exclude'));
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
