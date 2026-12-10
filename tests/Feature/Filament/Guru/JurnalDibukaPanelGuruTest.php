<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PenutupanJurnal;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Filament\Guru\Pages\HariIni;
use App\Filament\Guru\Pages\IsiJurnal;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Jurnal yang dibuka operator di panel guru, dengan jadwal contoh
 * JadwalMengajarContoh. Sekarang Selasa 8 Desember 2026 pukul 09.00; jam
 * ke-3 X-B Senin (Hafida) tidak terisi dan kuncinya dibuka sampai Rabu
 * pukul 09.00.
 */
class JurnalDibukaPanelGuruTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private PertemuanKelas $dibuka;

    private string $kunci;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('id');
        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $this->kunci = $this->blokContoh($this->hafida, 3)->kunci();
        $this->dibuka = PertemuanKelas::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tanggal' => '2026-12-07',
            'jam_mulai_ke' => 3,
            'jam_selesai_ke' => 3,
            'mulai' => '08:30:00',
            'selesai' => '09:15:00',
            'rombel_id' => $this->xb->id,
            'mata_pelajaran_id' => $this->mtk->id,
            'status' => 'tidak_terisi',
            'materi' => null,
            'ptk_id' => $this->hafida->id,
            'penugasan_mengajar_id' => PenugasanMengajar::query()->where('ptk_id', $this->hafida->id)->where('rombel_id', $this->xb->id)->value('id'),
            'dibuka_sampai' => '2026-12-09 09:00:00',
        ]);
        PenutupanJurnal::query()->create(['tanggal' => '2026-12-07', 'ada_pelajaran' => true, 'jumlah_tidak_terisi' => 1, 'ditutup_pada' => '2026-12-08 00:10:00']);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        Filament::setCurrentPanel('guru');
    }

    public function test_hari_ini_menampilkan_jurnal_yang_dibuka_dengan_batas_dan_tautannya(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::test(HariIni::class)
            ->assertSeeTextInOrder(['Jurnal yang dibuka', 'Senin, 7 Desember 2026 · Jam ke-3 · 08.30–09.15', 'X-B · Matematika', 'Bisa diubah sampai Rabu, 9 Desember 2026 pukul 09.00'])
            ->assertSeeHtml('href="'.e(IsiJurnal::getUrl(['blok' => $this->kunci, 'pada' => '2026-12-07'])).'"');

        $this->actingAs($this->sari->user);
        Livewire::test(HariIni::class)->assertDontSeeText('Jurnal yang dibuka');
    }

    public function test_guru_mengisi_jurnal_tanggal_yang_dibuka_lewat_alamat(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::withQueryParams(['blok' => $this->kunci, 'pada' => '2026-12-07'])
            ->test(IsiJurnal::class)
            ->assertSet('tanggal', '2026-12-07')
            ->assertSet('status', 'terlaksana')
            ->assertSee('X-B · Matematika')
            ->set('materi', 'Persamaan kuadrat')
            ->upload('foto', [$this->fotoContoh()])
            ->call('simpan')
            ->assertHasNoErrors()
            ->assertNotified('Jurnal tersimpan.');

        $this->assertSame(['terlaksana', 'Persamaan kuadrat'], [$this->dibuka->refresh()->status->value, $this->dibuka->materi]);
    }

    public function test_alpa_dan_bolos_tampil_sebagai_tidak_hadir_bagi_guru(): void
    {
        $this->dibuka->update(['status' => 'terlaksana', 'materi' => 'Persamaan kuadrat']);
        KehadiranKelas::query()->create(['pertemuan_kelas_id' => $this->dibuka->id, 'siswa_id' => $this->eka->id, 'rombel_id' => $this->xb->id, 'status' => 'bolos']);
        $this->actingAs($this->hafida->user);

        Livewire::withQueryParams(['blok' => $this->kunci, 'pada' => '2026-12-07'])
            ->test(IsiJurnal::class)
            ->assertSet('kehadiran.'.$this->eka->id, 'tidak_hadir');
    }

    /**
     * Jurnal "tidak terlaksana: pulang lebih awal" buatan penutupan yang
     * dibuka kuncinya: alasan sistem tampil sebagai teks dengan petunjuk,
     * pilihan alasan kosong (alasan sistem tidak bisa dipilih guru), dan guru
     * menyimpannya dengan alasan lain.
     */
    public function test_alasan_pulang_lebih_awal_tampil_sebagai_teks_dan_diganti_guru(): void
    {
        $this->dibuka->update(['status' => 'tidak_terlaksana', 'alasan' => 'pulang_lebih_awal']);
        $this->actingAs($this->hafida->user);

        Livewire::withQueryParams(['blok' => $this->kunci, 'pada' => '2026-12-07'])
            ->test(IsiJurnal::class)
            ->assertSet('status', 'tidak_terlaksana')
            ->assertSet('alasan', null)
            ->assertSeeText('Ditandai sistem: Pulang lebih awal. Pilih alasan lain atau isi sebagai terlaksana.')
            ->set('alasan', 'rapat')
            ->call('simpan')
            ->assertHasNoErrors()
            ->assertNotified('Jurnal tersimpan.');

        $this->assertSame(['tidak_terlaksana', 'rapat'], [$this->dibuka->refresh()->status->value, $this->dibuka->alasan->value]);
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
