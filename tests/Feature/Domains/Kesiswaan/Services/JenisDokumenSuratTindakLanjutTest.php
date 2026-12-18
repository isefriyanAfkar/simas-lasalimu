<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\PersetujuanDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\AlamatVerifikasi;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Foundation\Services\SidikDibuka;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\JenisDokumenSuratTindakLanjut;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SuratTindakLanjut;
use App\Domains\People\Models\Ptk;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Jenis dokumen resmi surat tindak lanjut: hak menyusun dan melihat, isian
 * (nomor surat wajib, pertemuan), isi beku di salinan tanpa rincian
 * pelanggaran, QR hanya sesudah disetujui, cetak ulang dari salinan, dan
 * kolom publik tanpa data pribadi. Hari ini 26 November 2026. Siswa contoh
 * punya satu pelanggaran biasa 30 poin (keterangan unik) dan satu
 * pelanggaran rahasia 10 poin, total 40: ada tindak lanjut tahap 25 yang
 * menunggu.
 */
class JenisDokumenSuratTindakLanjutTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private const array PERTEMUAN = ['tanggal' => '2026-11-30', 'pukul' => '08.00 WITA', 'tempat' => 'Ruang BK'];

    private User $bk;

    private User $kepala;

    private TindakLanjutPoin $tugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        app()->setLocale('id');
        config(['app.url' => 'https://simas.sekolah.id']);
        $this->siswa->user->update(['name' => 'Budi Santoso']);
        $this->siswa->update(['nis' => '2026001']);
        $this->aturan('I.A.1')->update(['poin' => 30]);
        $this->aturan('I.B.1')->update(['poin' => 10]);
        $this->bk = $this->akunGuruBk();
        $this->bk->ptk->update(['gelar_belakang' => 'S.Pd.', 'nip' => '198001012005011001']);
        $this->bk->update(['name' => 'Siti Aminah']);
        $this->kepala = $this->akunGuru();
        $this->kepala->update(['name' => 'Hafida']);
        $this->kepala->ptk->update(['gelar_depan' => 'Dra.', 'gelar_belakang' => 'M.Pd.', 'nip' => '197501012000122001']);
        $this->aturSekolah($this->kepala->ptk);

        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.B.1'), '2026-11-19', 'RAHASIA-UNIK-XYZ');
        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'KETERANGAN-UNIK-ABC');
        $this->tugas = TindakLanjutPoin::query()->sole();
    }

    public function test_kunci_label_dan_pendaftaran(): void
    {
        $jenis = app(DaftarJenisDokumen::class)->ambil('surat-tindak-lanjut');

        $this->assertInstanceOf(JenisDokumenSuratTindakLanjut::class, $jenis);
        $this->assertSame('surat-tindak-lanjut', $jenis->kunci());
        $this->assertSame('Surat tindak lanjut tata tertib', $jenis->label());
    }

    public function test_hanya_bk_yang_boleh_menyusun_untuk_baris_tahun_ajaran_aktif(): void
    {
        $lama = TahunAjaran::factory()->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27', 'status_aktif' => false]);
        $lain = TindakLanjutPoin::query()->create(['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $lama->id, 'tahap' => 50, 'total_saat_tercapai' => 55, 'tercapai_pada' => '2026-03-01', 'status' => StatusTindakLanjut::Menunggu]);
        $pembina = $this->akunGuru();
        $this->aturSekolah($this->kepala->ptk, $pembina->ptk);

        $this->assertTrue($this->jenis()->bolehMenyusun($this->bk, $this->tugas->id));

        foreach ([$this->kepala, $pembina, $this->akunWaliKelasContoh(), $this->akunOperator(), $this->akunSuperAdmin(), User::factory()->create()] as $bukanBk) {
            $this->assertFalse($this->jenis()->bolehMenyusun($bukanBk, $this->tugas->id));
        }

        $this->assertFalse($this->jenis()->bolehMenyusun($this->bk, $lain->id));
        $this->assertFalse($this->jenis()->bolehMenyusun($this->bk, 999999));
    }

    public function test_yang_boleh_melihat_hanya_bk_dan_kepala_sekolah(): void
    {
        $pembina = $this->akunGuru();
        $this->aturSekolah($this->kepala->ptk, $pembina->ptk);

        $this->assertTrue($this->jenis()->bolehMelihat($this->bk, $this->tugas->id));
        $this->assertTrue($this->jenis()->bolehMelihat($this->kepala, $this->tugas->id));

        foreach ([$pembina, $this->akunWaliKelasContoh(), $this->akunOperator(), $this->akunSuperAdmin(), User::factory()->create()] as $lain) {
            $this->assertFalse($this->jenis()->bolehMelihat($lain, $this->tugas->id));
        }
    }

    public function test_bukan_bk_tidak_bisa_menyusun_lewat_service(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->dokumenService()->susun($this->kepala, 'surat-tindak-lanjut', $this->tugas->id, $this->isian());
    }

    public function test_nomor_surat_wajib_dan_dibatasi_seratus_karakter(): void
    {
        foreach ([null, '', '   '] as $kosong) {
            $this->assertDitolak('nomor_surat', 'Nomor surat wajib diisi.', fn () => $this->dokumenService()->susun($this->bk, 'surat-tindak-lanjut', $this->tugas->id, $this->surat()->isianDari($this->bk, ['nomor_surat' => $kosong])));
        }

        $this->assertDitolak('nomor_surat', 'Nomor surat terlalu panjang (paling banyak 100 karakter).', fn () => $this->dokumenService()->susun($this->bk, 'surat-tindak-lanjut', $this->tugas->id, $this->isian(['nomor_surat' => str_repeat('a', 101)])));
        $this->assertSame(0, DokumenResmi::query()->count());
    }

    public function test_penyusun_surat_harus_dikenali_sebagai_guru_bk(): void
    {
        $this->assertDitolak('bk', 'Guru BK penyusun surat tidak dikenali.', fn () => $this->dokumenService()->susun($this->bk, 'surat-tindak-lanjut', $this->tugas->id, ['nomor_surat' => '421/SP/2026']));
        $this->assertDitolak('bk', 'Guru BK penyusun surat tidak dikenali.', fn () => $this->dokumenService()->susun($this->bk, 'surat-tindak-lanjut', $this->tugas->id, ['nomor_surat' => '421/SP/2026', 'bk_ptk_id' => $this->kepala->ptk->id]));
        $this->assertSame(0, DokumenResmi::query()->count());
    }

    public function test_tindak_lanjut_gugur_tidak_bisa_disusun_suratnya(): void
    {
        $gugur = $this->tugasTahap(50, StatusTindakLanjut::Gugur);

        $this->assertDitolak('tindak_lanjut', 'Tindak lanjut yang gugur tidak bisa disusun suratnya.', fn () => $this->dokumenService()->susun($this->bk, 'surat-tindak-lanjut', $gugur->id, $this->isian(self::PERTEMUAN)));
    }

    public function test_isian_awal_mengisi_nomor_surat_dari_kolom_tindak_lanjut(): void
    {
        $this->assertSame(['nomor_surat' => null], $this->surat()->isianAwal($this->bk, $this->tugas->id));

        $this->tugas->update(['nomor_surat' => 'NS-TERSIMPAN']);

        $this->assertSame(['nomor_surat' => 'NS-TERSIMPAN'], $this->surat()->isianAwal($this->bk, $this->tugas->id));
        $this->assertSame('NS-TERSIMPAN', $this->tugas->fresh()->nomor_surat);
    }

    public function test_isian_dari_formulir_menambah_penanda_tangan_bk_dan_membuang_isian_lain(): void
    {
        $isian = $this->surat()->isianDari($this->bk, ['nomor_surat' => '1', 'hari' => 'Selasa', 'lain' => 'x']);

        $this->assertSame(['nomor_surat' => '1', 'bk_ptk_id' => $this->bk->ptk->id], $isian);
    }

    public function test_surat_final_hanya_sesudah_disetujui_dan_tidak_ada_jalur_cetak_langsung(): void
    {
        foreach (['buat', 'susun', 'html'] as $metode) {
            $this->assertFalse(method_exists(SuratTindakLanjut::class, $metode), "SuratTindakLanjut::{$metode} seharusnya sudah dihapus.");
        }

        $dokumen = $this->menunggu();
        $this->assertNull($this->dokumenService()->persetujuanSah($dokumen));

        $pratinjau = $this->dokumenService()->pratinjau($dokumen);

        $this->expectException(InvalidArgumentException::class);
        $this->surat()->htmlDari($pratinjau->salinan, null, false);
    }

    public function test_nomor_surat_di_pdf_final_dibaca_dari_salinan_bukan_dari_kolom(): void
    {
        $this->tugas->update(['nomor_surat' => 'NS-LAMA']);
        $dokumen = $this->menunggu(['nomor_surat' => 'NS-DISALIN']);
        $this->setujui($dokumen);

        $this->tugas->update(['nomor_surat' => 'NS-KOLOM-BARU']);
        $teks = $this->teks($this->cetakFinal($dokumen));

        $this->assertStringContainsString('Nomor: NS-DISALIN', $teks);
        $this->assertStringNotContainsString('NS-KOLOM-BARU', $teks);
        $this->assertStringNotContainsString('NS-LAMA', $teks);
    }

    public function test_cetak_ulang_dari_salinan_walau_total_poin_kepala_sekolah_dan_bk_berubah(): void
    {
        $dokumen = $this->menunggu();
        $this->setujui($dokumen);
        $sebelum = $this->teks($this->cetakFinal($dokumen));

        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-25', 'Tambahan');
        $kepalaBaru = $this->akunGuru();
        $kepalaBaru->update(['name' => 'Pengganti']);
        $this->aturSekolah($kepalaBaru->ptk);
        $this->bk->update(['name' => 'Nama Lain']);
        $this->bk->ptk->update(['nip' => '111']);
        $this->lupakanInstance();

        $sesudah = $this->teks($this->cetakFinal($dokumen));

        $this->assertSame($sebelum, $sesudah);
        $this->assertStringContainsString('Total poin pelanggaran saat ini : 40 poin', $sesudah);
        $this->assertStringContainsString('Dra. Hafida, M.Pd.', $sesudah);
        $this->assertStringContainsString('Siti Aminah, S.Pd.', $sesudah);
        $this->assertStringContainsString('Lasalimu, 26 November 2026', $sesudah);
        $this->assertStringNotContainsString('Pengganti', $sesudah);
    }

    public function test_qr_tidak_pernah_muncul_sebelum_disetujui_dan_pratinjau_bertanda_draf(): void
    {
        $qr = app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/abc');
        $dokumen = $this->menunggu();

        $pratinjau = $this->dokumenService()->pratinjau($dokumen);
        $htmlPratinjau = $this->surat()->htmlDari($pratinjau->salinan, $qr, true);

        $this->assertStringContainsString('data-penanda="draf"', $htmlPratinjau);
        $this->assertStringContainsString('DRAF — belum disetujui', $htmlPratinjau);
        $this->assertStringNotContainsString('kotak-qr', $htmlPratinjau);
        $this->assertStringNotContainsString('Pindai untuk memeriksa keaslian dokumen', $htmlPratinjau);
        $this->assertStringNotContainsString('data-penanda="qr"', $htmlPratinjau);
        $this->assertStringNotContainsString('data:image/png', $htmlPratinjau);
        $this->assertStringContainsString('Dra. Hafida, M.Pd.', $this->teks($htmlPratinjau));

        $this->dokumenService()->tolak($this->kepala, $dokumen, 'Perbaiki nomor');
        $ditolak = $this->surat()->htmlDari($pratinjau->salinan, $qr, true);

        $this->assertStringNotContainsString('data:image/png', $ditolak);
        $this->assertSame(StatusDokumen::Ditolak, $dokumen->fresh()->status);
    }

    public function test_sesudah_disetujui_surat_final_memuat_qr_dan_tidak_bertanda_draf(): void
    {
        $dokumen = $this->menunggu();
        $this->setujui($dokumen);

        $html = $this->cetakFinal($dokumen);

        $this->assertStringContainsString('data-penanda="qr"', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringNotContainsString('DRAF', $html);
    }

    public function test_qr_surat_final_berisi_gambar_png_sungguhan_di_bawah_baris_nip_beserta_keterangannya(): void
    {
        $dokumen = $this->menunggu();
        $this->setujui($dokumen);

        $html = $this->cetakFinal($dokumen);

        $this->assertSame(1, preg_match('/<img src="data:image\/png;base64,([A-Za-z0-9+\/=]+)"[^>]*data-penanda="qr"/', $html, $cocok));
        $this->assertStringStartsWith("\x89PNG", (string) base64_decode($cocok[1], true));
        $this->assertGreaterThan(200, strlen($cocok[1]));
        $this->assertSame(1, substr_count($html, 'data-penanda="qr"'));

        $posisiNip = strpos($html, 'NIP. 197501012000122001');
        $posisiQr = strpos($html, 'data-penanda="qr"');
        $posisiKeterangan = strpos($html, 'Pindai untuk memeriksa keaslian dokumen');

        $this->assertNotFalse($posisiNip);
        $this->assertNotFalse($posisiKeterangan);
        $this->assertGreaterThan($posisiNip, $posisiQr);
        $this->assertGreaterThan($posisiQr, $posisiKeterangan);
    }

    public function test_pdf_dan_nama_file_dari_salinan_dan_pratinjau(): void
    {
        $dokumen = $this->menunggu();
        $pratinjau = $this->dokumenService()->pratinjau($dokumen);

        $this->assertStringStartsWith('%PDF', $this->jenis()->pdf($pratinjau->salinan, null, true));
        $this->assertSame('surat-tindak-lanjut-2026001-tahap-25-draf.pdf', $this->jenis()->namaFile($pratinjau->salinan, true));

        $this->setujui($dokumen);
        $persetujuan = $this->dokumenService()->persetujuanSah($dokumen);
        $salinan = $this->dokumenService()->salinanTerverifikasi($persetujuan);

        $this->assertStringStartsWith('%PDF', $this->jenis()->pdf($salinan, app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/abc'), false));
        $this->assertSame('surat-tindak-lanjut-2026001-tahap-25.pdf', $this->jenis()->namaFile($salinan, false));
    }

    public function test_setujui_ditolak_bila_tanggal_pertemuan_sudah_lewat(): void
    {
        $tahap50 = $this->tugasTahap(50, StatusTindakLanjut::Menunggu);
        $dokumen = $this->menunggu(self::PERTEMUAN, $tahap50);
        app(SidikDibuka::class)->catat($dokumen, $this->dokumenService()->pratinjau($dokumen)->sidik);

        $this->travelTo('2026-12-01 09:00:00');

        $this->assertDitolak('tanggal', 'Tanggal pertemuan tidak boleh sebelum hari ini.', fn () => $this->dokumenService()->setujui($this->kepala, $dokumen));
        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
        $this->assertNull($this->dokumenService()->persetujuanSah($dokumen));
    }

    public function test_setujui_pada_hari_pertemuan_masih_boleh(): void
    {
        $tahap50 = $this->tugasTahap(50, StatusTindakLanjut::Menunggu);
        $dokumen = $this->menunggu(self::PERTEMUAN, $tahap50);

        $this->travelTo('2026-11-30 07:00:00');
        $this->setujui($dokumen);

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
    }

    public function test_tindak_lanjut_yang_gugur_sesudah_disetujui_tidak_mencabut_persetujuan(): void
    {
        $dokumen = $this->menunggu();
        $this->setujui($dokumen);

        $this->tugas->update(['status' => StatusTindakLanjut::Gugur, 'alasan_gugur' => 'Total turun']);

        $this->assertSame(StatusDokumen::Disetujui, $dokumen->fresh()->status);
        $this->assertNotNull($this->dokumenService()->persetujuanSah($dokumen));
        $this->assertStringContainsString('Nomor: 421/SP/2026', $this->teks($this->cetakFinal($dokumen)));
    }

    public function test_tindak_lanjut_yang_gugur_sebelum_disetujui_membuat_setujui_ditolak(): void
    {
        $dokumen = $this->menunggu();
        app(SidikDibuka::class)->catat($dokumen, $this->dokumenService()->pratinjau($dokumen)->sidik);
        $this->tugas->update(['status' => StatusTindakLanjut::Gugur, 'alasan_gugur' => 'Total turun']);

        $this->assertDitolak('tindak_lanjut', 'Tindak lanjut yang gugur tidak bisa disusun suratnya.', fn () => $this->dokumenService()->setujui($this->kepala, $dokumen));
        $this->assertSame(StatusDokumen::Menunggu, $dokumen->fresh()->status);
    }

    public function test_mengubah_isian_dokumen_disetujui_menggugurkan_persetujuan_dan_nomor_baru_masuk_salinan_berikutnya(): void
    {
        $dokumen = $this->menunggu();
        $this->setujui($dokumen);

        $this->dokumenService()->ubahIsian($this->bk, $dokumen, $this->isian(['nomor_surat' => '422/SP/2026']));
        $dokumen = $dokumen->fresh();

        $this->assertSame(StatusDokumen::Menunggu, $dokumen->status);
        $this->assertNull($this->dokumenService()->persetujuanSah($dokumen));
        $this->assertSame('422/SP/2026', $dokumen->isian['nomor_surat']);

        $this->setujui($dokumen);

        $this->assertStringContainsString('Nomor: 422/SP/2026', $this->teks($this->cetakFinal($dokumen)));
    }

    public function test_salinan_tersimpan_tanpa_rincian_pelanggaran_hasil_dan_catatan_bk(): void
    {
        $this->tugas->update(['hasil' => 'HASIL-BK-UNIK', 'catatan' => 'CATATAN-BK-UNIK', 'nomor_surat' => 'NS-KOLOM']);
        $dokumen = $this->menunggu();
        $persetujuan = $this->setujui($dokumen);

        $salinan = $persetujuan->salinan;

        $this->assertStringContainsString('Budi Santoso', $salinan);
        $this->assertStringContainsString('2026001', $salinan);

        foreach (['KETERANGAN-UNIK-ABC', 'RAHASIA-UNIK-XYZ', 'HASIL-BK-UNIK', 'CATATAN-BK-UNIK', 'NS-KOLOM', 'I.A.1', 'I.B.1', $this->aturan('I.A.1')->uraian, $this->aturan('I.B.1')->uraian, 'data:image'] as $terlarang) {
            $this->assertStringNotContainsString($terlarang, $salinan);
        }
    }

    public function test_kolom_publik_hanya_jenis_nomor_tanggal_dan_penanda_tangan(): void
    {
        $dokumen = $this->menunggu();
        $persetujuan = $this->setujui($dokumen);

        $kolom = $this->jenis()->kolomPublik($this->dokumenService()->salinanTerverifikasi($persetujuan));

        $this->assertSame([
            'Jenis dokumen' => 'Surat tindak lanjut tata tertib',
            'Nomor surat' => '421/SP/2026',
            'Tanggal surat' => '26 November 2026',
            'Penanda tangan' => 'Dra. Hafida, M.Pd. (Kepala Sekolah)',
        ], $kolom);

        $semua = implode(' ', array_merge(array_keys($kolom), $kolom));

        foreach (['Budi Santoso', '2026001', $this->rombel->nama, 'Tahap', 'poin', 'Siti Aminah'] as $pribadi) {
            $this->assertStringNotContainsString($pribadi, $semua);
        }
    }

    public function test_log_aktivitas_dokumen_hanya_memuat_id_jenis_dan_status(): void
    {
        $dokumen = $this->menunggu(['nomor_surat' => 'NS-RAHASIA-LOG']);
        $this->setujui($dokumen);

        $log = Activity::query()->where('log_name', 'dokumen-resmi')->get();

        $this->assertGreaterThanOrEqual(3, $log->count());

        foreach ($log as $baris) {
            $properti = $baris->properties->toArray();
            ksort($properti);

            $this->assertSame(['id', 'jenis', 'status'], array_keys($properti));
            $this->assertSame('surat-tindak-lanjut', $properti['jenis']);
            $this->assertStringNotContainsString('NS-RAHASIA-LOG', (string) json_encode($baris->toArray()));
            $this->assertStringNotContainsString('Budi', (string) json_encode($baris->toArray()));
        }
    }

    /**
     * @param  array<string, mixed>  $tambahan
     * @return array<string, mixed>
     */
    private function isian(array $tambahan = []): array
    {
        return $this->surat()->isianDari($this->bk, array_merge(['nomor_surat' => '421/SP/2026'], $tambahan));
    }

    /**
     * Dokumen berstatus Menunggu untuk baris ini (bawaan: tahap 25).
     *
     * @param  array<string, mixed>  $tambahan
     */
    private function menunggu(array $tambahan = [], ?TindakLanjutPoin $baris = null): DokumenResmi
    {
        $baris ??= $this->tugas;
        $dokumen = $this->dokumenService()->susun($this->bk, 'surat-tindak-lanjut', $baris->id, $this->isian($tambahan));

        return $this->dokumenService()->ajukan($this->bk, $dokumen);
    }

    private function setujui(DokumenResmi $dokumen): PersetujuanDokumen
    {
        app(SidikDibuka::class)->catat($dokumen, $this->dokumenService()->pratinjau($dokumen)->sidik);

        return $this->dokumenService()->setujui($this->kepala, $dokumen);
    }

    private function cetakFinal(DokumenResmi $dokumen): string
    {
        $persetujuan = $this->dokumenService()->persetujuanSah($dokumen) ?? $this->fail('Persetujuan sah tidak ada.');
        $salinan = $this->dokumenService()->salinanTerverifikasi($persetujuan);
        $qr = app(GambarQr::class)->png(app(AlamatVerifikasi::class)->urlUntuk($persetujuan->kode_verifikasi));

        return $this->surat()->htmlDari($salinan, $qr, false);
    }

    private function jenis(): JenisDokumenSuratTindakLanjut
    {
        $jenis = app(DaftarJenisDokumen::class)->ambil('surat-tindak-lanjut');
        $this->assertInstanceOf(JenisDokumenSuratTindakLanjut::class, $jenis);

        return $jenis;
    }

    private function surat(): SuratTindakLanjut
    {
        return app(SuratTindakLanjut::class);
    }

    private function dokumenService(): DokumenResmiService
    {
        return app(DokumenResmiService::class);
    }

    private function teks(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
    }

    private function tugasTahap(int $tahap, StatusTindakLanjut $status): TindakLanjutPoin
    {
        return TindakLanjutPoin::query()->create([
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'tahap' => $tahap,
            'total_saat_tercapai' => $tahap + 5,
            'tercapai_pada' => '2026-11-21',
            'status' => $status,
        ]);
    }

    private function aturSekolah(Ptk $kepala, ?Ptk $pembina = null): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->nama_sekolah = 'SMA Negeri 1 Lasalimu';
        $pengaturan->npsn = '40201234';
        $pengaturan->alamat = 'Jl. Pendidikan No. 1';
        $pengaturan->kepala_sekolah_ptk_id = $kepala->id;
        $pengaturan->pembina_kesiswaan_ptk_id = $pembina?->id;
        $pengaturan->tempat_tanda_tangan = 'Lasalimu';
        $pengaturan->kop_instansi = ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'];
        $pengaturan->save();
        $this->lupakanInstance();
    }

    private function lupakanInstance(): void
    {
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);
        app()->forgetInstance(SuratTindakLanjut::class);
        app()->forgetInstance(CalonKepalaSekolah::class);
        app()->forgetInstance(DokumenResmiService::class);
    }

    private function akunWaliKelasContoh(): User
    {
        $akun = $this->akunGuru();
        app(WaliKelasService::class)->tetapkan($this->pelaku, $this->rombel, ['ptk_id' => $akun->ptk->id, 'tanggal_mulai' => '2026-07-13']);

        return $akun;
    }

    private function akunOperator(): User
    {
        return User::factory()->operator()->create();
    }

    private function akunSuperAdmin(): User
    {
        return User::factory()->superAdmin()->create();
    }

    /**
     * @param  callable(): mixed  $kerja
     */
    private function assertDitolak(string $field, string $pesan, callable $kerja): void
    {
        try {
            $kerja();
            $this->fail("Seharusnya ditolak dengan galat pada {$field}.");
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [$pesan]], $exception->errors());
        }
    }
}
