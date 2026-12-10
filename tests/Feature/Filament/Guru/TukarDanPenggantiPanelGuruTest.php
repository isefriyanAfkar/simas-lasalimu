<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Filament\Guru\Pages\HariIni;
use App\Filament\Guru\Pages\IsiJurnal;
use App\Filament\Guru\Pages\MengajarDiLuarJadwal;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Tukar jam dan guru pengganti di panel guru, dengan jadwal contoh
 * JadwalMengajarContoh (Senin 7 Desember 2026), pukul 10.50: Hafida
 * mengajar X-B Matematika di jam ke-6 sebagai ganti jam ke-3 hari ini.
 */
class TukarDanPenggantiPanelGuruTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('id');
        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:50:00', 'Asia/Jakarta'));
        Filament::setCurrentPanel('guru');
    }

    public function test_hari_ini_menautkan_mengajar_di_luar_jadwal(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::test(HariIni::class)
            ->assertSeeText('Mengajar di luar jadwal')
            ->assertSeeHtml('href="'.MengajarDiLuarJadwal::getUrl().'"');
    }

    public function test_memilih_kelas_jam_dan_jam_asli_lalu_lanjut_ke_isi_jurnal(): void
    {
        $this->actingAs($this->hafida->user);
        $sasaran = 'r'.$this->xb->id.'-m'.$this->mtk->id;
        $asli = '2026-12-07|'.$this->blokContoh($this->hafida, 3)->kunci();

        Livewire::test(MengajarDiLuarJadwal::class)
            ->assertSeeText(['X-A · Matematika', 'X-B · Matematika', 'Jam ke-4 · 09.15–10.00', 'Jam ke-6 · 11.00–11.45'])
            ->assertDontSeeText('Jam ke-3 · 08.30–09.15')
            ->set('sasaran', $sasaran)
            ->assertSeeText('Senin, 7 Desember 2026 · Jam ke-3 · 08.30–09.15')
            ->set('jamMulaiKe', 6)
            ->set('jamSelesaiKe', 6)
            ->set('asli', $asli)
            ->call('lanjut')
            ->assertHasNoErrors()
            ->assertRedirect(IsiJurnal::getUrl(['tukar' => $sasaran, 'dari' => 6, 'sampai' => 6, 'asli' => $asli]));
    }

    /**
     * Calon jam asli dibaca sekali saat kelas dipilih (paling banyak 40
     * query untuk 13 tanggal); memilih jam sesudahnya tidak membaca ulang
     * roster (paling banyak 10 query).
     */
    public function test_memilih_kelas_dan_jam_dalam_batas_query(): void
    {
        $this->actingAs($this->hafida->user);
        $halaman = Livewire::test(MengajarDiLuarJadwal::class);

        $this->assertLessThanOrEqual(40, $this->hitungQuery(fn () => $halaman->set('sasaran', 'r'.$this->xb->id.'-m'.$this->mtk->id)));
        $halaman->assertSeeText('Senin, 7 Desember 2026 · Jam ke-3 · 08.30–09.15');

        foreach (['jamMulaiKe' => 6, 'jamSelesaiKe' => 6] as $isian => $nilai) {
            $this->assertLessThanOrEqual(10, $this->hitungQuery(fn () => $halaman->set($isian, $nilai)));
        }

        $halaman->assertSeeText(['Senin, 7 Desember 2026 · Jam ke-3 · 08.30–09.15', 'Jam ke-6 · 11.00–11.45']);
    }

    public function test_pilihan_yang_tidak_ada_di_daftar_ditolak_sebelum_lanjut(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::test(MengajarDiLuarJadwal::class)
            ->set('sasaran', 'k'.$this->pjok->id)
            ->set('jamMulaiKe', 3)
            ->set('jamSelesaiKe', 3)
            ->call('lanjut')
            ->assertHasErrors(['sasaran', 'jamMulaiKe', 'asli'])
            ->assertNoRedirect();
    }

    public function test_isi_jurnal_mode_tukar_menyimpan_jurnal_di_luar_jadwal(): void
    {
        $this->actingAs($this->hafida->user);
        $sasaran = 'r'.$this->xb->id.'-m'.$this->mtk->id;
        $asli = '2026-12-07|'.$this->blokContoh($this->hafida, 3)->kunci();

        Livewire::withQueryParams(['tukar' => $sasaran, 'dari' => 6, 'sampai' => 6, 'asli' => $asli])
            ->test(IsiJurnal::class)
            ->assertSeeText(['Mengajar di luar jadwal', 'X-B · Matematika', 'Jam ke-6 · 11.00–11.45', 'Ganti Senin, 7 Desember 2026 · Jam ke-3', 'Eka'])
            ->assertSeeHtml('data-draf="jurnal-draf:'.$this->hafida->user->id.':2026-12-07:tukar:'.$sasaran.':6-6:'.$asli.'"')
            ->assertDontSeeText('Tidak terlaksana')
            ->set('materi', 'Persamaan kuadrat')
            ->upload('foto', [$this->fotoContoh()])
            ->call('simpan')
            ->assertHasNoErrors()
            ->assertNotified('Jurnal tersimpan.')
            ->assertRedirect(HariIni::getUrl());

        $jurnal = PertemuanKelas::query()->where('jenis', 'tukar')->sole();
        $asli = PertemuanKelas::query()->where('status', 'ditukar')->sole();
        $this->assertSame([6, 3, $jurnal->id], [$jurnal->jam_mulai_ke, $asli->jam_mulai_ke, $asli->ditukar_ke_id]);

        Livewire::test(HariIni::class)
            ->assertSeeText('Ditukar ke Senin, 7 Desember 2026 jam ke-6')
            ->assertSeeText('Di luar jadwal');
    }

    public function test_mode_tukar_yang_dikirim_sesudah_tanggal_berganti_ditolak(): void
    {
        $this->actingAs($this->hafida->user);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 23:58:00', 'Asia/Jakarta'));
        $halaman = Livewire::withQueryParams(['tukar' => 'r'.$this->xb->id.'-m'.$this->mtk->id, 'dari' => 6, 'sampai' => 6, 'asli' => '2026-12-07|'.$this->blokContoh($this->hafida, 3)->kunci()])
            ->test(IsiJurnal::class)
            ->set('materi', 'Persamaan kuadrat')
            ->upload('foto', [$this->fotoContoh()]);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 11:00:00', 'Asia/Jakarta'));

        $halaman->call('simpan')
            ->assertHasErrors(['tanggal' => 'Hari sudah berganti sejak halaman ini dibuka. Muat ulang halaman, lalu pilih jamnya lagi.'])
            ->assertSeeText('Hari sudah berganti sejak halaman ini dibuka.');

        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_galat_service_tukar_tampil_di_halaman(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::withQueryParams(['tukar' => 'r'.$this->xb->id.'-m'.$this->mtk->id, 'dari' => 6, 'sampai' => 6, 'asli' => '2026-12-08|r'.$this->xb->id.'-m'.$this->mtk->id.'-j9'])
            ->test(IsiJurnal::class)
            ->set('materi', 'Persamaan kuadrat')
            ->upload('foto', [$this->fotoContoh()])
            ->call('simpan')
            ->assertHasErrors(['asli_blok' => 'Pilih jam asli dari kelas dan mapel yang sama.'])
            ->assertSeeText('Pilih jam asli dari kelas dan mapel yang sama.');

        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_hari_ini_menyebut_pengganti_dan_guru_asal_tidak_mendapat_tombol(): void
    {
        $piket = User::factory()->create();
        $piket->assignRole(Peran::PetugasPresensi->value);
        app(JurnalMengajarService::class)->tunjukPengganti($piket, [
            'tanggal' => '2026-12-07',
            'ptk_asal_id' => $this->hafida->id,
            'blok' => $this->blokContoh($this->hafida, 3)->kunci(),
            'ptk_pengganti_id' => $this->sari->id,
            'alasan' => 'sakit',
        ]);
        $this->assertSame(1, PenggantianGuru::query()->count());

        $this->actingAs($this->hafida->user);
        Livewire::test(HariIni::class)
            ->assertSeeText('Digantikan oleh Sari')
            ->assertDontSeeHtml('href="'.IsiJurnal::getUrl(['blok' => $this->blokContoh($this->hafida, 3)->kunci()]).'"');

        $this->actingAs($this->sari->user);
        Livewire::test(HariIni::class)
            ->assertSeeText('Menggantikan Hafida')
            ->assertSeeHtml('href="'.IsiJurnal::getUrl(['blok' => $this->blokContoh($this->hafida, 3)->kunci()]).'"');
    }

    /**
     * Jumlah query database selama $aksi berjalan.
     */
    private function hitungQuery(Closure $aksi): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $aksi();
        $jumlah = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $jumlah;
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
