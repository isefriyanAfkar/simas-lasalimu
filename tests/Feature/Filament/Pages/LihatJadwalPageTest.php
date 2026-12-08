<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\LihatJadwal;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Halaman Lihat Jadwal: isi satu versi roster (bawaan yang berlaku) per
 * rombel atau per guru, hari dari jadwal mingguan, hanya baca. Hari ini
 * Senin 7 Desember 2026 pukul 06.30 WIB, di dalam Ganjil 2026/2027. Senin
 * sampai Jumat memakai pola Reguler (4 jam pelajaran, jam pertama 07.00).
 *
 * Versi berlaku mulai 30 November: Senin jam 1 X-A Matematika (Hafida),
 * Senin jam 2 X-B Matematika (Hafida), Selasa jam 1 kelompok PJOK 1 (Sari,
 * anggota Budi dari X-A). Draf: Rabu jam 3 X-A Bahasa Inggris (Darto).
 */
class LihatJadwalPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Semester $ganjil;

    private Rombel $xa;

    private Rombel $xb;

    private Ptk $hafida;

    private Ptk $darto;

    private VersiRoster $berlaku;

    private VersiRoster $draf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->xb = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);
        $mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $eng = MataPelajaran::factory()->create(['kode' => 'ENG', 'nama' => 'Bahasa Inggris']);
        $this->hafida = $this->guru('Hafida');
        $sari = $this->guru('Sari');

        $reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'pelajaran', 'mulai' => '08:30', 'selesai' => '09:15'],
            ['jenis' => 'pelajaran', 'mulai' => '09:15', 'selesai' => '10:00'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }

        $pjok = KelompokMapelPilihan::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tingkat' => Tingkat::X,
            'mata_pelajaran_id' => MataPelajaran::factory()->pilihan()->create(['kode' => 'PJOK', 'nama' => 'Pendidikan Jasmani'])->id,
            'nama' => 'PJOK 1',
            'ptk_id' => $sari->id,
            'jp' => 1,
        ]);
        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $pjok, $this->siswa('Budi', $this->xa));

        $this->berlaku = $this->versi('2026-11-30', [
            [Hari::Senin, 1, $this->penugasan($this->xa, $mtk, $this->hafida)],
            [Hari::Senin, 2, $this->penugasan($this->xb, $mtk, $this->hafida)],
            [Hari::Selasa, 1, $pjok],
        ]);
        $this->darto = $this->guru('Darto');
        $this->draf = $this->versi(null, [[Hari::Rabu, 3, $this->penugasan($this->xa, $eng, $this->darto)]]);
    }

    public function test_operator_membuka_halaman_dan_peran_lain_mendapat_403(): void
    {
        $this->actingAs($this->operator)->get(LihatJadwal::getUrl())->assertOk()->assertSeeText('Lihat Jadwal');

        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);
        $this->actingAs($petugas)->get(LihatJadwal::getUrl())->assertForbidden();
        $this->assertContains(LihatJadwal::class, config('filament-shield.pages.exclude'));
    }

    public function test_bawaannya_versi_yang_berlaku_per_rombel_dengan_moving_class(): void
    {
        $this->halaman()
            ->assertSet('versi', (string) $this->berlaku->id)
            ->assertSet('tampilan', 'rombel')
            ->assertSet('pilihan', (string) $this->xa->id)
            ->assertSeeInOrder(['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat'])
            ->assertDontSeeText('Sabtu')
            ->assertSeeText('Matematika (Hafida)')
            ->assertSeeText('Moving class: PJOK (–)')
            ->assertDontSeeText('Bahasa Inggris (Darto)');
    }

    public function test_pilihan_versi_menyebut_keadaannya(): void
    {
        $this->halaman()->assertViewHas('opsiVersi', [
            $this->berlaku->id => 'Berlaku · mulai 30 Nov 2026',
            $this->draf->id => 'Draf',
        ]);
    }

    /**
     * Kelompok seorang guru tertulis dengan label yang sama dengan kisi dan
     * cetakan: kode mapel, nomor kelompok, dan nomor guru.
     */
    public function test_per_guru_kelompok_memakai_label_kelompok(): void
    {
        $sari = Ptk::query()->whereRelation('user', 'name', 'Sari')->sole();
        $sari->update(['kode' => '7']);

        $this->halaman()
            ->set('tampilan', 'guru')
            ->set('pilihan', (string) $sari->id)
            ->assertSeeText('kelompok PJOK (7)');
    }

    public function test_per_guru_memuat_semua_pelajaran_guru_itu(): void
    {
        $this->halaman()
            ->set('tampilan', 'guru')
            ->assertViewHas('opsiPilihan', fn (array $opsi): bool => array_values($opsi) === ['Hafida', 'Sari'])
            ->set('pilihan', (string) $this->hafida->id)
            ->assertSeeInOrder(['X-A Matematika', 'X-B Matematika'])
            ->assertDontSeeText('kelompok PJOK 1');
    }

    public function test_draf_bisa_dilihat(): void
    {
        $this->halaman()
            ->set('versi', (string) $this->draf->id)
            ->assertSeeText('Bahasa Inggris (Darto)')
            ->assertDontSeeText('Matematika (Hafida)')
            ->set('tampilan', 'guru')
            ->assertSet('pilihan', (string) $this->darto->id)
            ->assertSeeText('X-A Bahasa Inggris');
    }

    /**
     * Versi yang bukan draf, sementara semester itu punya draf: keterangan
     * bahwa perubahan draf belum tampil, dengan tautan ke draf. Saat draf
     * yang dibuka, atau semester tanpa draf, keterangan itu tidak ada.
     */
    public function test_versi_bukan_draf_memberi_tahu_ada_draf_dengan_tautannya(): void
    {
        $pesan = 'Anda melihat roster yang berlaku. Perubahan di draf belum tampil di sini.';
        $tautan = 'href="'.e(LihatJadwal::getUrl(['semester' => $this->ganjil->id, 'versi' => $this->draf->id])).'"';

        $this->halaman()
            ->assertSeeText($pesan)
            ->assertSeeHtml($tautan)
            ->assertSeeText('Buka draf')
            ->set('versi', (string) $this->draf->id)
            ->assertDontSeeText($pesan)
            ->assertDontSeeHtml($tautan);

        EntriRoster::query()->where('versi_roster_id', $this->draf->id)->delete();
        $this->draf->delete();

        $this->halaman()->assertDontSeeText($pesan);
    }

    /**
     * Kalimat pemberitahuan draf mengikuti keadaan versi yang dibuka:
     * berlaku, terjadwal (dengan tanggal mulainya), atau sudah lewat.
     * Tautan Buka draf tetap ada di ketiganya.
     */
    public function test_pemberitahuan_draf_mengikuti_keadaan_versi(): void
    {
        $terjadwal = $this->versi('2027-01-04', []);
        $lama = $this->versi('2026-11-02', []);
        $tautan = 'href="'.e(LihatJadwal::getUrl(['semester' => $this->ganjil->id, 'versi' => $this->draf->id])).'"';
        $lanjutan = ' Perubahan di draf belum tampil di sini.';

        $this->halaman()
            ->set('versi', (string) $this->berlaku->id)
            ->assertSeeText('Anda melihat roster yang berlaku.'.$lanjutan)
            ->assertSeeHtml($tautan)
            ->set('versi', (string) $terjadwal->id)
            ->assertSeeText('Anda melihat roster terjadwal mulai 4 Jan 2027.'.$lanjutan)
            ->assertDontSeeText('Anda melihat roster yang berlaku.')
            ->assertSeeHtml($tautan)
            ->set('versi', (string) $lama->id)
            ->assertSeeText('Anda melihat roster lama.'.$lanjutan)
            ->assertDontSeeText('Anda melihat roster yang berlaku.')
            ->assertSeeHtml($tautan);
    }

    public function test_cetak_pdf_mengunduh_versi_yang_sedang_dilihat(): void
    {
        foreach (Ptk::query()->get() as $nomor => $ptk) {
            $ptk->update(['kode' => (string) ($nomor + 1)]);
        }

        app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'jenjang' => Jenjang::Sma->value,
            'kepala_sekolah_ptk_id' => $this->hafida->id,
            'tempat_tanda_tangan' => 'Lasalimu',
        ]);

        $this->halaman()
            ->set('versi', (string) $this->draf->id)
            ->callAction('cetakPdf', data: ['kertas' => 'f4-tegak'])
            ->assertHasNoFormErrors()
            ->assertFileDownloaded('roster-ganjil-2026-2027-draf.pdf');
    }

    private function halaman(): Testable
    {
        $this->actingAs($this->operator);

        return Livewire::test(LihatJadwal::class);
    }

    /**
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function versi(?string $berlakuMulai, array $isi): VersiRoster
    {
        $versi = ($berlakuMulai === null ? VersiRoster::factory() : VersiRoster::factory()->terbit($berlakuMulai))->create(['semester_id' => $this->ganjil->id]);

        foreach ($isi as [$hari, $jamKe, $sumber]) {
            EntriRoster::query()->create([
                'versi_roster_id' => $versi->id,
                'hari' => $hari,
                'jam_ke' => $jamKe,
                'penugasan_mengajar_id' => $sumber instanceof PenugasanMengajar ? $sumber->id : null,
                'kelompok_mapel_pilihan_id' => $sumber instanceof KelompokMapelPilihan ? $sumber->id : null,
            ]);
        }

        return $versi;
    }

    private function penugasan(Rombel $rombel, MataPelajaran $mapel, Ptk $ptk): PenugasanMengajar
    {
        return PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => 2,
        ]);
    }

    private function siswa(string $nama, Rombel $rombel): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        app(PenempatanRombelService::class)->tempatkan($this->operator, $siswa, $rombel);

        return $siswa;
    }

    private function guru(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create();
    }
}
