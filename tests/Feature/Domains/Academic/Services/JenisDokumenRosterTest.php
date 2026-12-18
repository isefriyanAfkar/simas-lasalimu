<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\DokumenRoster;
use App\Domains\Academic\Services\IsiCetakRoster;
use App\Domains\Academic\Services\JenisDokumenRoster;
use App\Domains\Academic\Services\PdfRoster;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\PersetujuanDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Services\SalinanKanonik;
use App\Domains\Foundation\Services\SidikDibuka;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Jenis dokumen resmi roster semester: hak menyusun (izin Update:VersiRoster,
 * yang sama dengan Terbitkan roster) dan melihat, isian kertas, salinan
 * beku tanpa logo, pratinjau DRAF tanpa QR, dan cetak ulang dari salinan.
 * Hari ini Jumat 18 Desember 2026 pukul 10.00 WIB, di dalam Ganjil
 * 2026/2027; versi Terbit berlaku mulai 30 November.
 */
class JenisDokumenRosterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private User $superAdmin;

    private Ptk $hafida;

    private Ptk $sari;

    private VersiRoster $terbit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        config(['app.timezone' => 'Asia/Jakarta', 'app.url' => 'https://simas.sekolah.id']);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', 'Asia/Jakarta'));
        Storage::fake('public');
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->operator = User::factory()->operator()->create();
        $this->superAdmin = User::factory()->superAdmin()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate($this->superAdmin, $tahunAjaran);
        $ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['kode' => '3', 'gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.', 'nip' => '196501011990031001']);
        $this->sari = Ptk::factory()->for(User::factory()->state(['name' => 'Sari']))->create(['kode' => '7', 'gelar_belakang' => 'M.Pd.', 'nip' => '197001011995122002']);

        $reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }

        Storage::disk('public')->put('logo-sekolah/sekolah.png', 'sekolah');
        app(PengaturanSekolahService::class)->simpan($this->superAdmin, [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'jenjang' => Jenjang::Sma->value,
            'logo' => 'logo-sekolah/sekolah.png',
            'kepala_sekolah_ptk_id' => $this->hafida->id,
            'tempat_tanda_tangan' => 'Lasalimu',
        ]);

        $this->terbit = $this->versi($ganjil, '2026-11-30', $this->penugasan($ganjil, $xa, $mtk, $this->sari));
    }

    public function test_kunci_dan_label(): void
    {
        $this->assertSame('roster-semester', $this->jenis()->kunci());
        $this->assertSame('Roster pelajaran semester', $this->jenis()->label());
    }

    /**
     * Penyusun memakai izin yang sama dengan Terbitkan roster
     * (Update:VersiRoster, lewat VersiRosterPolicy::update): operator dan
     * super admin lolos; guru, kepala sekolah tanpa izin itu, dan akun
     * tanpa peran tidak.
     */
    public function test_penyusun_adalah_pemegang_izin_terbit_roster(): void
    {
        $this->assertTrue($this->operator->can('Update:VersiRoster'));
        $this->assertTrue($this->jenis()->bolehMenyusun($this->operator, $this->terbit->id));
        $this->assertTrue($this->jenis()->bolehMenyusun($this->superAdmin, $this->terbit->id));
        $this->assertFalse($this->jenis()->bolehMenyusun($this->sari->user, $this->terbit->id));
        $this->assertFalse($this->jenis()->bolehMenyusun($this->hafida->user, $this->terbit->id));
        $this->assertFalse($this->jenis()->bolehMenyusun(User::factory()->create(), $this->terbit->id));
    }

    public function test_yang_boleh_melihat_adalah_pemegang_izin_lihat_dan_kepala_sekolah(): void
    {
        $this->assertTrue($this->jenis()->bolehMelihat($this->operator, $this->terbit->id));
        $this->assertTrue($this->jenis()->bolehMelihat($this->superAdmin, $this->terbit->id));
        $this->assertTrue($this->jenis()->bolehMelihat($this->hafida->user, $this->terbit->id));
        $this->assertFalse($this->jenis()->bolehMelihat($this->sari->user, $this->terbit->id));
        $this->assertFalse($this->jenis()->bolehMelihat(User::factory()->create(), $this->terbit->id));
    }

    public function test_hanya_versi_terbit_yang_bisa_disusun(): void
    {
        $draf = VersiRoster::factory()->create(['semester_id' => $this->terbit->semester_id]);

        $this->assertValidasi('Hanya roster yang sudah terbit', fn () => $this->service()->susun($this->operator, 'roster-semester', $draf->id, ['kertas' => 'f4-tegak']));
        $this->assertValidasi('Roster tidak ditemukan', fn () => $this->service()->susun($this->operator, 'roster-semester', 99999, ['kertas' => 'f4-tegak']));
        $this->assertSame(0, DokumenResmi::query()->count());
    }

    public function test_kertas_wajib_dan_harus_kertas_yang_dikenal(): void
    {
        $this->assertValidasi('Kertas wajib dipilih', fn () => $this->service()->susun($this->operator, 'roster-semester', $this->terbit->id, []));
        $this->assertValidasi('Kertas tidak dikenal', fn () => $this->service()->susun($this->operator, 'roster-semester', $this->terbit->id, ['kertas' => 'folio']));
        $this->assertSame(0, DokumenResmi::query()->count());
    }

    public function test_kertas_yang_tidak_muat_ditolak_dengan_alasannya(): void
    {
        $this->app->instance(PdfRoster::class, new class extends PdfRoster
        {
            public function alasanTidakMuat(IsiCetakRoster $isi): array
            {
                return ['f4-tegak' => 'F4 tegak: terlalu lebar untuk 40 rombel'];
            }
        });

        $this->assertValidasi('F4 tegak: terlalu lebar untuk 40 rombel', fn () => $this->service()->susun($this->operator, 'roster-semester', $this->terbit->id, ['kertas' => 'f4-tegak']));
        $this->assertSame(0, DokumenResmi::query()->count());

        $dokumen = $this->service()->susun($this->operator, 'roster-semester', $this->terbit->id, ['kertas' => 'a4-tegak']);
        $this->assertSame(['kertas' => 'a4-tegak'], $dokumen->isian);
    }

    public function test_dokumen_aktif_ganda_untuk_versi_yang_sama_ditolak(): void
    {
        $this->service()->susun($this->operator, 'roster-semester', $this->terbit->id, ['kertas' => 'f4-tegak']);

        $this->assertValidasi('sudah punya dokumen yang masih berjalan', fn () => $this->service()->susun($this->operator, 'roster-semester', $this->terbit->id, ['kertas' => 'a4-tegak']));
        $this->assertSame(1, DokumenResmi::query()->count());
    }

    public function test_kertas_dan_isi_roster_dibekukan_di_salinan_tanpa_logo(): void
    {
        $persetujuan = $this->disetujui('a4-tegak');
        $salinan = json_decode($persetujuan->salinan, true);

        $this->assertSame('roster-semester', $salinan['jenis']);
        $this->assertSame('a4-tegak', $salinan['isi']['kertas']);
        $this->assertSame(['Ganjil', '2026/2027', '2026-11-30'], [$salinan['isi']['semester'], $salinan['isi']['tahun_ajaran'], $salinan['isi']['berlaku_mulai']]);
        $this->assertEquals(['nama' => 'Dra. Hafida, S.Pd.', 'nip' => '196501011990031001', 'jabatan' => 'Kepala Sekolah'], $salinan['penanda_tangan']);
        $this->assertStringNotContainsString('logo', $persetujuan->salinan);
        $this->assertStringNotContainsString('sekolah.png', $persetujuan->salinan);
        $this->assertArrayNotHasKey('logo_kiri', $salinan['isi']['roster']['kop']);
        $this->assertArrayNotHasKey('logo_kanan', $salinan['isi']['roster']['kop']);
        $this->assertSame(StatusDokumen::Disetujui, $persetujuan->dokumen->status);
    }

    /**
     * Tanggal dan nama penanda tangan bukan bagian isi roster, jadi sidik
     * pratinjau tidak berubah karena pergantian hari.
     */
    public function test_sidik_pratinjau_tidak_berubah_karena_pergantian_hari(): void
    {
        $dokumen = $this->menunggu('f4-tegak');
        $sidik = $this->service()->pratinjau($dokumen)->sidik;

        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00:00', 'Asia/Jakarta'));

        $this->assertSame($sidik, $this->service()->pratinjau($dokumen)->sidik);
    }

    public function test_ke_array_dan_dari_array_bolak_balik_tanpa_logo_dan_tanpa_float(): void
    {
        $isi = app(DokumenRoster::class)->untuk($this->terbit);
        $array = $isi->keArray();

        $this->assertNotNull($isi->kop['logo_kanan']);
        app(SalinanKanonik::class)->keJson($array);
        $this->assertArrayNotHasKey('logo_kiri', $array['kop']);
        $this->assertArrayNotHasKey('logo_kanan', $array['kop']);

        $ulang = IsiCetakRoster::dariArray(
            json_decode(app(SalinanKanonik::class)->keJson($array), true),
            ['nama' => 'Dra. Hafida, S.Pd.', 'nip' => '196501011990031001', 'jabatan' => 'Kepala Sekolah', 'tanggal' => '18 Desember 2026'],
            null,
            null,
            null,
            false,
        );

        $this->assertSame($isi->judul, $ulang->judul);
        $this->assertSame($isi->subjudul, $ulang->subjudul);
        $this->assertSame($isi->guru, $ulang->guru);
        $this->assertSame($isi->kodeMapel, $ulang->kodeMapel);
        $this->assertEquals($isi->tingkat, $ulang->tingkat);
        $this->assertEquals($isi->minggu, $ulang->minggu);
        $this->assertEquals($isi->keterangan, $ulang->keterangan);
        $this->assertSame([null, null], [$ulang->kop['logo_kiri'], $ulang->kop['logo_kanan']]);
        $this->assertSame('Lasalimu', $ulang->tandaTangan['tempat']);
        $this->assertSame('18 Desember 2026', $ulang->tandaTangan['tanggal']);
    }

    public function test_cetak_versi_draf_menandai_draf_dan_versi_terbit_tidak(): void
    {
        $draf = VersiRoster::factory()->create(['semester_id' => $this->terbit->semester_id]);

        $this->assertTrue(app(DokumenRoster::class)->untuk($draf)->draf);
        $this->assertFalse(app(DokumenRoster::class)->untuk($this->terbit)->draf);
    }

    /**
     * Draf, Menunggu, dan Ditolak memakai pratinjau: bertanda "DRAF —
     * belum disetujui", nama kepala sekolah yang menjabat, dan tanpa QR
     * walaupun gambar QR diberikan.
     */
    public function test_pratinjau_tidak_pernah_memuat_qr_dan_bertanda_draf_pada_draf_menunggu_dan_ditolak(): void
    {
        $draf = $this->service()->susun($this->operator, 'roster-semester', $this->terbit->id, ['kertas' => 'f4-tegak']);
        $this->assertPratinjauTanpaQr($draf);

        $this->service()->ajukan($this->operator, $draf);
        $this->assertPratinjauTanpaQr($draf->fresh());

        $this->service()->tolak($this->hafida->user, $draf->fresh(), 'Perbaiki');
        $this->assertSame(StatusDokumen::Ditolak, $draf->fresh()->status);
        $this->assertPratinjauTanpaQr($draf->fresh());
    }

    public function test_sesudah_disetujui_pdf_memuat_qr_dan_penanda_tangan_dari_salinan(): void
    {
        $persetujuan = $this->disetujui('f4-tegak');
        $salinan = $this->service()->salinanTerverifikasi($persetujuan);
        $qr = 'data:image/png;base64,iVBORw0KGgo=';

        $isi = $this->jenis()->isiCetak($salinan, $qr, false);
        $hasil = $this->jenis()->hasilPdf($salinan, $this->gambarQrNyata(), false);

        $this->assertSame($qr, $isi->qr);
        $this->assertFalse($isi->draf);
        $this->assertSame(['Dra. Hafida, S.Pd.', '196501011990031001', 'Kepala Sekolah', 'Lasalimu', '18 Desember 2026'], [
            $isi->tandaTangan['nama'], $isi->tandaTangan['nip'], $isi->tandaTangan['jabatan'], $isi->tandaTangan['tempat'], $isi->tandaTangan['tanggal'],
        ]);
        $this->assertArrayHasKey('qr', $hasil->halaman);
        $this->assertArrayNotHasKey('draf', $hasil->halaman);
        $this->assertStringStartsWith('%PDF', $this->jenis()->pdf($salinan, $this->gambarQrNyata(), false));
    }

    public function test_ukuran_kotak_qr_tetap_dengan_atau_tanpa_gambar(): void
    {
        $persetujuan = $this->disetujui('f4-tegak');
        $salinan = $this->service()->salinanTerverifikasi($persetujuan);

        $dengan = $this->jenis()->hasilPdf($salinan, $this->gambarQrNyata(), false);
        $tanpa = $this->jenis()->hasilPdf($salinan, null, true);

        $this->assertSame($tanpa->ukuran['kotak-qr'], $dengan->ukuran['kotak-qr']);
        $this->assertEqualsWithDelta(46.35, $dengan->ukuran['kotak-qr']['lebar'], 0.1);
        $this->assertEqualsWithDelta(46.35, $dengan->ukuran['kotak-qr']['tinggi'], 0.1);
    }

    /**
     * Cetak ulang membaca salinan beku: nama guru (ptk), kepala sekolah, dan
     * tempat tanda tangan yang berubah sesudah disetujui tidak mengubah
     * cetakan.
     */
    public function test_cetak_ulang_dari_salinan_walau_nama_guru_dan_kepala_sekolah_berubah(): void
    {
        $persetujuan = $this->disetujui('f4-tegak');

        $this->sari->user->update(['name' => 'Sari Berganti']);
        $baru = Ptk::factory()->for(User::factory()->state(['name' => 'Kepala Baru']))->create(['kode' => '9']);
        app(PengaturanSekolahService::class)->simpan($this->superAdmin, [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'jenjang' => Jenjang::Sma->value,
            'kepala_sekolah_ptk_id' => $baru->id,
            'tempat_tanda_tangan' => 'Kendari',
        ]);

        $isi = $this->jenis()->isiCetak($this->service()->salinanTerverifikasi($persetujuan), null, false);

        $this->assertSame(['7' => 'Sari, M.Pd.'], $isi->guru);
        $this->assertSame('Dra. Hafida, S.Pd.', $isi->tandaTangan['nama']);
        $this->assertSame('Lasalimu', $isi->tandaTangan['tempat']);
    }

    public function test_logo_dibaca_dari_pengaturan_saat_menggambar_bukan_dari_salinan(): void
    {
        $persetujuan = $this->disetujui('f4-tegak');
        $isi = $this->jenis()->isiCetak($this->service()->salinanTerverifikasi($persetujuan), null, false);

        $this->assertSame(Storage::disk('public')->path('logo-sekolah/sekolah.png'), $isi->kop['logo_kanan']);
        $this->assertNull($isi->kop['logo_kiri']);
    }

    public function test_kolom_publik_tanpa_data_pribadi(): void
    {
        $persetujuan = $this->disetujui('f4-tegak');
        $kolom = $this->jenis()->kolomPublik($this->service()->salinanTerverifikasi($persetujuan));

        $this->assertSame([
            'Jenis dokumen' => 'Roster pelajaran semester',
            'Semester' => 'Ganjil',
            'Tahun ajaran' => '2026/2027',
            'Berlaku mulai' => '30 November 2026',
            'Tanggal disetujui' => '18 Desember 2026',
            'Penanda tangan' => 'Dra. Hafida, S.Pd. (Kepala Sekolah)',
        ], $kolom);
        $this->assertStringNotContainsString('196501011990031001', implode(' ', $kolom));
        $this->assertStringNotContainsString('Sari', implode(' ', $kolom));
    }

    public function test_nama_file(): void
    {
        $salinan = $this->service()->salinanTerverifikasi($this->disetujui('f4-tegak'));

        $this->assertSame('roster-ganjil-2026-2027-mulai-2026-11-30.pdf', $this->jenis()->namaFile($salinan, false));
        $this->assertSame('roster-ganjil-2026-2027-mulai-2026-11-30-draf.pdf', $this->jenis()->namaFile($salinan, true));
    }

    private function assertPratinjauTanpaQr(DokumenResmi $dokumen): void
    {
        $pratinjau = $this->service()->pratinjau($dokumen);
        $isi = $this->jenis()->isiCetak($pratinjau->salinan, $this->gambarQrNyata(), true);
        $hasil = $this->jenis()->hasilPdf($pratinjau->salinan, $this->gambarQrNyata(), true);

        $this->assertNull($isi->qr);
        $this->assertTrue($isi->draf);
        $this->assertSame('Dra. Hafida, S.Pd.', $isi->tandaTangan['nama']);
        $this->assertArrayHasKey('draf', $hasil->halaman);
        $this->assertArrayNotHasKey('qr', $hasil->halaman);
        $this->assertArrayHasKey('kotak-qr', $hasil->halaman);
        $this->assertStringStartsWith('%PDF', $this->jenis()->pdf($pratinjau->salinan, $this->gambarQrNyata(), true));
    }

    private function gambarQrNyata(): string
    {
        return app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/abcdefghijklmnopqrstuvwxyz234567');
    }

    private function menunggu(string $kertas): DokumenResmi
    {
        $dokumen = $this->service()->susun($this->operator, 'roster-semester', $this->terbit->id, ['kertas' => $kertas]);

        return $this->service()->ajukan($this->operator, $dokumen);
    }

    private function disetujui(string $kertas): PersetujuanDokumen
    {
        $dokumen = $this->menunggu($kertas);

        app(SidikDibuka::class)->catat($dokumen, $this->service()->pratinjau($dokumen)->sidik);

        return $this->service()->setujui($this->hafida->user, $dokumen);
    }

    private function jenis(): JenisDokumenRoster
    {
        return new JenisDokumenRoster;
    }

    private function service(): DokumenResmiService
    {
        return app(DokumenResmiService::class);
    }

    private function assertValidasi(string $potonganPesan, callable $aksi): void
    {
        try {
            $aksi();
        } catch (ValidationException $e) {
            $this->assertStringContainsString($potonganPesan, implode(' | ', array_merge(...array_values($e->errors()))));

            return;
        }

        $this->fail("ValidationException berisi \"{$potonganPesan}\" seharusnya dilempar.");
    }

    private function penugasan(Semester $semester, Rombel $rombel, MataPelajaran $mapel, Ptk $ptk): PenugasanMengajar
    {
        return PenugasanMengajar::factory()->create([
            'semester_id' => $semester->id,
            'tahun_ajaran_id' => $semester->tahun_ajaran_id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => 2,
        ]);
    }

    private function versi(Semester $semester, string $berlakuMulai, PenugasanMengajar $penugasan): VersiRoster
    {
        $versi = VersiRoster::factory()->terbit($berlakuMulai)->create(['semester_id' => $semester->id]);
        EntriRoster::query()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::Senin, 'jam_ke' => 1, 'penugasan_mengajar_id' => $penugasan->id]);

        return $versi;
    }
}
