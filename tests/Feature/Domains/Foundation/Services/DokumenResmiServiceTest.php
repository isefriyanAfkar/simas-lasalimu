<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Enums\StatusPersetujuan;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\PersetujuanDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\SidikDibuka;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\JenisDokumenPalsu;
use Tests\TestCase;

/**
 * Mesin persetujuan dokumen resmi (Foundation) dengan jenis palsu: transisi
 * status, hak kepala sekolah yang menjabat, salinan beku dan sidik, dan
 * log aktivitas.
 */
class DokumenResmiServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $penyusun;

    private Ptk $hafida;

    private JenisDokumenPalsu $jenis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', config('app.timezone')));
        config(['app.url' => 'https://simas.sekolah.id']);

        $this->penyusun = User::factory()->create(['name' => 'Penyusun']);
        $this->hafida = $this->kepalaSekolah('Hafida', 'Dra.', 'S.Pd., Gr.', '196501011990031001');
        $this->jadikanKepalaSekolah($this->hafida);

        $this->jenis = new JenisDokumenPalsu($this->penyusun->id);
        app(DaftarJenisDokumen::class)->daftarkan($this->jenis);
    }

    public function test_menyusun_membuat_draf_dengan_isian_yang_dirapikan(): void
    {
        $dokumen = $this->service()->susun($this->penyusun, 'jenis-uji', 7, ['judul' => '  Laporan A  ']);

        $this->assertTrue($dokumen->exists);
        $this->assertSame(StatusDokumen::Draf, $dokumen->status);
        $this->assertSame(['judul' => 'Laporan A'], $dokumen->fresh()->isian);
        $this->assertSame(7, $dokumen->fresh()->sumber_id);
        $this->assertSame($this->penyusun->id, $dokumen->fresh()->penyusun_id);
    }

    public function test_menyusun_oleh_yang_tidak_berhak_ditolak(): void
    {
        $this->expectException(AuthorizationException::class);

        try {
            $this->service()->susun(User::factory()->create(), 'jenis-uji', 7, ['judul' => 'A']);
        } finally {
            $this->assertSame(0, DokumenResmi::query()->count());
        }
    }

    public function test_menyusun_dengan_isian_tidak_sah_ditolak_jenisnya(): void
    {
        $this->assertValidasi('Judul wajib diisi.', fn () => $this->service()->susun($this->penyusun, 'jenis-uji', 7, ['judul' => ' ']));
        $this->assertSame(0, DokumenResmi::query()->count());
    }

    public function test_jenis_tidak_terdaftar_ditolak(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service()->susun($this->penyusun, 'tidak-ada', 7, ['judul' => 'A']);
    }

    public function test_dokumen_aktif_ganda_untuk_jenis_dan_sumber_yang_sama_ditolak(): void
    {
        foreach ([StatusDokumen::Draf, StatusDokumen::Menunggu, StatusDokumen::Disetujui] as $status) {
            DokumenResmi::query()->delete();
            DokumenResmi::factory()->create(['jenis' => 'jenis-uji', 'sumber_id' => 7, 'status' => $status]);

            $this->assertValidasi('sudah punya dokumen', fn () => $this->service()->susun($this->penyusun, 'jenis-uji', 7, ['judul' => 'B']));
            $this->assertSame(1, DokumenResmi::query()->count(), $status->value);
        }
    }

    public function test_dokumen_ditolak_atau_dicabut_atau_sumber_lain_tidak_menghalangi_dokumen_baru(): void
    {
        DokumenResmi::factory()->create(['jenis' => 'jenis-uji', 'sumber_id' => 7, 'status' => StatusDokumen::Ditolak]);
        DokumenResmi::factory()->create(['jenis' => 'jenis-uji', 'sumber_id' => 7, 'status' => StatusDokumen::Dicabut]);
        DokumenResmi::factory()->create(['jenis' => 'jenis-uji', 'sumber_id' => 8, 'status' => StatusDokumen::Disetujui]);

        $baru = $this->service()->susun($this->penyusun, 'jenis-uji', 7, ['judul' => 'B']);

        $this->assertSame(StatusDokumen::Draf, $baru->status);
    }

    public function test_mengajukan_draf_menjadi_menunggu(): void
    {
        $dokumen = $this->draf();

        $diajukan = $this->service()->ajukan($this->penyusun, $dokumen);

        $this->assertSame(StatusDokumen::Menunggu, $diajukan->fresh()->status);
        $this->assertSame('2026-12-18 10:00:00', $diajukan->fresh()->diajukan_pada->format('Y-m-d H:i:s'));
    }

    public function test_mengajukan_oleh_yang_tidak_berhak_atau_bukan_dari_draf_ditolak(): void
    {
        $dokumen = $this->draf();

        try {
            $this->service()->ajukan(User::factory()->create(), $dokumen);
            $this->fail('Pengaju tanpa hak seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->assertSame(StatusDokumen::Draf, $dokumen->fresh()->status);
        }

        $this->service()->ajukan($this->penyusun, $dokumen);

        $this->assertValidasi('Draf', fn () => $this->service()->ajukan($this->penyusun, $dokumen));
    }

    public function test_mengajukan_ditolak_bila_isi_belum_bisa_disusun(): void
    {
        $dokumen = $this->draf();
        $this->jenis->tolakIsi = 'Roster belum terbit.';

        $this->assertValidasi('Roster belum terbit.', fn () => $this->service()->ajukan($this->penyusun, $dokumen));
        $this->assertSame(StatusDokumen::Draf, $dokumen->fresh()->status);
    }

    public function test_mengubah_isian_draf_dan_menunggu_tidak_mengubah_status(): void
    {
        $draf = $this->draf();
        $this->service()->ubahIsian($this->penyusun, $draf, ['judul' => 'Baru']);

        $this->assertSame(['judul' => 'Baru'], $draf->fresh()->isian);
        $this->assertSame(StatusDokumen::Draf, $draf->fresh()->status);

        $menunggu = $this->menunggu(8);
        $this->service()->ubahIsian($this->penyusun, $menunggu, ['judul' => 'Baru lagi']);

        $this->assertSame(['judul' => 'Baru lagi'], $menunggu->fresh()->isian);
        $this->assertSame(StatusDokumen::Menunggu, $menunggu->fresh()->status);
    }

    public function test_mengubah_isian_oleh_yang_tidak_berhak_atau_tidak_sah_ditolak(): void
    {
        $dokumen = $this->draf();

        $this->assertValidasi('Judul wajib diisi.', fn () => $this->service()->ubahIsian($this->penyusun, $dokumen, ['judul' => '']));

        $this->expectException(AuthorizationException::class);
        $this->service()->ubahIsian(User::factory()->create(), $dokumen, ['judul' => 'X']);
    }

    public function test_mengubah_isian_dokumen_disetujui_menggugurkan_persetujuan_dan_kembali_menunggu(): void
    {
        $dokumen = $this->menunggu();
        $lama = $this->setujui($dokumen);

        $this->service()->ubahIsian($this->penyusun, $dokumen, ['judul' => 'Direvisi']);

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertSame(['judul' => 'Direvisi'], $dokumen->fresh()->isian);
        $this->assertSame(StatusPersetujuan::Gugur, $lama->fresh()->status);
        $this->assertSame('2026-12-18 10:00:00', $lama->fresh()->gugur_pada->format('Y-m-d H:i:s'));

        $baru = $this->setujui($dokumen);

        $this->assertNotSame($lama->kode_verifikasi, $baru->kode_verifikasi);
        $this->assertSame(StatusPersetujuan::Gugur, $lama->fresh()->status);
        $this->assertSame(1, $dokumen->persetujuan()->where('status', StatusPersetujuan::Sah->value)->count());
    }

    public function test_mengubah_isian_dokumen_ditolak_atau_dicabut_ditolak(): void
    {
        foreach ([StatusDokumen::Ditolak, StatusDokumen::Dicabut] as $status) {
            $dokumen = DokumenResmi::factory()->create(['status' => $status, 'penyusun_id' => $this->penyusun->id]);

            $this->assertValidasi('akhir', fn () => $this->service()->ubahIsian($this->penyusun, $dokumen, ['judul' => 'X']));
        }
    }

    public function test_setujui_membekukan_salinan_penanda_tangan_waktu_dan_kode(): void
    {
        $dokumen = $this->menunggu(9, ['judul' => 'Laporan A']);

        $persetujuan = $this->setujui($dokumen);
        $persetujuan = $persetujuan->fresh();

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
        $this->assertSame(StatusPersetujuan::Sah, $persetujuan->status);
        $this->assertMatchesRegularExpression('/\A[a-z2-7]{32}\z/', $persetujuan->kode_verifikasi);
        $this->assertSame($this->hafida->id, $persetujuan->penanda_tangan_ptk_id);
        $this->assertSame('Dra. Hafida, S.Pd., Gr.', $persetujuan->penanda_tangan_nama);
        $this->assertSame('196501011990031001', $persetujuan->penanda_tangan_nip);
        $this->assertSame('Kepala Sekolah', $persetujuan->penanda_tangan_jabatan);
        $this->assertSame($this->hafida->user_id, $persetujuan->disetujui_oleh);
        $this->assertSame('2026-12-18 10:00:00', $persetujuan->disetujui_pada->format('Y-m-d H:i:s'));

        $salinan = json_decode($persetujuan->salinan, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $salinan['versi_salinan']);
        $this->assertSame('jenis-uji', $salinan['jenis']);
        $this->assertSame(['judul' => 'Laporan A', 'nama' => 'Budi', 'sumber_id' => 9], $salinan['isi']);
        $this->assertSame(['jabatan' => 'Kepala Sekolah', 'nama' => 'Dra. Hafida, S.Pd., Gr.', 'nip' => '196501011990031001'], $salinan['penanda_tangan']);
        $this->assertStringStartsWith('2026-12-18T10:00:00', $salinan['disetujui_pada']);
        $this->assertSame(hash('sha256', $persetujuan->salinan), $persetujuan->sidik);
        $this->assertSame(['disetujui_pada', 'isi', 'jenis', 'penanda_tangan', 'versi_salinan'], array_keys($salinan));
    }

    public function test_setiap_persetujuan_punya_kode_sendiri(): void
    {
        $satu = $this->setujui($this->menunggu(1));
        $dua = $this->setujui($this->menunggu(2));

        $this->assertNotSame($satu->kode_verifikasi, $dua->kode_verifikasi);
    }

    public function test_setujui_hanya_dari_status_menunggu(): void
    {
        foreach ([StatusDokumen::Draf, StatusDokumen::Disetujui, StatusDokumen::Ditolak, StatusDokumen::Dicabut] as $status) {
            $dokumen = DokumenResmi::factory()->create(['status' => $status, 'penyusun_id' => $this->penyusun->id, 'isian' => ['judul' => 'A']]);

            $this->assertValidasi('menunggu persetujuan', fn () => $this->service()->setujui($this->hafida->user, $dokumen));
            $this->assertSame(0, PersetujuanDokumen::query()->count(), $status->value);
        }
    }

    public function test_selain_kepala_sekolah_yang_menjabat_ditolak_di_service(): void
    {
        $dokumen = $this->menunggu();
        $this->bukaPdf($dokumen);

        $guruBiasa = Ptk::factory()->create();
        $operator = User::factory()->operator()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $tanpaPtk = User::factory()->create();

        foreach ([$guruBiasa->user, $operator, $superAdmin, $tanpaPtk, $this->penyusun] as $pelaku) {
            try {
                $this->service()->setujui($pelaku, $dokumen);
                $this->fail("{$pelaku->name} seharusnya ditolak menyetujui.");
            } catch (AuthorizationException) {
                // diharapkan
            }
        }

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertSame(0, PersetujuanDokumen::query()->count());
    }

    public function test_kepala_sekolah_yang_tidak_lagi_aktif_ditolak(): void
    {
        $dokumen = $this->menunggu();
        $this->bukaPdf($dokumen);
        $this->hafida->update(['status' => StatusPtk::Pensiun]);

        $this->expectException(AuthorizationException::class);

        $this->service()->setujui($this->hafida->user, $dokumen);
    }

    public function test_setujui_tanpa_membuka_pdf_ditolak_dan_tidak_mengubah_apa_pun(): void
    {
        $dokumen = $this->menunggu();

        $this->assertValidasi('Buka PDF dokumen ini dulu sebelum menyetujui.', fn () => $this->service()->setujui($this->hafida->user, $dokumen));
        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertSame(0, PersetujuanDokumen::query()->count());
    }

    public function test_setujui_dengan_sidik_berbeda_dari_yang_dibuka_ditolak_dan_tidak_mengubah_apa_pun(): void
    {
        $dokumen = $this->menunggu();
        $this->bukaPdf($dokumen);
        $this->jenis->dataSumber = ['nama' => 'Siti'];

        $this->assertValidasi('Isi dokumen berubah sejak dibuka. Buka PDF-nya lagi.', fn () => $this->service()->setujui($this->hafida->user, $dokumen));
        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertSame(0, PersetujuanDokumen::query()->count());

        $this->bukaPdf($dokumen);
        $persetujuan = $this->service()->setujui($this->hafida->user, $dokumen);

        $this->assertSame('Siti', json_decode($persetujuan->salinan, true)['isi']['nama']);
    }

    public function test_setujui_dengan_sidik_yang_dibuka_dan_isi_tidak_berubah_lolos(): void
    {
        $dokumen = $this->menunggu();
        $this->bukaPdf($dokumen);

        $persetujuan = $this->service()->setujui($this->hafida->user, $dokumen);

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
        $this->assertSame($dokumen->id, $persetujuan->dokumen_resmi_id);
    }

    public function test_sidik_yang_dibuka_milik_dokumen_lain_tidak_berlaku(): void
    {
        $x = $this->menunggu(1);
        $y = $this->menunggu(2);
        $this->bukaPdf($x);

        $this->assertValidasi('Buka PDF dokumen ini dulu sebelum menyetujui.', fn () => $this->service()->setujui($this->hafida->user, $y));
        $this->assertSame(StatusDokumen::Menunggu, $y->fresh()->status);
    }

    public function test_sidik_yang_dibuka_hanya_sekali_pakai_sesudah_disetujui(): void
    {
        $dokumen = $this->menunggu();
        $this->setujui($dokumen);

        $this->assertNull(app(SidikDibuka::class)->ambil($dokumen));
    }

    public function test_setujui_ditolak_bila_isi_tidak_lagi_boleh_disetujui(): void
    {
        $dokumen = $this->menunggu();
        $this->bukaPdf($dokumen);
        $this->jenis->tolakIsi = 'Tanggal pertemuan sudah lewat.';

        $this->assertValidasi('Tanggal pertemuan sudah lewat.', fn () => $this->service()->setujui($this->hafida->user, $dokumen));
        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
    }

    public function test_kepala_sekolah_berganti_dokumen_menunggu_disetujui_penggantinya_atas_nama_baru(): void
    {
        $dokumen = $this->menunggu();
        $darto = $this->kepalaSekolah('Darto', null, 'M.Pd.', null);
        $this->jadikanKepalaSekolah($darto);
        $this->bukaPdf($dokumen);

        try {
            $this->service()->setujui($this->hafida->user, $dokumen);
            $this->fail('Kepala sekolah lama seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        }

        $persetujuan = $this->service()->setujui($darto->user, $dokumen)->fresh();

        $this->assertSame('Darto, M.Pd.', $persetujuan->penanda_tangan_nama);
        $this->assertNull($persetujuan->penanda_tangan_nip);
        $this->assertSame($darto->id, $persetujuan->penanda_tangan_ptk_id);
    }

    public function test_kepala_sekolah_berganti_dokumen_disetujui_tetap_atas_nama_lama_dan_penggantinya_boleh_mencabut(): void
    {
        $dokumen = $this->menunggu();
        $persetujuan = $this->setujui($dokumen);
        $darto = $this->kepalaSekolah('Darto', null, 'M.Pd.', null);
        $this->jadikanKepalaSekolah($darto);

        $this->assertSame('Dra. Hafida, S.Pd., Gr.', $persetujuan->fresh()->penanda_tangan_nama);
        $this->assertSame('Dra. Hafida, S.Pd., Gr.', $this->service()->salinanTerverifikasi($persetujuan->fresh())['penanda_tangan']['nama']);

        try {
            $this->service()->cabut($this->hafida->user, $dokumen, 'Alasan');
            $this->fail('Kepala sekolah lama seharusnya ditolak mencabut.');
        } catch (AuthorizationException) {
            $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
        }

        $this->service()->cabut($darto->user, $dokumen, 'Alasan');

        $this->assertSame(StatusDokumen::Dicabut, $dokumen->fresh()->status);
    }

    public function test_tanpa_kepala_sekolah_di_pengaturan_semua_ditolak(): void
    {
        $dokumen = $this->menunggu();
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = null;
        $pengaturan->save();

        $this->expectException(AuthorizationException::class);

        $this->service()->setujui($this->hafida->user, $dokumen);
    }

    public function test_tolak_menyimpan_catatan_pelaku_dan_waktu_dan_menjadi_akhir(): void
    {
        $dokumen = $this->menunggu();

        $this->service()->tolak($this->hafida->user, $dokumen, 'Nomor surat salah.');

        $dokumen = $dokumen->fresh();
        $this->assertSame(StatusDokumen::Ditolak, $dokumen->status);
        $this->assertSame('Nomor surat salah.', $dokumen->catatan_tolak);
        $this->assertSame($this->hafida->user_id, $dokumen->ditolak_oleh);
        $this->assertSame('2026-12-18 10:00:00', $dokumen->ditolak_pada->format('Y-m-d H:i:s'));
        $this->assertValidasi('menunggu persetujuan', fn () => $this->service()->tolak($this->hafida->user, $dokumen, 'Lagi'));
    }

    public function test_tolak_tanpa_catatan_ditolak(): void
    {
        $dokumen = $this->menunggu();

        foreach (['', '   '] as $catatan) {
            $this->assertValidasi('Catatan penolakan wajib diisi.', fn () => $this->service()->tolak($this->hafida->user, $dokumen, $catatan));
        }

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
    }

    public function test_tolak_oleh_selain_kepala_sekolah_atau_bukan_dari_menunggu_ditolak(): void
    {
        $dokumen = $this->menunggu();

        try {
            $this->service()->tolak(User::factory()->operator()->create(), $dokumen, 'Alasan');
            $this->fail('Operator seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        }

        $draf = $this->draf(21);
        $this->assertValidasi('menunggu persetujuan', fn () => $this->service()->tolak($this->hafida->user, $draf, 'Alasan'));
    }

    public function test_cabut_mencabut_persetujuan_sah_dan_menjadi_akhir(): void
    {
        $dokumen = $this->menunggu();
        $persetujuan = $this->setujui($dokumen);

        $this->service()->cabut($this->hafida->user, $dokumen, 'Salah penandatangan.');

        $persetujuan = $persetujuan->fresh();
        $this->assertSame(StatusDokumen::Dicabut, $dokumen->fresh()->status);
        $this->assertSame(StatusPersetujuan::Dicabut, $persetujuan->status);
        $this->assertSame('Salah penandatangan.', $persetujuan->alasan_cabut);
        $this->assertSame($this->hafida->user_id, $persetujuan->dicabut_oleh);
        $this->assertSame('2026-12-18 10:00:00', $persetujuan->dicabut_pada->format('Y-m-d H:i:s'));
        $this->assertValidasi('disetujui', fn () => $this->service()->cabut($this->hafida->user, $dokumen, 'Lagi'));
        $this->assertValidasi('akhir', fn () => $this->service()->ubahIsian($this->penyusun, $dokumen, ['judul' => 'X']));
    }

    public function test_cabut_tanpa_alasan_ditolak(): void
    {
        $dokumen = $this->menunggu();
        $this->setujui($dokumen);

        foreach (['', "  \n "] as $alasan) {
            $this->assertValidasi('Alasan pencabutan wajib diisi.', fn () => $this->service()->cabut($this->hafida->user, $dokumen, $alasan));
        }

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
    }

    public function test_cabut_hanya_dari_disetujui_dan_hanya_oleh_kepala_sekolah(): void
    {
        $menunggu = $this->menunggu(31);
        $this->assertValidasi('disetujui', fn () => $this->service()->cabut($this->hafida->user, $menunggu, 'Alasan'));

        $disetujui = $this->menunggu(32);
        $this->setujui($disetujui);

        $this->expectException(AuthorizationException::class);
        $this->service()->cabut(User::factory()->superAdmin()->create(), $disetujui, 'Alasan');
    }

    public function test_pratinjau_memuat_kepala_sekolah_saat_ini_tanpa_waktu_persetujuan_dan_sidiknya_stabil(): void
    {
        $dokumen = $this->menunggu(5, ['judul' => 'Laporan A']);

        $pratinjau = $this->service()->pratinjau($dokumen);

        $this->assertSame(['isi', 'jenis', 'penanda_tangan', 'versi_salinan'], array_keys($pratinjau->salinan));
        $this->assertSame('Dra. Hafida, S.Pd., Gr.', $pratinjau->salinan['penanda_tangan']['nama']);
        $this->assertSame($pratinjau->sidik, $this->service()->pratinjau($dokumen)->sidik);
        $this->assertSame(64, strlen($pratinjau->sidik));

        $this->jadikanKepalaSekolah($this->kepalaSekolah('Darto', null, null, null));

        $this->assertSame('Darto', $this->service()->pratinjau($dokumen)->salinan['penanda_tangan']['nama']);
        $this->assertNotSame($pratinjau->sidik, $this->service()->pratinjau($dokumen)->sidik);
    }

    public function test_pratinjau_tanpa_kepala_sekolah_aktif_ditolak_dengan_pesan_jelas(): void
    {
        $dokumen = $this->menunggu();
        $this->hafida->update(['status' => StatusPtk::Berhenti]);

        $this->assertValidasi('Kepala sekolah belum diatur', fn () => $this->service()->pratinjau($dokumen));
    }

    public function test_salinan_terverifikasi_menolak_salinan_yang_dirusak(): void
    {
        $dokumen = $this->menunggu();
        $persetujuan = $this->setujui($dokumen);

        $this->assertSame('jenis-uji', $this->service()->salinanTerverifikasi($persetujuan->fresh())['jenis']);

        $persetujuan->forceFill(['salinan' => str_replace('Budi', 'Siti', $persetujuan->salinan)])->save();

        $this->expectException(RuntimeException::class);
        $this->service()->salinanTerverifikasi($persetujuan->fresh());
    }

    public function test_log_aktivitas_hanya_memuat_id_jenis_dan_status(): void
    {
        $dokumen = $this->service()->susun($this->penyusun, 'jenis-uji', 7, ['judul' => 'Rahasia Judul']);
        $this->service()->ajukan($this->penyusun, $dokumen);
        $this->service()->ubahIsian($this->penyusun, $dokumen, ['judul' => 'Rahasia Judul Dua']);
        $this->setujui($dokumen);
        $this->service()->cabut($this->hafida->user, $dokumen, 'Alasan Rahasia Cabut');
        $lain = $this->menunggu(8);
        $this->service()->tolak($this->hafida->user, $lain, 'Catatan Rahasia Tolak');

        $log = Activity::query()->where('log_name', 'dokumen-resmi')->orderBy('id')->get();

        $this->assertSame(
            ['dokumen_resmi_disusun', 'dokumen_resmi_diajukan', 'dokumen_resmi_isian_diubah', 'dokumen_resmi_disetujui', 'dokumen_resmi_dicabut', 'dokumen_resmi_disusun', 'dokumen_resmi_diajukan', 'dokumen_resmi_ditolak'],
            $log->pluck('event')->all(),
        );
        $this->assertSame(['id' => $dokumen->id, 'jenis' => 'jenis-uji', 'status' => 'disetujui'], $log[3]->properties->toArray());
        $this->assertSame(['id' => $lain->id, 'jenis' => 'jenis-uji', 'status' => 'ditolak'], $log[7]->properties->toArray());
        $this->assertTrue($log[3]->causer->is($this->hafida->user));

        foreach ($log as $baris) {
            $this->assertSame(['id', 'jenis', 'status'], array_keys($baris->properties->toArray()));
            $this->assertStringNotContainsString('Rahasia', json_encode($baris->toArray(), JSON_THROW_ON_ERROR));
        }
    }

    public function test_pengaman_app_url_produksi_menolak_http_dan_localhost(): void
    {
        config(['app.env' => 'production']);
        $dokumen = $this->menunggu();
        $this->bukaPdf($dokumen);

        foreach (['http://simas.sekolah.id', 'https://localhost', 'https://127.0.0.1:8000', ''] as $url) {
            config(['app.url' => $url]);

            $this->assertValidasi('APP_URL', fn () => $this->service()->setujui($this->hafida->user, $dokumen));
            $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status, $url);
        }

        config(['app.url' => 'https://simas.sekolah.id']);

        $this->service()->setujui($this->hafida->user, $dokumen);

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
    }

    public function test_di_luar_produksi_alamat_lokal_tidak_menghalangi_setujui(): void
    {
        config(['app.url' => 'http://localhost']);
        $dokumen = $this->menunggu();

        $this->setujui($dokumen);

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
    }

    public function test_aktif_untuk_mengembalikan_dokumen_aktif_dan_mengabaikan_yang_ditolak(): void
    {
        $this->assertNull($this->service()->aktifUntuk('jenis-uji', 7));

        $ditolak = $this->menunggu();
        $this->service()->tolak($this->hafida->user, $ditolak, 'Perbaiki');
        $this->assertNull($this->service()->aktifUntuk('jenis-uji', 7));

        $baru = $this->menunggu();

        $this->assertSame($baru->id, $this->service()->aktifUntuk('jenis-uji', 7)?->id);
        $this->assertNull($this->service()->aktifUntuk('jenis-uji', 8));
        $this->assertNull($this->service()->aktifUntuk('jenis-lain', 7));
    }

    public function test_terakhir_untuk_mengembalikan_dokumen_terbaru_apa_pun_statusnya(): void
    {
        $this->assertNull($this->service()->terakhirUntuk('jenis-uji', 7));

        $ditolak = $this->menunggu();
        $this->service()->tolak($this->hafida->user, $ditolak, 'Perbaiki');

        $this->assertSame($ditolak->id, $this->service()->terakhirUntuk('jenis-uji', 7)?->id);
        $this->assertSame(StatusDokumen::Ditolak, $this->service()->terakhirUntuk('jenis-uji', 7)?->status);

        $baru = $this->menunggu();

        $this->assertSame($baru->id, $this->service()->terakhirUntuk('jenis-uji', 7)?->id);
        $this->assertNull($this->service()->terakhirUntuk('jenis-uji', 8));
        $this->assertNull($this->service()->terakhirUntuk('jenis-lain', 7));
    }

    public function test_persetujuan_sah_hanya_ada_sesudah_disetujui(): void
    {
        $dokumen = $this->menunggu();
        $this->assertNull($this->service()->persetujuanSah($dokumen));

        $persetujuan = $this->setujui($dokumen);
        $this->assertSame($persetujuan->id, $this->service()->persetujuanSah($dokumen->fresh())?->id);

        $this->service()->cabut($this->hafida->user, $dokumen->fresh(), 'Salah');
        $this->assertNull($this->service()->persetujuanSah($dokumen->fresh()));
    }

    public function test_akun_kepala_sekolah_hanya_ptk_yang_menjabat_dan_aktif(): void
    {
        $this->assertTrue($this->service()->akunKepalaSekolah($this->hafida->user));
        $this->assertFalse($this->service()->akunKepalaSekolah($this->penyusun));
        $this->assertFalse($this->service()->akunKepalaSekolah(User::factory()->operator()->create()));

        $baru = $this->kepalaSekolah('Baru', null, null, null);
        $this->jadikanKepalaSekolah($baru);

        $this->assertTrue($this->service()->akunKepalaSekolah($baru->user));
        $this->assertFalse($this->service()->akunKepalaSekolah($this->hafida->user));

        $baru->update(['status' => StatusPtk::Pensiun]);

        $this->assertFalse($this->service()->akunKepalaSekolah($baru->user));
    }

    public function test_jumlah_menunggu_dan_query_kepala_sekolah_hanya_menunggu_dan_disetujui(): void
    {
        $this->draf(1);
        $menunggu = $this->menunggu(2);
        $ditolak = $this->service()->tolak($this->hafida->user, $this->menunggu(3), 'Perbaiki');
        $disetujui = $this->menunggu(4);
        $this->setujui($disetujui);
        $dicabut = $this->menunggu(5);
        $this->setujui($dicabut);
        $this->service()->cabut($this->hafida->user, $dicabut->fresh(), 'Keliru');

        $this->assertSame(1, $this->service()->jumlahMenunggu());
        $this->assertEqualsCanonicalizing(
            [$menunggu->id, $disetujui->id],
            $this->service()->queryUntukKepalaSekolah()->pluck('id')->all(),
        );
        $this->assertNotContains($ditolak->id, $this->service()->queryUntukKepalaSekolah()->pluck('id')->all());
    }

    public function test_ringkasan_dokumen_menunggu_memuat_kolom_aman_dan_sidik_pratinjau(): void
    {
        $dokumen = $this->menunggu();

        $ringkasan = $this->service()->ringkasan($dokumen);

        $this->assertSame(['Judul' => 'Laporan A'], $ringkasan->kolom);
        $this->assertSame($this->service()->pratinjau($dokumen)->sidik, $ringkasan->sidik);
        $this->assertNull($ringkasan->galat);
    }

    public function test_ringkasan_dokumen_menunggu_yang_belum_bisa_disusun_membawa_galat_tanpa_sidik(): void
    {
        $dokumen = $this->menunggu();
        $this->jenis->tolakIsi = 'Tanggal pertemuan sudah lewat.';

        $ringkasan = $this->service()->ringkasan($dokumen);

        $this->assertSame([], $ringkasan->kolom);
        $this->assertNull($ringkasan->sidik);
        $this->assertSame('Tanggal pertemuan sudah lewat.', $ringkasan->galat);
    }

    public function test_ringkasan_dokumen_disetujui_dari_salinan_beku_tanpa_sidik(): void
    {
        $dokumen = $this->menunggu();
        $this->setujui($dokumen);
        $this->jenis->tolakIsi = 'Sumber berubah.';

        $ringkasan = $this->service()->ringkasan($dokumen->fresh());

        $this->assertSame(['Judul' => 'Laporan A'], $ringkasan->kolom);
        $this->assertNull($ringkasan->sidik);
        $this->assertNull($ringkasan->galat);
    }

    private function service(): DokumenResmiService
    {
        return app(DokumenResmiService::class);
    }

    private function kepalaSekolah(string $nama, ?string $gelarDepan, ?string $gelarBelakang, ?string $nip): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create([
            'gelar_depan' => $gelarDepan,
            'gelar_belakang' => $gelarBelakang,
            'nip' => $nip,
        ]);
    }

    private function jadikanKepalaSekolah(Ptk $ptk): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $ptk->id;
        $pengaturan->save();
    }

    private function draf(int $sumberId = 7, string $judul = 'Laporan A'): DokumenResmi
    {
        return $this->service()->susun($this->penyusun, 'jenis-uji', $sumberId, ['judul' => $judul]);
    }

    /**
     * @param  array<string, string>  $isian
     */
    private function menunggu(int $sumberId = 7, array $isian = ['judul' => 'Laporan A']): DokumenResmi
    {
        $dokumen = $this->service()->susun($this->penyusun, 'jenis-uji', $sumberId, $isian);

        return $this->service()->ajukan($this->penyusun, $dokumen);
    }

    private function setujui(DokumenResmi $dokumen): PersetujuanDokumen
    {
        $dokumen->refresh();
        $this->bukaPdf($dokumen);

        return $this->service()->setujui($this->hafida->user, $dokumen);
    }

    /**
     * Meniru kepala sekolah membuka PDF: sidik pratinjau saat ini dicatat di sesi.
     */
    private function bukaPdf(DokumenResmi $dokumen): void
    {
        app(SidikDibuka::class)->catat($dokumen, $this->service()->pratinjau($dokumen)->sidik);
    }

    private function assertValidasi(string $potonganPesan, Closure $aksi): void
    {
        try {
            $aksi();
        } catch (ValidationException $e) {
            $this->assertStringContainsString($potonganPesan, implode(' | ', array_merge(...array_values($e->errors()))));

            return;
        }

        $this->fail("ValidationException berisi \"{$potonganPesan}\" seharusnya dilempar.");
    }
}
