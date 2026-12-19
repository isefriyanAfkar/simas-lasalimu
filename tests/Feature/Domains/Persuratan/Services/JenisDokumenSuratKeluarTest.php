<?php

namespace Tests\Feature\Domains\Persuratan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\JenisDokumenBernomor;
use App\Domains\Foundation\Services\SalinanKanonik;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\JenisDokumenSuratKeluar;
use App\Domains\Persuratan\Services\SuratKeluarService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * JenisDokumenSuratKeluar: hak, validasi isian, isi saat ini, kolom publik,
 * dan nama file untuk jenis dokumen resmi 'surat-keluar-umum'.
 */
class JenisDokumenSuratKeluarTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanSuratKeluar();
    }

    public function test_jenis_terdaftar_dan_bernomor(): void
    {
        $jenis = app(DaftarJenisDokumen::class)->ambil('surat-keluar-umum');

        $this->assertInstanceOf(JenisDokumenSuratKeluar::class, $jenis);
        $this->assertInstanceOf(JenisDokumenBernomor::class, $jenis);
        $this->assertSame('Surat keluar', $jenis->label());
    }

    public function test_hanya_petugas_aktif_boleh_menyusun(): void
    {
        $surat = SuratKeluar::factory()->create(['kode_surat_id' => $this->kode->id]);

        $this->assertTrue($this->jenis()->bolehMenyusun($this->petugas, $surat->id));
        $this->assertFalse($this->jenis()->bolehMenyusun(User::factory()->operator()->create(), $surat->id));
        $this->assertFalse($this->jenis()->bolehMenyusun(User::factory()->superAdmin()->create(), $surat->id));
        $this->assertFalse($this->jenis()->bolehMenyusun(Ptk::factory()->create()->user, $surat->id));
        $this->assertFalse($this->jenis()->bolehMenyusun($this->kepala->user, $surat->id));
    }

    public function test_petugas_yang_akunnya_nonaktif_tidak_boleh_menyusun(): void
    {
        $surat = SuratKeluar::factory()->create(['kode_surat_id' => $this->kode->id]);
        $this->petugas->update(['status_aktif' => false]);

        $this->assertFalse($this->jenis()->bolehMenyusun($this->petugas->refresh(), $surat->id));
    }

    public function test_tidak_boleh_menyusun_untuk_baris_yang_tidak_ada(): void
    {
        $this->assertFalse($this->jenis()->bolehMenyusun($this->petugas, 999999));
    }

    public function test_petugas_boleh_menyusun_baris_yang_belum_punya_dokumen_dan_yang_masih_berjalan(): void
    {
        $polos = SuratKeluar::factory()->create(['kode_surat_id' => $this->kode->id]);
        $berjalan = app(SuratKeluarService::class)->susun($this->petugas, $this->isianSurat());

        $this->assertTrue($this->jenis()->bolehMenyusun($this->petugas, $polos->id));
        $this->assertTrue($this->jenis()->bolehMenyusun($this->petugas, $berjalan->id));
    }

    public function test_petugas_tidak_boleh_menyusun_surat_yang_disetujui_ditolak_atau_dicabut(): void
    {
        $disetujui = app(SuratKeluarService::class)->ajukan($this->petugas, app(SuratKeluarService::class)->susun($this->petugas, $this->isianSurat()));
        $this->setujuiSebagaiKepala($disetujui);
        $this->assertFalse($this->jenis()->bolehMenyusun($this->petugas, $disetujui->id));

        $ditolak = app(SuratKeluarService::class)->ajukan($this->petugas, app(SuratKeluarService::class)->susun($this->petugas, $this->isianSurat()));
        app(DokumenResmiService::class)->tolak($this->kepala->user, $this->dokumenDari($ditolak), 'Perbaiki.');
        $this->assertFalse($this->jenis()->bolehMenyusun($this->petugas, $ditolak->id));

        $dicabut = app(SuratKeluarService::class)->ajukan($this->petugas, app(SuratKeluarService::class)->susun($this->petugas, $this->isianSurat()));
        $this->setujuiSebagaiKepala($dicabut);
        app(DokumenResmiService::class)->cabut($this->kepala->user, $this->dokumenDari($dicabut), 'Salah terbit.');
        $this->assertFalse($this->jenis()->bolehMenyusun($this->petugas, $dicabut->id));
    }

    public function test_petugas_boleh_melihat_kepala_sekolah_boleh_operator_dan_super_admin_tidak(): void
    {
        $this->assertTrue($this->jenis()->bolehMelihat($this->petugas, 1));
        $this->assertTrue($this->jenis()->bolehMelihat($this->kepala->user, 1));
        $this->assertFalse($this->jenis()->bolehMelihat(User::factory()->operator()->create(), 1));
        $this->assertFalse($this->jenis()->bolehMelihat(User::factory()->superAdmin()->create(), 1));
        $this->assertFalse($this->jenis()->bolehMelihat(Ptk::factory()->create()->user, 1));
    }

    public function test_operator_yang_juga_petugas_boleh_melihat_dan_menyusun(): void
    {
        $surat = SuratKeluar::factory()->create(['kode_surat_id' => $this->kode->id]);
        $operator = User::factory()->operator()->create();
        $ptk = Ptk::factory()->tendik()->create(['user_id' => $operator->id]);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->petugas_persuratan_ptk_ids = [(int) $this->ptkPetugas->id, (int) $ptk->id];
        $pengaturan->save();
        $this->lupakanInstanceSuratKeluar();

        $this->assertTrue($this->jenis()->bolehMelihat($operator->refresh(), $surat->id));
        $this->assertTrue($this->jenis()->bolehMenyusun($operator, $surat->id));
    }

    public function test_validasi_merapikan_isian_dan_mempertahankan_baris_baru_isi(): void
    {
        $rapi = $this->jenis()->validasiIsian(0, $this->isianSurat([
            'kode_surat_id' => (string) $this->kode->id,
            'hal' => "  Hal \t surat  ",
            'alamat_penerima' => "  Yth.  Kepala \r\n\r\n  di   Tempat  ",
            'isi' => "Paragraf satu.  \r\n\r\n\r\n\r\nParagraf <b>dua</b> & lain.\n",
            'lampiran' => '   ',
        ]));

        $this->assertSame($this->kode->id, $rapi['kode_surat_id']);
        $this->assertSame('Hal surat', $rapi['hal']);
        $this->assertSame("Yth. Kepala\ndi Tempat", $rapi['alamat_penerima']);
        $this->assertSame("Paragraf satu.\n\nParagraf <b>dua</b> & lain.", $rapi['isi']);
        $this->assertNull($rapi['lampiran']);
        $this->assertSame('biasa', $rapi['sifat']);
        $this->assertEqualsCanonicalizing(['kode_surat_id', 'hal', 'alamat_penerima', 'isi', 'lampiran', 'sifat'], array_keys($rapi));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function isianTakSah(): array
    {
        return [
            'hal kosong' => [['hal' => '  '], 'hal'],
            'hal terlalu panjang' => [['hal' => str_repeat('a', 256)], 'hal'],
            'alamat kosong' => [['alamat_penerima' => ''], 'alamat_penerima'],
            'alamat terlalu panjang' => [['alamat_penerima' => str_repeat('a', 501)], 'alamat_penerima'],
            'isi kosong' => [['isi' => ''], 'isi'],
            'isi terlalu panjang' => [['isi' => str_repeat('a', 10001)], 'isi'],
            'lampiran terlalu panjang' => [['lampiran' => str_repeat('a', 256)], 'lampiran'],
            'sifat tak dikenal' => [['sifat' => 'sangat-rahasia'], 'sifat'],
            'sifat rahasia hanya untuk surat masuk' => [['sifat' => 'rahasia'], 'sifat'],
            'kode kosong' => [['kode_surat_id' => null], 'kode_surat_id'],
            'kode tidak ada' => [['kode_surat_id' => 987654], 'kode_surat_id'],
            'kode bukan angka' => [['kode_surat_id' => 'abc'], 'kode_surat_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $ubah
     */
    #[DataProvider('isianTakSah')]
    public function test_validasi_menolak_isian_tak_sah_dengan_galat_di_kolomnya(array $ubah, string $kolom): void
    {
        try {
            $this->jenis()->validasiIsian(0, $this->isianSurat($ubah));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertArrayHasKey($kolom, $galat->errors());
        }
    }

    public function test_validasi_menolak_kode_nonaktif_untuk_surat_baru(): void
    {
        $this->kode->update(['aktif' => false]);

        try {
            $this->jenis()->validasiIsian(0, $this->isianSurat());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertStringContainsString('tidak aktif', $galat->errors()['kode_surat_id'][0]);
        }
    }

    public function test_validasi_menolak_kode_nonaktif_untuk_draf_tetapi_menerimanya_untuk_surat_bernomor_dengan_kode_sama(): void
    {
        $draf = SuratKeluar::factory()->create(['kode_surat_id' => $this->kode->id]);
        $bernomor = SuratKeluar::factory()->bernomor(2026, 1, '421.3/001/I/2026', '2026-01-15')->create(['kode_surat_id' => $this->kode->id]);
        $this->kode->update(['aktif' => false]);

        try {
            $this->jenis()->validasiIsian($draf->id, $this->isianSurat());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertArrayHasKey('kode_surat_id', $galat->errors());
        }

        $this->assertSame($this->kode->id, $this->jenis()->validasiIsian($bernomor->id, $this->isianSurat())['kode_surat_id']);
    }

    public function test_validasi_menolak_pergantian_kode_pada_surat_bernomor(): void
    {
        $bernomor = SuratKeluar::factory()->bernomor(2026, 1, '421.3/001/I/2026', '2026-01-15')->create(['kode_surat_id' => $this->kode->id]);
        $lain = KodeSurat::factory()->create();

        try {
            $this->jenis()->validasiIsian($bernomor->id, $this->isianSurat(['kode_surat_id' => $lain->id]));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertSame('Kode surat tidak bisa diubah karena surat sudah bernomor.', $galat->errors()['kode_surat_id'][0]);
        }
    }

    public function test_isi_saat_ini_memuat_nomor_dari_baris_kode_kop_dan_tempat_tanda_tangan(): void
    {
        $surat = SuratKeluar::factory()->bernomor(2026, 7, '421.3/007/I/2026', '2026-01-15')->create(['kode_surat_id' => $this->kode->id]);

        $isi = $this->jenis()->isiSaatIni($surat->id, $this->isianSurat());

        $this->assertSame('421.3/007/I/2026', $isi['nomor']);
        $this->assertSame('2026-01-15', $isi['tanggal_nomor']);
        $this->assertSame('421.3', $isi['kode']);
        $this->assertSame('Undangan rapat dinas', $isi['hal']);
        $this->assertSame("Yth. Kepala Dinas Pendidikan\ndi Tempat", $isi['alamat_penerima']);
        $this->assertSame('1 berkas', $isi['lampiran']);
        $this->assertSame('biasa', $isi['sifat']);
        $this->assertSame('Lasalimu', $isi['tempat_tanda_tangan']);
        $this->assertSame(['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'], $isi['kop']['baris']);
        $this->assertSame('SMA Negeri 1 Lasalimu', $isi['kop']['nama_sekolah']);
        $this->assertSame('Jl. Pendidikan No. 1 · NPSN 40201234', $isi['kop']['keterangan']);
        $this->assertArrayNotHasKey('logo', $isi['kop']);
    }

    public function test_isi_saat_ini_untuk_surat_belum_bernomor_memberi_nomor_dan_tanggal_kosong(): void
    {
        $surat = SuratKeluar::factory()->create(['kode_surat_id' => $this->kode->id]);

        $isi = $this->jenis()->isiSaatIni($surat->id, $this->isianSurat());

        $this->assertNull($isi['nomor']);
        $this->assertNull($isi['tanggal_nomor']);
        $this->assertNull($surat->fresh()->nomor);
        $this->assertSame(0, DB::table('penghitung_nomor_surat')->count());
    }

    public function test_isi_saat_ini_menolak_bila_tempat_tanda_tangan_belum_diatur(): void
    {
        $surat = SuratKeluar::factory()->create(['kode_surat_id' => $this->kode->id]);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->tempat_tanda_tangan = null;
        $pengaturan->save();
        $this->lupakanInstanceSuratKeluar();

        try {
            $this->jenis()->isiSaatIni($surat->id, $this->isianSurat());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertStringContainsString('Tempat tanda tangan belum diatur', $galat->errors()['pengaturan'][0]);
        }
    }

    public function test_isi_saat_ini_hanya_memuat_teks_angka_dan_kosong(): void
    {
        $surat = SuratKeluar::factory()->bernomor(2026, 1, '421.3/001/I/2026', '2026-01-15')->create(['kode_surat_id' => $this->kode->id]);

        $json = app(SalinanKanonik::class)->keJson($this->jenis()->isiSaatIni($surat->id, $this->isianSurat()));

        $this->assertJson($json);
    }

    public function test_kolom_publik_hanya_jenis_nomor_tanggal_dan_penanda_tangan(): void
    {
        $salinan = [
            'isi' => [
                'nomor' => '421.3/001/I/2026',
                'tanggal_nomor' => '2026-01-15',
                'hal' => 'Rahasia hal',
                'alamat_penerima' => 'Rahasia alamat',
                'isi' => 'Rahasia isi',
                'lampiran' => 'Rahasia lampiran',
            ],
            'penanda_tangan' => ['nama' => 'Dra. Hafida', 'nip' => '196501011990031001', 'jabatan' => 'Kepala Sekolah'],
            'disetujui_pada' => '2026-01-16T09:00:00+08:00',
        ];

        $kolom = $this->jenis()->kolomPublik($salinan);

        $this->assertSame([
            'Jenis dokumen' => 'Surat keluar',
            'Nomor surat' => '421.3/001/I/2026',
            'Tanggal surat' => '15 Januari 2026',
            'Penanda tangan' => 'Dra. Hafida (Kepala Sekolah)',
        ], $kolom);
        $this->assertStringNotContainsString('Rahasia', implode('|', $kolom));
    }

    public function test_nama_file_dari_nomor_atau_penanda_draf(): void
    {
        $bernomor = ['isi' => ['nomor' => '421.3/001/I/2026']];
        $belum = ['isi' => ['nomor' => null]];

        $this->assertSame('surat-keluar-421.3-001-I-2026.pdf', $this->jenis()->namaFile($bernomor, false));
        $this->assertSame('surat-keluar-421.3-001-I-2026-draf.pdf', $this->jenis()->namaFile($bernomor, true));
        $this->assertSame('surat-keluar-draf.pdf', $this->jenis()->namaFile($belum, true));
    }

    public function test_pdf_menggambar_pratinjau_draf_sebagai_berkas_pdf(): void
    {
        $surat = app(SuratKeluarService::class)->susun($this->petugas, $this->isianSurat());
        $dokumen = $this->dokumenDari($surat);
        $pratinjau = app(DokumenResmiService::class)->pratinjau($dokumen);

        $this->assertStringStartsWith('%PDF', $this->jenis()->pdf($pratinjau->salinan, null, true));
    }

    public function test_kepala_sekolah_tidak_bisa_menyusun_lewat_alur_umum(): void
    {
        $this->assertFalse(app(DokumenResmiService::class)->akunKepalaSekolah($this->petugas));
        $this->assertTrue(app(DokumenResmiService::class)->akunKepalaSekolah($this->kepala->user));
        $this->assertFalse($this->jenis()->bolehMenyusun($this->kepala->user, 1));
    }

    private function jenis(): JenisDokumenSuratKeluar
    {
        return app(JenisDokumenSuratKeluar::class);
    }
}
