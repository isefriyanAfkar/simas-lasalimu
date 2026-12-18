<?php

namespace Tests\Feature\Routes;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Rute dokumen.pdf untuk jenis roster semester yang sebenarnya: operator,
 * super admin, dan kepala sekolah boleh membuka; guru biasa tidak. Hari ini
 * Jumat 18 Desember 2026, di dalam Ganjil 2026/2027.
 */
class DokumenPdfRosterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private User $kepala;

    private DokumenResmi $dokumen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        config(['app.timezone' => 'Asia/Jakarta', 'app.url' => 'https://simas.sekolah.id']);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', 'Asia/Jakarta'));
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->operator = User::factory()->operator()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate($superAdmin, $tahunAjaran);
        $ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['kode' => '3', 'gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.', 'nip' => '196501011990031001']);
        $sari = Ptk::factory()->for(User::factory()->state(['name' => 'Sari']))->create(['kode' => '7', 'gelar_belakang' => 'M.Pd.']);
        $this->kepala = $hafida->user;

        $reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }

        app(PengaturanSekolahService::class)->simpan($superAdmin, [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'jenjang' => Jenjang::Sma->value,
            'kepala_sekolah_ptk_id' => $hafida->id,
            'tempat_tanda_tangan' => 'Lasalimu',
        ]);

        $penugasan = PenugasanMengajar::factory()->create([
            'semester_id' => $ganjil->id,
            'tahun_ajaran_id' => $ganjil->tahun_ajaran_id,
            'rombel_id' => $xa->id,
            'mata_pelajaran_id' => $mtk->id,
            'ptk_id' => $sari->id,
            'jp' => 2,
        ]);
        $versi = VersiRoster::factory()->terbit('2026-11-30')->create(['semester_id' => $ganjil->id]);
        EntriRoster::query()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::Senin, 'jam_ke' => 1, 'penugasan_mengajar_id' => $penugasan->id]);

        $service = app(DokumenResmiService::class);
        $this->dokumen = $service->ajukan($this->operator, $service->susun($this->operator, 'roster-semester', $versi->id, ['kertas' => 'f4-tegak']));
    }

    public function test_operator_super_admin_dan_kepala_sekolah_membuka_pratinjau_pdf(): void
    {
        foreach ([$this->operator, User::factory()->superAdmin()->create(), $this->kepala] as $akun) {
            $respons = $this->actingAs($akun)->get(route('dokumen.pdf', $this->dokumen));

            $respons->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', (string) $respons->getContent());
            $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'));
        }
    }

    public function test_guru_biasa_mendapat_403(): void
    {
        $guru = User::factory()->create();
        $guru->assignRole('guru');

        $this->actingAs($guru)->get(route('dokumen.pdf', $this->dokumen))->assertForbidden();
    }
}
