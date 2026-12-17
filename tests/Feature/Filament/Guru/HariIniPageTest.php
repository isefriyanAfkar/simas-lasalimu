<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Filament\Guru\Pages\HariIni;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Halaman Hari ini di panel guru: tanggal sekolah hari ini, nama guru, blok
 * yang sedang berlangsung (atau berikutnya) di kartu "Sekarang", dan blok
 * lain hari itu. Senin 7 Desember 2026, pukul 08.40 (jam ke-3, kosong):
 * Hafida mengajar X-A Matematika jam ke-1–2 (07.00–08.30) dan jam ke-4–5
 * (09.15–10.45).
 */
class HariIniPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $hafida;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('id');
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:40:00', 'Asia/Jakarta'));
        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('guru');
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['gelar_belakang' => 'S.Pd.']);
        $penugasan = PenugasanMengajar::factory()->create([
            'semester_id' => $ganjil->id,
            'tahun_ajaran_id' => $tahunAjaran->id,
            'rombel_id' => $xa->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika'])->id,
            'ptk_id' => $this->hafida->id,
            'jp' => 4,
        ]);
        $reguler = app(PolaJamService::class)->buat($operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'pelajaran', 'mulai' => '08:30', 'selesai' => '09:15'],
            ['jenis' => 'pelajaran', 'mulai' => '09:15', 'selesai' => '10:00'],
            ['jenis' => 'pelajaran', 'mulai' => '10:00', 'selesai' => '10:45'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }

        $versi = VersiRoster::factory()->terbit('2026-12-07')->create(['semester_id' => $ganjil->id]);

        foreach ([1, 2, 4, 5] as $jamKe) {
            EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::Senin, 'jam_ke' => $jamKe, 'penugasan_mengajar_id' => $penugasan->id, 'kelompok_mapel_pilihan_id' => null]);
        }
    }

    public function test_hari_ini_menyebut_tanggal_guru_blok_sekarang_dan_blok_lain(): void
    {
        $this->actingAs($this->hafida->user);

        Livewire::test(HariIni::class)
            ->assertSeeText('Senin, 7 Desember 2026')
            ->assertSeeText('Hafida, S.Pd.')
            ->assertSeeTextInOrder(['Berikutnya', 'Jam ke-4–5 · 09.15–10.45', 'X-A · Matematika', 'Jam lain hari ini', 'Jam ke-1–2 · 07.00–08.30', 'X-A · Matematika'])
            ->assertDontSeeText('Tidak ada jam mengajar hari ini.');
    }

    public function test_kartu_utama_berjudul_berikutnya_bila_blok_belum_mulai(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $this->actingAs($this->hafida->user);

        Livewire::test(HariIni::class)
            ->assertSeeHtml('<div class="judul-kartu">Berikutnya</div>')
            ->assertDontSeeHtml('<div class="judul-kartu">Sekarang</div>')
            ->assertSeeText('Mulai pukul 07.00');
    }

    public function test_kartu_utama_berjudul_sekarang_bila_blok_sedang_berlangsung(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:30:00', 'Asia/Jakarta'));
        $this->actingAs($this->hafida->user);

        Livewire::test(HariIni::class)
            ->assertSeeHtml('<div class="judul-kartu">Sekarang</div>')
            ->assertDontSeeHtml('<div class="judul-kartu">Berikutnya</div>')
            ->assertSeeText('Sedang berlangsung');
    }

    public function test_guru_tanpa_jam_mengajar_hari_ini(): void
    {
        $this->actingAs(Ptk::factory()->create()->user);

        Livewire::test(HariIni::class)
            ->assertSeeText('Tidak ada jam mengajar hari ini.')
            ->assertDontSeeText('Sekarang');
    }

    public function test_hari_libur_menyebut_nama_liburnya(): void
    {
        HariLibur::factory()->create(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'kelompok' => null]);
        $this->actingAs($this->hafida->user);

        Livewire::test(HariIni::class)
            ->assertSeeText('Hari ini libur: Libur Semester.')
            ->assertDontSeeText('X-A · Matematika');
    }
}
