<?php

namespace Tests\Feature\Filament;

use App\Domains\BukuTamu\Enums\GolonganTamu;
use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\BukuTamu\Services\CetakBukuTamu;
use App\Domains\BukuTamu\Services\RekapBukuTamu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\BukuTamu\DaftarTamu as GuruDaftarTamu;
use App\Filament\Guru\Pages\BukuTamu\RekapTamu as GuruRekapTamu;
use App\Filament\Pages\DaftarTamu;
use App\Filament\Pages\KelolaBukuTamu;
use App\Filament\Pages\LihatRekapBukuTamu;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Layar buku tamu: hak akses semua peran di kedua panel, rute PDF dan
 * poster, saringan, aksi operator, rekap tanpa sampah, dan isian tamu yang
 * tampil sebagai teks di layar dan PDF.
 */
class BukuTamuPagesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string HTML = '<script>alert("x")</script>';

    private const string SQL = "' OR 1=1; DROP TABLE buku_tamu; --";

    private Ptk $kepala;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->travelTo('2026-12-21 08:00:00');

        $this->kepala = Ptk::factory()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $this->kepala->getKey();
        $sekolah->nama_sekolah = 'SMA Negeri Uji';
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);
    }

    /**
     * @return array<string, User>
     */
    private function akunLain(): array
    {
        $petugasPerpus = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $petugasPerpus->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        return [
            'guru' => Ptk::factory()->create()->user,
            'tendik' => Ptk::factory()->tendik()->create()->user,
            'petugas perpustakaan' => $petugasPerpus->user,
            'siswa' => Siswa::factory()->create()->user,
            'akun tanpa peran' => User::factory()->create(),
        ];
    }

    public function test_hanya_operator_dan_super_admin_membuka_halaman_admin(): void
    {
        Filament::setCurrentPanel('admin');
        $halaman = [DaftarTamu::class, LihatRekapBukuTamu::class, KelolaBukuTamu::class];

        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            foreach ($halaman as $kelas) {
                $this->actingAs($akun)->get($kelas::getUrl(panel: 'admin'))->assertOk();
                $this->assertTrue($kelas::shouldRegisterNavigation(), $kelas);
            }
        }

        foreach ($this->akunLain() + ['kepala sekolah' => $this->kepala->user] as $nama => $akun) {
            foreach ($halaman as $kelas) {
                $this->actingAs($akun)->get($kelas::getUrl(panel: 'admin'))->assertForbidden();
                $this->assertFalse($kelas::canAccess(), "{$nama} {$kelas}");
            }
        }
    }

    public function test_hanya_kepala_sekolah_membuka_halaman_guru(): void
    {
        Filament::setCurrentPanel('guru');

        foreach ([GuruDaftarTamu::class, GuruRekapTamu::class] as $kelas) {
            $this->actingAs($this->kepala->user)->get($kelas::getUrl(panel: 'guru'))->assertOk();
            $this->assertTrue($kelas::shouldRegisterNavigation(), $kelas);
        }

        foreach ($this->akunLain() + ['operator' => User::factory()->operator()->create()] as $nama => $akun) {
            foreach ([GuruDaftarTamu::class, GuruRekapTamu::class] as $kelas) {
                $this->actingAs($akun)->get($kelas::getUrl(panel: 'guru'))->assertForbidden();
                $this->assertFalse($kelas::canAccess(), "{$nama} {$kelas}");
                Livewire::test($kelas)->assertForbidden();
            }
        }
    }

    public function test_rute_pdf_dan_poster_dijaga_dan_menghasilkan_pdf(): void
    {
        $operator = User::factory()->operator()->create();

        $this->get(route('buku-tamu.rekap.pdf', '2026-12'))->assertRedirect();
        $this->get(route('buku-tamu.poster'))->assertRedirect();

        foreach ($this->akunLain() as $nama => $akun) {
            $this->actingAs($akun)->get(route('buku-tamu.rekap.pdf', '2026-12'))->assertForbidden();
            $this->actingAs($akun)->get(route('buku-tamu.poster'))->assertForbidden();
        }

        $this->actingAs($this->kepala->user)->get(route('buku-tamu.poster'))->assertForbidden();

        foreach ([$operator, $this->kepala->user] as $akun) {
            $respons = $this->actingAs($akun)->get(route('buku-tamu.rekap.pdf', '2026-12'))->assertOk();
            $this->assertStringStartsWith('%PDF', $respons->getContent());
            $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'));
        }

        $poster = $this->actingAs($operator)->get(route('buku-tamu.poster'))->assertOk();
        $this->assertStringStartsWith('%PDF', $poster->getContent());

        $this->actingAs($operator)->get(route('buku-tamu.rekap.pdf', '2027-01'))->assertStatus(422);
        $this->actingAs($operator)->get(route('buku-tamu.rekap.pdf', '2026-13'))->assertStatus(422);
    }

    public function test_poster_satu_halaman_memakai_nama_sekolah_dan_alamat_dari_app_url(): void
    {
        config(['app.url' => 'https://sekolah.example.sch.id/']);
        $operator = User::factory()->operator()->create();
        $cetak = app(CetakBukuTamu::class);

        $html = $cetak->htmlPoster($operator);
        $this->assertStringContainsString('SMA Negeri Uji', $html);
        $this->assertStringContainsString('https://sekolah.example.sch.id/tamu', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertSame(1, preg_match_all('#/Type\s*/Page[^s]#', $cetak->pdfPoster($operator)));
    }

    public function test_isian_tamu_tampil_sebagai_teks_di_layar_dan_di_pdf(): void
    {
        app(BukuTamuService::class)->catat(['jenis' => 'instansi', 'nama' => self::HTML, 'asal' => self::SQL, 'keperluan' => '<img src=x onerror=alert(1)>']);
        $operator = User::factory()->operator()->create();

        Filament::setCurrentPanel('admin');
        $this->actingAs($operator);
        Livewire::test(DaftarTamu::class)
            ->assertCanSeeTableRecords(Tamu::query()->get())
            ->assertDontSeeHtml(self::HTML)
            ->assertDontSeeHtml('<img src=x')
            ->assertSee(self::HTML)
            ->assertSee(self::SQL)
            ->mountTableAction('view', Tamu::query()->firstOrFail())
            ->assertMountedActionModalSee('<img src=x onerror=alert(1)>')
            ->assertMountedActionModalDontSeeHtml('<img src=x');

        $html = app(CetakBukuTamu::class)->htmlRekap($operator, 2026, 12);
        $this->assertStringNotContainsString(self::HTML, $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString(e(self::HTML), $html);
        $this->assertStringContainsString(e(self::SQL), $html);
        $this->assertStringStartsWith('%PDF', app(CetakBukuTamu::class)->pdfRekap($operator, 2026, 12));
    }

    public function test_rekap_dan_daftar_pdf_tanpa_sampah_dan_tanpa_nomor_hp_dan_saran(): void
    {
        Tamu::factory()->pada('2026-12-01')->create(['nama' => 'Tamu Awal', 'jumlah_orang' => 3, 'nomor_hp' => '081299990000', 'saran' => 'SARAN RAHASIA']);
        Tamu::factory()->khusus()->pada('2026-12-31')->create(['nama' => 'Tamu Akhir', 'jumlah_orang' => 2]);
        Tamu::factory()->pada('2026-12-15')->sampah()->create(['nama' => 'Tamu Sampah', 'jumlah_orang' => 50]);
        Tamu::factory()->pada('2026-11-30')->create(['nama' => 'Bulan Lalu']);
        $this->travelTo('2027-01-05 08:00:00');
        $operator = User::factory()->operator()->create();

        $rekap = app(RekapBukuTamu::class)->bulan($operator, 2026, 12);

        $this->assertSame(['label' => 'Umum', 'kunjungan' => 1, 'orang' => 3], $rekap['golongan']['umum']);
        $this->assertSame(['label' => 'Khusus', 'kunjungan' => 1, 'orang' => 2], $rekap['golongan']['khusus']);
        $this->assertSame(['kunjungan' => 2, 'orang' => 5], $rekap['total']);
        $this->assertSame(['Tamu Awal', 'Tamu Akhir'], array_column($rekap['tamu'], 'nama'));

        $html = app(CetakBukuTamu::class)->htmlRekap($operator, 2026, 12);
        $this->assertStringNotContainsString('Tamu Sampah', $html);
        $this->assertStringNotContainsString('081299990000', $html);
        $this->assertStringNotContainsString('SARAN RAHASIA', $html);
    }

    public function test_saringan_tanggal_dan_golongan(): void
    {
        $lama = Tamu::factory()->pada('2026-12-01')->create();
        $khusus = Tamu::factory()->khusus()->pada('2026-12-10')->create();
        $baru = Tamu::factory()->pada('2026-12-20')->create();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(DaftarTamu::class)
            ->filterTable('tanggal', ['dari' => '2026-12-05', 'sampai' => '2026-12-15'])
            ->assertCanSeeTableRecords([$khusus])
            ->assertCanNotSeeTableRecords([$lama, $baru])
            ->removeTableFilters()
            ->filterTable('golongan', GolonganTamu::Khusus->value)
            ->assertCanSeeTableRecords([$khusus])
            ->assertCanNotSeeTableRecords([$lama, $baru]);
    }

    public function test_isian_sampah_tersembunyi_dari_daftar_bawaan_di_kedua_panel_tetapi_bisa_disaring(): void
    {
        $bersih = Tamu::factory()->create();
        $sampah = Tamu::factory()->sampah()->create();

        foreach ([['admin', DaftarTamu::class, User::factory()->operator()->create()], ['guru', GuruDaftarTamu::class, $this->kepala->user]] as [$panel, $kelas, $akun]) {
            Filament::setCurrentPanel($panel);
            $this->actingAs($akun);

            Livewire::test($kelas)
                ->assertCanSeeTableRecords([$bersih])
                ->assertCanNotSeeTableRecords([$sampah])
                ->filterTable('tanda', 'sampah')
                ->assertCanSeeTableRecords([$sampah])
                ->assertCanNotSeeTableRecords([$bersih])
                ->filterTable('tanda', 'semua')
                ->assertCanSeeTableRecords([$bersih, $sampah]);
        }
    }

    public function test_bila_semua_isian_sampah_pesan_kosongnya_belum_ada_tamu(): void
    {
        Tamu::factory()->sampah()->create();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(DaftarTamu::class)->assertSee('Belum ada tamu');
    }

    public function test_dialog_aksi_menyebut_nama_tanggal_dan_jam_sebagai_teks(): void
    {
        $tamu = Tamu::factory()->pada('2026-12-19', '14:05')->create(['nama' => '<b>Budi</b>']);
        $sampah = Tamu::factory()->pada('2026-12-18', '07:30')->sampah()->create(['nama' => '<i>Sari</i>']);
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());

        foreach ([['tandaiSampah', $tamu], ['ubahGolongan', $tamu], ['batalSampah', $sampah]] as [$aksi, $baris]) {
            $keterangan = $baris->is($tamu)
                ? 'Tamu: <b>Budi</b>, 19/12/2026 pukul 14:05 WITA.'
                : 'Tamu: <i>Sari</i>, 18/12/2026 pukul 07:30 WITA.';

            Livewire::test(DaftarTamu::class)
                ->filterTable('tanda', 'semua')
                ->mountTableAction($aksi, $baris)
                ->assertMountedActionModalSee($keterangan)
                ->assertMountedActionModalDontSeeHtml("Tamu: {$baris->nama}");
        }

        $this->assertTrue($sampah->refresh()->adalahSampah());
    }

    public function test_saringan_tanggal_tampil_di_filter_aktif_dan_pesan_kosongnya_menyebut_saringan(): void
    {
        Tamu::factory()->pada('2026-12-01')->create();

        foreach ([['admin', DaftarTamu::class, User::factory()->operator()->create()], ['guru', GuruDaftarTamu::class, $this->kepala->user]] as [$panel, $kelas, $akun]) {
            Filament::setCurrentPanel($panel);
            $this->actingAs($akun);

            $layar = Livewire::test($kelas)
                ->filterTable('tanggal', ['dari' => '2026-12-05', 'sampai' => '2026-12-15'])
                ->assertSee('Dari tanggal 05/12/2026')
                ->assertSee('Sampai tanggal 15/12/2026')
                ->assertSee('Tidak ada tamu yang cocok dengan saringan')
                ->assertDontSee('Belum ada tamu');

            $this->assertSame(2, $layar->instance()->getTable()->getActiveFiltersCount(), $panel);
        }
    }

    public function test_tanpa_satu_pun_tamu_pesannya_belum_ada_tamu(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(DaftarTamu::class)
            ->assertSee('Belum ada tamu')
            ->filterTable('golongan', GolonganTamu::Khusus->value)
            ->assertSee('Belum ada tamu');
    }

    public function test_log_ubah_golongan_menampilkan_golongan_lama_dan_baru_dengan_nomor_tamu(): void
    {
        $tamu = Tamu::factory()->create(['nama' => 'Nama Rahasia', 'nomor_hp' => '081234567890', 'keperluan' => 'Keperluan Rahasia']);
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(DaftarTamu::class)
            ->mountTableAction('view', $tamu)
            ->assertMountedActionModalSee('Nomor tamu')
            ->assertMountedActionModalSee("Tamu #{$tamu->getKey()}");

        Livewire::test(DaftarTamu::class)->callTableAction('ubahGolongan', $tamu, ['golongan' => 'khusus']);

        $this->actingAs(User::factory()->superAdmin()->create());
        Livewire::test(ListActivityLogs::class)
            ->assertSee('golongan: umum → khusus')
            ->assertSee("Tamu #{$tamu->getKey()}")
            ->assertDontSee('Nama Rahasia')
            ->assertDontSee('081234567890')
            ->assertDontSee('Keperluan Rahasia');

        $this->assertStringNotContainsString('Rahasia', (string) json_encode(Activity::query()->get()->toArray()));
    }

    public function test_operator_mengubah_golongan_dan_menandai_sampah_dari_layar(): void
    {
        $tamu = Tamu::factory()->create();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(DaftarTamu::class)
            ->callTableAction('ubahGolongan', $tamu, ['golongan' => 'khusus'])
            ->assertHasNoTableActionErrors()
            ->callTableAction('tandaiSampah', $tamu);

        $this->assertSame(GolonganTamu::Khusus, $tamu->refresh()->golongan);
        $this->assertTrue($tamu->adalahSampah());

        Livewire::test(DaftarTamu::class)
            ->filterTable('tanda', 'sampah')
            ->callTableAction('batalSampah', $tamu);
        $this->assertFalse($tamu->refresh()->adalahSampah());
    }

    public function test_kepala_sekolah_hanya_baca_tanpa_aksi_ubah(): void
    {
        $tamu = Tamu::factory()->create();
        Filament::setCurrentPanel('guru');
        $this->actingAs($this->kepala->user);

        Livewire::test(GuruDaftarTamu::class)
            ->assertCanSeeTableRecords([$tamu])
            ->assertTableActionVisible('view', $tamu)
            ->assertTableActionHidden('ubahGolongan', $tamu)
            ->assertTableActionHidden('tandaiSampah', $tamu)
            ->assertTableActionHidden('batalSampah', $tamu);
    }

    public function test_operator_menutup_dan_membuka_formulir_dari_layar(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(KelolaBukuTamu::class)->callAction('tutupFormulir');
        $this->assertFalse(app(PengaturanBukuTamu::class)->refresh()->formulir_dibuka);

        Livewire::test(KelolaBukuTamu::class)->callAction('bukaFormulir');
        $this->assertTrue(app(PengaturanBukuTamu::class)->refresh()->formulir_dibuka);
    }
}
