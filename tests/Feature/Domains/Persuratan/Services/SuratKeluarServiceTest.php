<?php

namespace Tests\Feature\Domains\Persuratan\Services;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\JenisDokumenSuratKeluar;
use App\Domains\Persuratan\Services\SuratKeluarService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * SuratKeluarService: menyusun, mengubah, mengajukan, dan menyalin surat
 * keluar; nomor otomatis saat diajukan; salinan register; Ditolak final.
 */
class SuratKeluarServiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanSuratKeluar();
    }

    public function test_susun_membuat_baris_dan_dokumen_draf_dengan_salinan_register_sama_dengan_isian(): void
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat([
            'hal' => '  Undangan   rapat dinas ',
            'alamat_penerima' => "  Yth. Kepala Dinas  \n\n di   Tempat ",
            'sifat' => 'penting',
        ]));

        $dokumen = $this->dokumenDari($surat);
        $this->assertSame(StatusDokumen::Draf, $dokumen->status);
        $this->assertSame(JenisDokumenSuratKeluar::KUNCI, $dokumen->jenis);
        $this->assertSame($surat->id, $dokumen->sumber_id);
        $this->assertSame($this->kode->id, $surat->kode_surat_id);
        $this->assertSame($dokumen->isian['kode_surat_id'], $surat->kode_surat_id);
        $this->assertSame($dokumen->isian['hal'], $surat->hal);
        $this->assertSame('Undangan rapat dinas', $surat->hal);
        $this->assertSame($dokumen->isian['alamat_penerima'], $surat->alamat_penerima);
        $this->assertSame("Yth. Kepala Dinas\ndi Tempat", $surat->alamat_penerima);
        $this->assertSame($dokumen->isian['sifat'], $surat->sifat->value);
        $this->assertNull($surat->nomor);
        $this->assertNull($surat->tahun);
        $this->assertSame($this->petugas->id, $surat->dibuat_oleh);
    }

    public function test_susun_oleh_yang_bukan_petugas_ditolak_tanpa_meninggalkan_baris(): void
    {
        foreach ([User::factory()->operator()->create(), User::factory()->superAdmin()->create(), Ptk::factory()->create()->user, $this->kepala->user] as $akun) {
            try {
                $this->service()->susun($akun, $this->isianSurat());
                $this->fail('Seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(0, SuratKeluar::query()->count());
        $this->assertSame(0, DokumenResmi::query()->count());
    }

    public function test_susun_dengan_isian_tak_sah_tidak_meninggalkan_baris_atau_dokumen(): void
    {
        try {
            $this->service()->susun($this->petugas, $this->isianSurat(['hal' => '']));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertArrayHasKey('hal', $galat->errors());
        }

        $this->assertSame(0, SuratKeluar::query()->count());
        $this->assertSame(0, DokumenResmi::query()->count());
    }

    public function test_susun_dengan_galat_di_dokumen_resmi_membatalkan_baris_register(): void
    {
        $this->partialMock(DokumenResmiService::class, function ($mock): void {
            $mock->shouldReceive('susun')->andThrow(ValidationException::withMessages(['sumber' => 'Gagal.']));
        });

        try {
            $this->service()->susun($this->petugas, $this->isianSurat());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, SuratKeluar::query()->count());
    }

    public function test_ubah_isian_menyamakan_salinan_register_dengan_isian_baru(): void
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat());
        $kodeLain = KodeSurat::factory()->create(['kode' => '800']);

        $surat = $this->service()->ubahIsian($this->petugas, $surat, $this->isianSurat([
            'kode_surat_id' => $kodeLain->id,
            'hal' => '  Permohonan   data ',
            'alamat_penerima' => 'Kepala Dinas',
            'sifat' => 'segera',
        ]));

        $dokumen = $this->dokumenDari($surat);
        $segar = $surat->fresh();
        $this->assertSame($kodeLain->id, $segar->kode_surat_id);
        $this->assertSame('Permohonan data', $segar->hal);
        $this->assertSame('Kepala Dinas', $segar->alamat_penerima);
        $this->assertSame('segera', $segar->sifat->value);
        $this->assertSame($dokumen->isian['kode_surat_id'], $segar->kode_surat_id);
        $this->assertSame($dokumen->isian['hal'], $segar->hal);
        $this->assertSame($dokumen->isian['alamat_penerima'], $segar->alamat_penerima);
        $this->assertSame($dokumen->isian['sifat'], $segar->sifat->value);
    }

    public function test_ubah_isian_tak_sah_tidak_mengubah_salinan_register(): void
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat());

        try {
            $this->service()->ubahIsian($this->petugas, $surat, $this->isianSurat(['hal' => 'Baru', 'isi' => '']));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->assertSame('Undangan rapat dinas', $surat->fresh()->hal);
    }

    public function test_ubah_isian_oleh_yang_bukan_petugas_ditolak(): void
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat());

        $this->expectException(AuthorizationException::class);
        $this->service()->ubahIsian(User::factory()->operator()->create(), $surat, $this->isianSurat(['hal' => 'Baru']));
    }

    public function test_ajukan_memberi_nomor_dengan_format_kode_urut_bulan_romawi_tahun(): void
    {
        $surat = $this->susunDanAjukan();

        $segar = $surat->fresh();
        $this->assertSame('421.3/001/I/2026', $segar->nomor);
        $this->assertSame(2026, $segar->tahun);
        $this->assertSame(1, $segar->urut);
        $this->assertSame('2026-01-15', $segar->tanggal_nomor->toDateString());
        $this->assertSame(StatusDokumen::Menunggu, $this->dokumenDari($segar)->status);
    }

    public function test_ajukan_dicatat_di_log_persuratan_tanpa_isi_surat(): void
    {
        $surat = $this->susunDanAjukan();

        $log = Activity::query()->where('log_name', 'persuratan')->where('event', 'surat_keluar_dinomori')->sole();
        $this->assertSame($surat->id, $log->subject_id);
        $this->assertSame('421.3/001/I/2026', $log->properties['nomor']);
        $this->assertSame($surat->id, $log->properties['id']);
        $this->assertStringNotContainsString('Undangan rapat dinas', $log->properties->toJson());
    }

    public function test_dua_ajukan_berurutan_mendapat_001_lalu_002(): void
    {
        $pertama = $this->susunDanAjukan();
        $kedua = $this->susunDanAjukan(['hal' => 'Surat kedua']);

        $this->assertSame('421.3/001/I/2026', $pertama->fresh()->nomor);
        $this->assertSame('421.3/002/I/2026', $kedua->fresh()->nomor);
    }

    public function test_urutan_bersambung_lintas_kode_surat(): void
    {
        $kodeLain = KodeSurat::factory()->create(['kode' => '800']);

        $a = $this->susunDanAjukan();
        $b = $this->susunDanAjukan(['kode_surat_id' => $kodeLain->id]);
        $c = $this->susunDanAjukan();

        $this->assertSame('421.3/001/I/2026', $a->fresh()->nomor);
        $this->assertSame('800/002/I/2026', $b->fresh()->nomor);
        $this->assertSame('421.3/003/I/2026', $c->fresh()->nomor);
    }

    public function test_bulan_romawi_untuk_setiap_bulan(): void
    {
        $romawi = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'];

        foreach ($romawi as $bulan => $angka) {
            $this->travelTo(CarbonImmutable::create(2026, $bulan, 10, 10, 0, 0, config('app.timezone')));
            $surat = $this->susunDanAjukan();

            $this->assertSame(sprintf('421.3/%03d/%s/2026', $bulan, $angka), $surat->fresh()->nomor);
        }
    }

    public function test_urutan_diulang_dari_satu_tiap_tahun_kalender(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 10:00:00', config('app.timezone')));
        $akhirTahun = $this->susunDanAjukan();
        $akhirTahunKedua = $this->susunDanAjukan();

        $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00:00', config('app.timezone')));
        $awalTahun = $this->susunDanAjukan();

        $this->assertSame('421.3/001/XII/2026', $akhirTahun->fresh()->nomor);
        $this->assertSame('421.3/002/XII/2026', $akhirTahunKedua->fresh()->nomor);
        $this->assertSame('421.3/001/I/2027', $awalTahun->fresh()->nomor);
    }

    public function test_urut_di_atas_999_tampil_apa_adanya(): void
    {
        $this->susunDanAjukan();
        DB::table('penghitung_nomor_surat')->where('jenis', 'keluar')->where('tahun', 2026)->update(['terakhir' => 999]);

        $surat = $this->susunDanAjukan();

        $this->assertSame('421.3/1000/I/2026', $surat->fresh()->nomor);
    }

    public function test_indeks_unik_tahun_dan_urut_menolak_nomor_ganda(): void
    {
        $pertama = $this->susunDanAjukan();
        $kedua = $this->service()->susun($this->petugas, $this->isianSurat(['hal' => 'Kedua']));

        $this->expectException(QueryException::class);
        $kedua->update(['tahun' => $pertama->tahun, 'urut' => $pertama->urut, 'nomor' => '421.3/001/I/2026-x']);
    }

    public function test_beri_nomor_dua_kali_tidak_mengubah_nomor(): void
    {
        $surat = $this->susunDanAjukan();
        $jenis = app(JenisDokumenSuratKeluar::class);

        DB::transaction(function () use ($jenis, $surat): void {
            $jenis->beriNomor($surat->id, CarbonImmutable::parse('2026-03-03', config('app.timezone')));
            $jenis->beriNomor($surat->id, CarbonImmutable::parse('2027-05-05', config('app.timezone')));
        });

        $segar = $surat->fresh();
        $this->assertSame('421.3/001/I/2026', $segar->nomor);
        $this->assertSame(1, $segar->urut);
        $this->assertSame('2026-01-15', $segar->tanggal_nomor->toDateString());
        $this->assertSame(1, (int) DB::table('penghitung_nomor_surat')->where('tahun', 2026)->value('terakhir'));
        $this->assertSame(0, DB::table('penghitung_nomor_surat')->where('tahun', 2027)->count());
        $this->assertSame(1, Activity::query()->where('event', 'surat_keluar_dinomori')->count());
    }

    public function test_pratinjau_dan_isi_saat_ini_tidak_memberi_nomor_dan_tidak_menyentuh_penghitung(): void
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat());
        $dokumen = $this->dokumenDari($surat);

        $pratinjau = app(DokumenResmiService::class)->pratinjau($dokumen);
        $isi = app(JenisDokumenSuratKeluar::class)->isiSaatIni($surat->id, $dokumen->isian);

        $this->assertNull($isi['nomor']);
        $this->assertNull($pratinjau->salinan['isi']['nomor']);
        $this->assertNull($surat->fresh()->nomor);
        $this->assertSame(0, DB::table('penghitung_nomor_surat')->count());
    }

    public function test_disetujui_final_isian_tak_bisa_diubah_dan_nomor_serta_persetujuan_tetap(): void
    {
        $surat = $this->susunDanAjukan();
        $this->setujuiSebagaiKepala($surat);
        $this->assertSame(StatusDokumen::Disetujui, $this->dokumenDari($surat)->status);

        try {
            $this->service()->ubahIsian($this->petugas, $surat->fresh(), $this->isianSurat(['hal' => 'Hal diperbaiki']));
            $this->fail('Seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $segar = $surat->fresh();
        $this->assertSame(StatusDokumen::Disetujui, $this->dokumenDari($segar)->status);
        $this->assertSame('421.3/001/I/2026', $segar->nomor);
        $this->assertSame('Undangan rapat dinas', $segar->hal);
        $this->assertNotNull(app(DokumenResmiService::class)->persetujuanSah($this->dokumenDari($segar)));
    }

    public function test_disetujui_final_ubah_isian_langsung_lewat_foundation_ditolak(): void
    {
        $surat = $this->susunDanAjukan();
        $this->setujuiSebagaiKepala($surat);

        try {
            app(DokumenResmiService::class)->ubahIsian($this->petugas, $this->dokumenDari($surat), $this->isianSurat(['hal' => 'Hal diperbaiki']));
            $this->fail('Seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(StatusDokumen::Disetujui, $this->dokumenDari($surat)->status);
        $this->assertSame('Undangan rapat dinas', $this->dokumenDari($surat)->isian['hal']);
    }

    public function test_ubah_isian_ditolak_bila_dokumen_menjadi_disetujui_tepat_sebelum_dikunci(): void
    {
        $surat = $this->susunDanAjukan();
        $this->setujuiSebagaiKepala($surat);
        $dokumenId = $surat->dokumen_resmi_id;

        // Keadaan yang dilihat petugas saat penjaga membaca: Menunggu.
        DB::table('dokumen_resmi')->where('id', $dokumenId)->update(['status' => StatusDokumen::Menunggu->value]);

        // Kepala sekolah menyetujui tepat sebelum pembacaan terkunci pertama.
        $sudahDibalik = false;
        DB::beforeExecuting(function (string $query) use (&$sudahDibalik, $dokumenId): void {
            if (! $sudahDibalik && str_contains($query, 'dokumen_resmi') && str_contains(strtolower($query), 'for update')) {
                $sudahDibalik = true;
                DB::table('dokumen_resmi')->where('id', $dokumenId)->update(['status' => StatusDokumen::Disetujui->value]);
            }
        });

        try {
            $this->service()->ubahIsian($this->petugas, $surat->fresh(), $this->isianSurat(['hal' => 'Hal diselundupkan']));
            $this->fail('Seharusnya ditolak.');
        } catch (AuthorizationException $galat) {
            $this->assertStringContainsString('tidak bisa diubah', $galat->getMessage());
        }

        $segar = $surat->fresh();
        // Status tidak diperiksa: pembalikan simulasi terjadi di dalam savepoint
        // Service dan ikut di-rollback; yang dijaga adalah isi dan persetujuan.
        $this->assertTrue($sudahDibalik);
        $this->assertSame('421.3/001/I/2026', $segar->nomor);
        $this->assertSame('Undangan rapat dinas', $segar->hal);
        $this->assertSame('Undangan rapat dinas', $this->dokumenDari($segar)->isian['hal']);
        $this->assertNotNull(app(DokumenResmiService::class)->persetujuanSah($this->dokumenDari($segar)));
    }

    public function test_disetujui_final_susun_ulang_untuk_baris_yang_sama_ditolak(): void
    {
        $surat = $this->susunDanAjukan();
        $this->setujuiSebagaiKepala($surat);

        $this->expectException(AuthorizationException::class);
        app(DokumenResmiService::class)->susun($this->petugas, JenisDokumenSuratKeluar::KUNCI, $surat->id, $this->isianSurat());
    }

    public function test_koreksi_sesudah_disetujui_lewat_cabut_lalu_salin_ke_draf_baru_bernomor_baru(): void
    {
        $lama = $this->susunDanAjukan();
        $this->setujuiSebagaiKepala($lama);
        app(DokumenResmiService::class)->cabut($this->kepala->user, $this->dokumenDari($lama), 'Salah redaksi.');

        $baru = $this->service()->salinKeDraf($this->petugas, $lama->fresh());
        $this->service()->ajukan($this->petugas, $baru);

        $this->assertSame('421.3/001/I/2026', $lama->fresh()->nomor);
        $this->assertSame('421.3/002/I/2026', $baru->fresh()->nomor);
        $this->assertSame(StatusDokumen::Dicabut, $this->dokumenDari($lama)->status);
    }

    public function test_salinan_beku_memuat_nomor_dan_tanggal_dari_baris(): void
    {
        $surat = $this->susunDanAjukan();
        $this->setujuiSebagaiKepala($surat);

        $persetujuan = app(DokumenResmiService::class)->persetujuanSah($this->dokumenDari($surat));
        $salinan = app(DokumenResmiService::class)->salinanTerverifikasi($persetujuan);

        $this->assertSame('421.3/001/I/2026', $salinan['isi']['nomor']);
        $this->assertSame('2026-01-15', $salinan['isi']['tanggal_nomor']);
        $this->assertSame('421.3', $salinan['isi']['kode']);
    }

    public function test_ajukan_oleh_yang_bukan_petugas_ditolak(): void
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat());

        $this->expectException(AuthorizationException::class);
        $this->service()->ajukan(User::factory()->operator()->create(), $surat);
    }

    public function test_ajukan_draf_dengan_kode_yang_sudah_nonaktif_ditolak_tanpa_memberi_nomor(): void
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat());
        $this->kode->update(['aktif' => false]);

        try {
            $this->service()->ajukan($this->petugas, $surat);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertArrayHasKey('kode_surat_id', $galat->errors());
        }

        $this->assertNull($surat->fresh()->nomor);
        $this->assertSame(StatusDokumen::Draf, $this->dokumenDari($surat)->status);
        $this->assertSame(0, (int) DB::table('penghitung_nomor_surat')->sum('terakhir'));
    }

    public function test_ubah_kode_pada_surat_yang_belum_bernomor_boleh(): void
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat());
        $kodeLain = KodeSurat::factory()->create(['kode' => '800']);

        $this->service()->ubahIsian($this->petugas, $surat, $this->isianSurat(['kode_surat_id' => $kodeLain->id]));
        $surat = $this->service()->ajukan($this->petugas, $surat->fresh());

        $this->assertSame('800/001/I/2026', $surat->fresh()->nomor);
    }

    public function test_ubah_kode_pada_surat_bernomor_ditolak_dan_register_tidak_berubah(): void
    {
        $surat = $this->susunDanAjukan();
        $kodeLain = KodeSurat::factory()->create(['kode' => '800']);

        try {
            $this->service()->ubahIsian($this->petugas, $surat->fresh(), $this->isianSurat(['kode_surat_id' => $kodeLain->id, 'hal' => 'Lain']));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertSame('Kode surat tidak bisa diubah karena surat sudah bernomor.', $galat->errors()['kode_surat_id'][0]);
        }

        $segar = $surat->fresh();
        $this->assertSame($this->kode->id, $segar->kode_surat_id);
        $this->assertSame('Undangan rapat dinas', $segar->hal);
        $this->assertSame($this->kode->id, $this->dokumenDari($segar)->isian['kode_surat_id']);
    }

    public function test_surat_bernomor_tetap_bisa_diubah_isinya_walau_kodenya_sudah_nonaktif(): void
    {
        $surat = $this->susunDanAjukan();
        $this->kode->update(['aktif' => false]);

        $this->service()->ubahIsian($this->petugas, $surat->fresh(), $this->isianSurat(['hal' => 'Hal baru']));

        $this->assertSame('Hal baru', $surat->fresh()->hal);
    }

    public function test_ditolak_final_ajukan_ulang_ditolak(): void
    {
        $surat = $this->susunAjukanDanTolak();

        $this->expectException(AuthorizationException::class);
        $this->service()->ajukan($this->petugas, $surat->fresh());
    }

    public function test_ditolak_final_ubah_isian_ditolak(): void
    {
        $surat = $this->susunAjukanDanTolak();

        try {
            $this->service()->ubahIsian($this->petugas, $surat->fresh(), $this->isianSurat(['hal' => 'Coba ubah']));
            $this->fail('Seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame('Undangan rapat dinas', $surat->fresh()->hal);
    }

    public function test_ditolak_final_susun_ulang_untuk_baris_yang_sama_lewat_foundation_ditolak(): void
    {
        $surat = $this->susunAjukanDanTolak();

        try {
            app(DokumenResmiService::class)->susun($this->petugas, JenisDokumenSuratKeluar::KUNCI, $surat->id, $this->isianSurat());
            $this->fail('Seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(1, DokumenResmi::query()->where('sumber_id', $surat->id)->count());
        $this->assertSame('421.3/001/I/2026', $surat->fresh()->nomor);
    }

    public function test_dicabut_juga_final_agar_nomor_lama_tidak_dipakai_persetujuan_baru(): void
    {
        $surat = $this->susunDanAjukan();
        $this->setujuiSebagaiKepala($surat);
        app(DokumenResmiService::class)->cabut($this->kepala->user, $this->dokumenDari($surat), 'Salah terbit.');

        $this->expectException(AuthorizationException::class);
        app(DokumenResmiService::class)->susun($this->petugas, JenisDokumenSuratKeluar::KUNCI, $surat->id, $this->isianSurat());
    }

    public function test_salin_ke_draf_membuat_baris_dan_dokumen_draf_baru_tanpa_nomor(): void
    {
        $lama = $this->susunAjukanDanTolak(['sifat' => 'segera', 'lampiran' => '']);

        $baru = $this->service()->salinKeDraf($this->petugas, $lama->fresh());

        $this->assertNotSame($lama->id, $baru->id);
        $this->assertNull($baru->nomor);
        $this->assertNull($baru->urut);
        $dokumenBaru = $this->dokumenDari($baru);
        $dokumenLama = $this->dokumenDari($lama);
        $this->assertSame(StatusDokumen::Draf, $dokumenBaru->status);
        $this->assertNotSame($dokumenLama->id, $dokumenBaru->id);
        $this->assertSame($dokumenLama->isian, $dokumenBaru->isian);
        $this->assertSame($lama->hal, $baru->hal);
        $this->assertSame($lama->alamat_penerima, $baru->alamat_penerima);
        $this->assertSame('segera', $baru->sifat->value);
        $this->assertSame($this->kode->id, $baru->kode_surat_id);
        $this->assertSame(StatusDokumen::Ditolak, $dokumenLama->fresh()->status);
    }

    public function test_salinan_diajukan_mendapat_nomor_berikutnya_dan_baris_lama_tetap_bernomor_ditolak(): void
    {
        $lama = $this->susunAjukanDanTolak();
        $baru = $this->service()->salinKeDraf($this->petugas, $lama->fresh());

        $this->service()->ajukan($this->petugas, $baru);

        $this->assertSame('421.3/002/I/2026', $baru->fresh()->nomor);
        $this->assertSame('421.3/001/I/2026', $lama->fresh()->nomor);
        $this->assertSame(StatusDokumen::Ditolak, $this->dokumenDari($lama)->status);
        $this->assertSame(2, SuratKeluar::query()->whereNotNull('nomor')->count());
    }

    public function test_klik_ganda_salin_ke_draf_hanya_menghasilkan_satu_draf_salinan(): void
    {
        $lama = $this->susunAjukanDanTolak();
        $pertama = $this->service()->salinKeDraf($this->petugas, $lama->fresh());

        try {
            $this->service()->salinKeDraf($this->petugas, $lama->fresh());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertSame(['Surat ini sudah punya salinan yang masih berstatus draf.'], $galat->errors()['status']);
        }

        $this->assertSame(2, SuratKeluar::query()->count());
        $this->assertSame(1, SuratKeluar::query()->whereKeyNot($lama->getKey())->count());
        $this->assertSame(1, Activity::query()->where('event', 'surat_keluar_disalin')->count());
        $this->assertSame(StatusDokumen::Draf, $this->dokumenDari($pertama)->status);
    }

    public function test_salinan_kedua_tetap_ditolak_walau_semua_log_aktivitas_dihapus(): void
    {
        $lama = $this->susunAjukanDanTolak();
        $this->service()->salinKeDraf($this->petugas, $lama->fresh());

        Activity::query()->delete();

        try {
            $this->service()->salinKeDraf($this->petugas, $lama->fresh());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertSame(['Surat ini sudah punya salinan yang masih berstatus draf.'], $galat->errors()['status']);
        }

        $this->assertSame(2, SuratKeluar::query()->count());
    }

    public function test_salinan_mencatat_asalnya_di_kolom_disalin_dari_id(): void
    {
        $lama = $this->susunAjukanDanTolak();
        $baru = $this->service()->salinKeDraf($this->petugas, $lama->fresh());

        $this->assertSame($lama->id, $baru->fresh()->disalin_dari_id);
        $this->assertNull($lama->fresh()->disalin_dari_id);
    }

    public function test_salinan_baru_boleh_dibuat_sesudah_salinan_sebelumnya_diajukan(): void
    {
        $lama = $this->susunAjukanDanTolak();
        $pertama = $this->service()->salinKeDraf($this->petugas, $lama->fresh());
        $this->service()->ajukan($this->petugas, $pertama);

        $kedua = $this->service()->salinKeDraf($this->petugas, $lama->fresh());

        $this->assertSame(StatusDokumen::Draf, $this->dokumenDari($kedua)->status);
        $this->assertSame(3, SuratKeluar::query()->count());
    }

    public function test_salin_ke_draf_dicatat_di_log(): void
    {
        $lama = $this->susunAjukanDanTolak();
        $baru = $this->service()->salinKeDraf($this->petugas, $lama->fresh());

        $log = Activity::query()->where('event', 'surat_keluar_disalin')->sole();
        $this->assertSame($baru->id, $log->subject_id);
        $this->assertSame($lama->id, $log->properties['dari']);
        $this->assertSame($baru->id, $log->properties['id']);
    }

    public function test_salin_ke_draf_ditolak_bila_kode_lama_sudah_nonaktif(): void
    {
        $lama = $this->susunAjukanDanTolak();
        $this->kode->update(['aktif' => false]);

        try {
            $this->service()->salinKeDraf($this->petugas, $lama->fresh());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertStringContainsString('Kode surat 421.3 sudah tidak aktif', $galat->errors()['kode_surat_id'][0]);
            $this->assertStringContainsString('pilih kode surat yang aktif', $galat->errors()['kode_surat_id'][0]);
        }

        $this->assertSame(1, SuratKeluar::query()->count());
    }

    public function test_salin_ke_draf_untuk_surat_dicabut_membuat_draf_tanpa_nomor(): void
    {
        $lama = $this->susunDanAjukan(['sifat' => 'penting']);
        $this->setujuiSebagaiKepala($lama);
        app(DokumenResmiService::class)->cabut($this->kepala->user, $this->dokumenDari($lama), 'Salah terbit.');

        $baru = $this->service()->salinKeDraf($this->petugas, $lama->fresh());

        $this->assertNotSame($lama->id, $baru->id);
        $this->assertNull($baru->nomor);
        $this->assertNull($baru->urut);
        $this->assertSame(StatusDokumen::Draf, $this->dokumenDari($baru)->status);
        $this->assertSame($this->dokumenDari($lama)->isian, $this->dokumenDari($baru)->isian);
        $this->assertSame('penting', $baru->sifat->value);
        $this->assertSame(StatusDokumen::Dicabut, $this->dokumenDari($lama)->status);
    }

    public function test_salin_ke_draf_hanya_untuk_surat_ditolak_atau_dicabut(): void
    {
        $draf = $this->service()->susun($this->petugas, $this->isianSurat());
        $menunggu = $this->susunDanAjukan();
        $disetujui = $this->susunDanAjukan(['hal' => 'Surat disetujui']);
        $this->setujuiSebagaiKepala($disetujui);

        foreach ([$draf, $menunggu, $disetujui] as $surat) {
            try {
                $this->service()->salinKeDraf($this->petugas, $surat->fresh());
                $this->fail('Seharusnya ditolak.');
            } catch (ValidationException $galat) {
                $this->assertArrayHasKey('status', $galat->errors());
            }
        }

        $this->assertSame(3, SuratKeluar::query()->count());
    }

    public function test_salin_ke_draf_oleh_yang_bukan_petugas_ditolak(): void
    {
        $lama = $this->susunAjukanDanTolak();

        $this->expectException(AuthorizationException::class);
        $this->service()->salinKeDraf(User::factory()->operator()->create(), $lama->fresh());
    }

    /**
     * @param  array<string, mixed>  $ubah
     */
    private function susunDanAjukan(array $ubah = []): SuratKeluar
    {
        $surat = $this->service()->susun($this->petugas, $this->isianSurat($ubah));

        return $this->service()->ajukan($this->petugas, $surat);
    }

    /**
     * @param  array<string, mixed>  $ubah
     */
    private function susunAjukanDanTolak(array $ubah = []): SuratKeluar
    {
        $surat = $this->susunDanAjukan($ubah);
        app(DokumenResmiService::class)->tolak($this->kepala->user, $this->dokumenDari($surat), 'Perbaiki redaksi.');

        return $surat->fresh();
    }

    private function service(): SuratKeluarService
    {
        return app(SuratKeluarService::class);
    }
}
