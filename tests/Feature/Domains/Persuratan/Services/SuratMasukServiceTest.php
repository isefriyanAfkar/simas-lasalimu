<?php

namespace Tests\Feature\Domains\Persuratan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\SuratMasuk;
use App\Domains\Persuratan\Services\SuratMasukService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * SuratMasukService: nomor agenda per tahun, koreksi, batal, dan pindaian.
 */
class SuratMasukServiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanSuratKeluar();
        Storage::fake('local');
    }

    public function test_catat_memberi_nomor_agenda_satu_lalu_dua_dan_tahunnya_dari_tanggal_terima(): void
    {
        $pertama = $this->service()->catat($this->petugas, $this->data());
        $kedua = $this->service()->catat($this->petugas, $this->data(['nomor_surat' => '800/002/DIKBUD/2026']));

        $this->assertSame(2026, $pertama->tahun);
        $this->assertSame(1, $pertama->urut);
        $this->assertSame(2, $kedua->urut);
        $this->assertSame($this->petugas->id, $pertama->dicatat_oleh);
        $this->assertNull($pertama->dibatalkan_pada);
        $this->assertSame('Dinas Pendidikan Provinsi', $pertama->instansi_pengirim);
        $this->assertSame(2, (int) DB::table('penghitung_nomor_surat')->where('jenis', 'masuk')->where('tahun', 2026)->value('terakhir'));
    }

    public function test_nomor_agenda_diulang_dari_satu_tiap_tahun(): void
    {
        $this->service()->catat($this->petugas, $this->data());
        $this->service()->catat($this->petugas, $this->data());
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', config('app.timezone')));
        $baru = $this->service()->catat($this->petugas, $this->data(['tanggal_terima' => '2027-01-04']));
        $lagi = $this->service()->catat($this->petugas, $this->data());

        $this->assertSame([2027, 1], [$baru->tahun, $baru->urut]);
        $this->assertSame([2026, 3], [$lagi->tahun, $lagi->urut]);
    }

    public function test_indeks_unik_tahun_urut_menolak_nomor_agenda_ganda(): void
    {
        SuratMasuk::factory()->create(['tahun' => 2026, 'urut' => 7]);

        $this->expectException(QueryException::class);

        SuratMasuk::factory()->create(['tahun' => 2026, 'urut' => 7]);
    }

    public function test_catat_menulis_log_hanya_id_dan_nomor_agenda(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data([
            'pengantar_nama' => 'Pak Rahmat',
            'pengantar_hp' => '081234567890',
        ]));

        $log = Activity::query()->where('log_name', 'persuratan')->where('event', 'surat_masuk_dicatat')->sole();
        $this->assertSame(['id' => $surat->id, 'nomor_agenda' => '2026/1'], $log->properties->toArray());
        $this->assertSame($this->petugas->id, $log->causer_id);
        $this->assertStringNotContainsString('Rahmat', (string) json_encode($log->toArray()));
        $this->assertStringNotContainsString('081234567890', (string) json_encode($log->toArray()));
    }

    public function test_koreksi_tidak_mengubah_nomor_agenda_dan_log_hanya_memuat_nama_kolom(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());
        $this->service()->catat($this->petugas, $this->data());

        $hasil = $this->service()->koreksi($this->petugas, $surat, $this->data([
            'hal' => 'Hal yang dikoreksi',
            'pengantar_nama' => 'Bu Wati',
            'pengantar_hp' => '+6281299998888',
            'urut' => 99,
            'tahun' => 2030,
        ]));

        $this->assertSame([2026, 1], [$hasil->tahun, $hasil->urut]);
        $this->assertSame('Hal yang dikoreksi', $hasil->fresh()->hal);
        $this->assertSame('Bu Wati', $hasil->fresh()->pengantar_nama);

        $log = Activity::query()->where('event', 'surat_masuk_dikoreksi')->sole();
        $this->assertSame(['id' => $surat->id, 'nomor_agenda' => '2026/1', 'kolom' => ['hal', 'pengantar_nama', 'pengantar_hp']], $log->properties->toArray());
        $json = (string) json_encode($log->toArray());
        $this->assertStringNotContainsString('Bu Wati', $json);
        $this->assertStringNotContainsString('+6281299998888', $json);
        $this->assertStringNotContainsString('Hal yang dikoreksi', $json);
    }

    public function test_koreksi_tanpa_perubahan_tidak_menulis_log(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());

        $this->service()->koreksi($this->petugas, $surat, $this->data());

        $this->assertSame(0, Activity::query()->where('event', 'surat_masuk_dikoreksi')->count());
    }

    public function test_catat_dengan_tanggal_terima_di_masa_depan_ditolak_tanpa_menghabiskan_nomor(): void
    {
        try {
            $this->service()->catat($this->petugas, $this->data(['tanggal_terima' => '2026-01-16']));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertSame(['Tanggal terima tidak boleh di masa depan.'], $galat->errors()['tanggal_terima']);
        }

        $this->assertSame(0, SuratMasuk::query()->count());
        $this->assertSame(0, DB::table('penghitung_nomor_surat')->where('jenis', 'masuk')->count());
    }

    public function test_catat_dengan_tanggal_terima_hari_ini_diterima(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data(['tanggal_terima' => '2026-01-15']));

        $this->assertSame('2026-01-15', $surat->tanggal_terima->toDateString());
    }

    public function test_koreksi_dengan_tanggal_terima_di_masa_depan_ditolak(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());

        try {
            $this->service()->koreksi($this->petugas, $surat, $this->data(['tanggal_terima' => '2026-12-31']));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertSame(['Tanggal terima tidak boleh di masa depan.'], $galat->errors()['tanggal_terima']);
        }

        $this->assertSame('2026-01-15', $surat->fresh()->tanggal_terima->toDateString());
    }

    public function test_koreksi_yang_memindahkan_tanggal_terima_ke_tahun_lain_ditolak(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());

        try {
            $this->service()->koreksi($this->petugas, $surat, $this->data(['tanggal_terima' => '2027-01-02']));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertArrayHasKey('tanggal_terima', $galat->errors());
        }

        $this->assertSame('2026-01-15', $surat->fresh()->tanggal_terima->toDateString());
    }

    public function test_koreksi_tidak_menyentuh_pindaian(): void
    {
        $path = $this->simpanPdf('pindaian-surat-masuk/2026/a.pdf');
        $surat = $this->service()->catat($this->petugas, $this->data(['pindaian' => $path]));

        $this->service()->koreksi($this->petugas, $surat, $this->data(['hal' => 'Baru', 'pindaian' => null]));

        $this->assertSame($path, $surat->fresh()->pindaian);
        Storage::disk('local')->assertExists($path);
    }

    public function test_batal_tanpa_alasan_atau_alasan_terlalu_panjang_ditolak(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());

        foreach (['', '   ', str_repeat('a', 501)] as $alasan) {
            try {
                $this->service()->batal($this->petugas, $surat, $alasan);
                $this->fail('Seharusnya ditolak.');
            } catch (ValidationException $galat) {
                $this->assertArrayHasKey('alasan_batal', $galat->errors());
            }
        }

        $this->assertNull($surat->fresh()->dibatalkan_pada);
    }

    public function test_batal_mencatat_pelaku_alasan_dan_log_tanpa_teks_alasan(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());

        $hasil = $this->service()->batal($this->petugas, $surat, '  Salah catat nomor surat  ');

        $baris = $hasil->fresh();
        $this->assertTrue($baris->sudahBatal());
        $this->assertSame('2026-01-15 10:00:00', $baris->dibatalkan_pada->format('Y-m-d H:i:s'));
        $this->assertSame($this->petugas->id, $baris->dibatalkan_oleh);
        $this->assertSame('Salah catat nomor surat', $baris->alasan_batal);

        $log = Activity::query()->where('event', 'surat_masuk_dibatalkan')->sole();
        $this->assertSame(['id' => $surat->id, 'nomor_agenda' => '2026/1'], $log->properties->toArray());
    }

    public function test_batal_tidak_membebaskan_nomor_agenda(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());
        $this->service()->batal($this->petugas, $surat, 'Salah catat');

        $berikutnya = $this->service()->catat($this->petugas, $this->data());

        $this->assertSame(2, $berikutnya->urut);
        $this->assertSame(1, SuratMasuk::query()->where('urut', 1)->count());
    }

    public function test_surat_batal_tidak_bisa_dikoreksi_dibatalkan_lagi_atau_diganti_pindaiannya(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());
        $this->service()->batal($this->petugas, $surat, 'Salah catat');
        $path = $this->simpanPdf('pindaian-surat-masuk/2026/b.pdf');

        $panggilan = [
            fn () => $this->service()->koreksi($this->petugas, $surat, $this->data(['hal' => 'Lain'])),
            fn () => $this->service()->batal($this->petugas, $surat, 'Lagi'),
            fn () => $this->service()->gantiPindaian($this->petugas, $surat, $path),
        ];

        foreach ($panggilan as $panggil) {
            try {
                $panggil();
                $this->fail('Seharusnya ditolak.');
            } catch (ValidationException $galat) {
                $this->assertArrayHasKey('surat', $galat->errors());
            }
        }

        $baris = $surat->fresh();
        $this->assertNotSame('Lain', $baris->hal);
        $this->assertSame('Salah catat', $baris->alasan_batal);
        $this->assertNull($baris->pindaian);
    }

    public function test_pindaian_di_luar_folder_atau_tidak_ada_di_disk_ditolak(): void
    {
        $this->simpanPdf('foto-pengguna/orang.pdf');
        $this->simpanPdf('pindaian-surat-masuk/lain/a.pdf');
        $this->simpanPdf('pindaian-surat-masuk/2026/sub/a.pdf');
        $this->simpanPdf('pindaian-surat-masuk/a.pdf');

        $jahat = [
            'foto-pengguna/orang.pdf',
            'pindaian-surat-masuk/lain/a.pdf',
            'pindaian-surat-masuk/2026/sub/a.pdf',
            'pindaian-surat-masuk/a.pdf',
            'pindaian-surat-masuk/2026/../../foto-pengguna/orang.pdf',
            'pindaian-surat-masuk/2026/..\\a.pdf',
            '/pindaian-surat-masuk/2026/a.pdf',
            'pindaian-surat-masuk/2026/tidak-ada.pdf',
        ];

        foreach ($jahat as $path) {
            try {
                $this->service()->catat($this->petugas, $this->data(['pindaian' => $path]));
                $this->fail("Seharusnya ditolak: {$path}");
            } catch (ValidationException $galat) {
                $this->assertArrayHasKey('pindaian', $galat->errors(), $path);
            }
        }

        $this->assertSame(0, SuratMasuk::query()->count());
        $this->assertSame(0, DB::table('penghitung_nomor_surat')->where('jenis', 'masuk')->sum('terakhir'));
    }

    public function test_pindaian_berisi_bukan_pdf_atau_gambar_ditolak_meski_berekstensi_pdf(): void
    {
        Storage::disk('local')->put('pindaian-surat-masuk/2026/palsu.pdf', 'ini cuma teks biasa');
        Storage::disk('local')->put('pindaian-surat-masuk/2026/skrip.png', '<?php echo 1;');

        foreach (['pindaian-surat-masuk/2026/palsu.pdf', 'pindaian-surat-masuk/2026/skrip.png'] as $path) {
            try {
                $this->service()->catat($this->petugas, $this->data(['pindaian' => $path]));
                $this->fail('Seharusnya ditolak.');
            } catch (ValidationException $galat) {
                $this->assertArrayHasKey('pindaian', $galat->errors());
            }
        }
    }

    public function test_pindaian_lima_megabyte_lebih_ditolak_dan_empat_megabyte_diterima(): void
    {
        Storage::disk('local')->put('pindaian-surat-masuk/2026/besar.pdf', '%PDF-1.4'.str_repeat('0', 5 * 1024 * 1024));
        Storage::disk('local')->put('pindaian-surat-masuk/2026/sedang.pdf', '%PDF-1.4'.str_repeat('0', 4 * 1024 * 1024));

        try {
            $this->service()->catat($this->petugas, $this->data(['pindaian' => 'pindaian-surat-masuk/2026/besar.pdf']));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertArrayHasKey('pindaian', $galat->errors());
        }

        $surat = $this->service()->catat($this->petugas, $this->data(['pindaian' => 'pindaian-surat-masuk/2026/sedang.pdf']));

        $this->assertSame('pindaian-surat-masuk/2026/sedang.pdf', $surat->pindaian);
    }

    public function test_pindaian_png_dan_pdf_diterima_dan_pindaian_boleh_kosong(): void
    {
        Storage::disk('local')->put('pindaian-surat-masuk/2026/a.png', (string) base64_decode(self::PNG));
        $pdf = $this->simpanPdf('pindaian-surat-masuk/2026/b.pdf');

        $kosong = $this->service()->catat($this->petugas, $this->data());
        $png = $this->service()->catat($this->petugas, $this->data(['pindaian' => 'pindaian-surat-masuk/2026/a.png']));
        $berkas = $this->service()->catat($this->petugas, $this->data(['pindaian' => $pdf]));

        $this->assertNull($kosong->pindaian);
        $this->assertSame('pindaian-surat-masuk/2026/a.png', $png->pindaian);
        $this->assertSame($pdf, $berkas->pindaian);
    }

    public function test_pindaian_milik_surat_lain_tidak_boleh_dipakai(): void
    {
        $path = $this->simpanPdf('pindaian-surat-masuk/2026/a.pdf');
        $this->service()->catat($this->petugas, $this->data(['pindaian' => $path]));

        try {
            $this->service()->catat($this->petugas, $this->data(['pindaian' => $path]));
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertArrayHasKey('pindaian', $galat->errors());
        }

        $this->assertSame(1, SuratMasuk::query()->count());
    }

    public function test_ganti_pindaian_menghapus_berkas_lama_di_folder_sendiri(): void
    {
        $lama = $this->simpanPdf('pindaian-surat-masuk/2026/lama.pdf');
        $baru = $this->simpanPdf('pindaian-surat-masuk/2026/baru.pdf');
        $surat = $this->service()->catat($this->petugas, $this->data(['pindaian' => $lama]));

        $hasil = $this->service()->gantiPindaian($this->petugas, $surat, $baru);

        $this->assertSame($baru, $hasil->fresh()->pindaian);
        Storage::disk('local')->assertMissing($lama);
        Storage::disk('local')->assertExists($baru);

        $log = Activity::query()->where('event', 'surat_masuk_pindaian_diganti')->sole();
        $this->assertSame(['id' => $surat->id, 'nomor_agenda' => '2026/1'], $log->properties->toArray());
    }

    public function test_ganti_pindaian_dengan_null_melepas_dan_menghapus_berkas(): void
    {
        $lama = $this->simpanPdf('pindaian-surat-masuk/2026/lama.pdf');
        $surat = $this->service()->catat($this->petugas, $this->data(['pindaian' => $lama]));

        $this->service()->gantiPindaian($this->petugas, $surat, null);

        $this->assertNull($surat->fresh()->pindaian);
        Storage::disk('local')->assertMissing($lama);
    }

    public function test_ganti_pindaian_tidak_menghapus_berkas_lama_di_luar_folder_sendiri(): void
    {
        $this->simpanPdf('foto-pengguna/orang.pdf');
        $baru = $this->simpanPdf('pindaian-surat-masuk/2026/baru.pdf');
        $surat = SuratMasuk::factory()->create(['pindaian' => 'foto-pengguna/orang.pdf', 'dicatat_oleh' => $this->petugas->id]);

        $this->service()->gantiPindaian($this->petugas, $surat, $baru);

        Storage::disk('local')->assertExists('foto-pengguna/orang.pdf');
        $this->assertSame($baru, $surat->fresh()->pindaian);
    }

    public function test_folder_unggahan_untuk_tahun_ada_di_folder_milik_service(): void
    {
        $this->assertSame('pindaian-surat-masuk/2026', $this->service()->folderUntukTahun(2026));
        $this->assertSame('pindaian-surat-masuk/0999', $this->service()->folderUntukTahun(999));
    }

    public function test_unggahan_tak_terpakai_dibuang_hanya_di_folder_sendiri_dan_bila_tak_dipakai_surat(): void
    {
        $yatim = $this->simpanPdf('pindaian-surat-masuk/2026/yatim.pdf');
        $dipakai = $this->simpanPdf('pindaian-surat-masuk/2026/dipakai.pdf');
        $luar = $this->simpanPdf('foto-pengguna/orang.pdf');
        $this->service()->catat($this->petugas, $this->data(['pindaian' => $dipakai]));

        $this->service()->buangUnggahanTakTerpakai($yatim);
        $this->service()->buangUnggahanTakTerpakai($dipakai);
        $this->service()->buangUnggahanTakTerpakai($luar);
        $this->service()->buangUnggahanTakTerpakai('pindaian-surat-masuk/2026/../../foto-pengguna/orang.pdf');
        $this->service()->buangUnggahanTakTerpakai(null);

        Storage::disk('local')->assertMissing($yatim);
        Storage::disk('local')->assertExists($dipakai);
        Storage::disk('local')->assertExists($luar);
    }

    public function test_ganti_pindaian_tak_sah_tidak_menghapus_berkas_lama(): void
    {
        $lama = $this->simpanPdf('pindaian-surat-masuk/2026/lama.pdf');
        $surat = $this->service()->catat($this->petugas, $this->data(['pindaian' => $lama]));

        try {
            $this->service()->gantiPindaian($this->petugas, $surat, 'foto-pengguna/lain.pdf');
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->assertSame($lama, $surat->fresh()->pindaian);
        Storage::disk('local')->assertExists($lama);
    }

    public function test_nomor_hp_hanya_angka_dengan_plus_opsional_enam_sampai_dua_puluh_karakter(): void
    {
        foreach (['abc12345', '12345', '0812 3456 7890', '+62-812', '+', '0812345678901234567890', '081234x6789'] as $hp) {
            try {
                $this->service()->catat($this->petugas, $this->data(['pengantar_hp' => $hp]));
                $this->fail("Seharusnya ditolak: {$hp}");
            } catch (ValidationException $galat) {
                $this->assertArrayHasKey('pengantar_hp', $galat->errors(), $hp);
            }
        }

        foreach (['081234567890', '+6281234567890', '123456', '12345678901234567890'] as $hp) {
            $this->assertSame($hp, $this->service()->catat($this->petugas, $this->data(['pengantar_hp' => $hp]))->pengantar_hp);
        }
    }

    public function test_kolom_wajib_dan_batas_panjang(): void
    {
        $tidakSah = [
            'instansi_pengirim' => '',
            'nomor_surat' => '  ',
            'hal' => str_repeat('h', 256),
            'tanggal_terima' => 'kemarin',
            'tanggal_surat' => '',
            'sifat' => 'sangat-rahasia',
        ];

        foreach ($tidakSah as $kolom => $nilai) {
            try {
                $this->service()->catat($this->petugas, $this->data([$kolom => $nilai]));
                $this->fail("Seharusnya ditolak: {$kolom}");
            } catch (ValidationException $galat) {
                $this->assertArrayHasKey($kolom, $galat->errors());
            }
        }

        $this->assertSame(0, SuratMasuk::query()->count());
        $this->assertSame(0, DB::table('penghitung_nomor_surat')->where('jenis', 'masuk')->sum('terakhir'));
    }

    public function test_sifat_rahasia_boleh_untuk_surat_masuk_dan_kolom_opsional_kosong_menjadi_null(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data([
            'sifat' => 'rahasia',
            'pengantar_nama' => '  ',
            'nomor_paket' => '',
            'penerima_nama' => ' Bu Sekretaris ',
        ]));

        $this->assertSame('rahasia', $surat->sifat->value);
        $this->assertNull($surat->pengantar_nama);
        $this->assertNull($surat->nomor_paket);
        $this->assertSame('Bu Sekretaris', $surat->penerima_nama);
    }

    public function test_hanya_petugas_yang_boleh_mencatat_mengoreksi_membatalkan_dan_mengganti_pindaian(): void
    {
        $surat = $this->service()->catat($this->petugas, $this->data());
        $path = $this->simpanPdf('pindaian-surat-masuk/2026/a.pdf');
        $guruBiasa = Ptk::factory()->create()->user;

        $bukanPetugas = [
            User::factory()->operator()->create(),
            User::factory()->superAdmin()->create(),
            $this->kepala->user,
            $guruBiasa,
        ];

        foreach ($bukanPetugas as $akun) {
            foreach ([
                fn () => $this->service()->catat($akun, $this->data()),
                fn () => $this->service()->koreksi($akun, $surat, $this->data(['hal' => 'Lain'])),
                fn () => $this->service()->batal($akun, $surat, 'Salah catat'),
                fn () => $this->service()->gantiPindaian($akun, $surat, $path),
            ] as $panggil) {
                try {
                    $panggil();
                    $this->fail('Seharusnya ditolak.');
                } catch (AuthorizationException) {
                    $this->assertTrue(true);
                }
            }
        }

        $this->assertSame(1, SuratMasuk::query()->count());
        $baris = $surat->fresh();
        $this->assertNotSame('Lain', $baris->hal);
        $this->assertNull($baris->dibatalkan_pada);
        $this->assertNull($baris->pindaian);
    }

    public function test_path_pindaian_untuk_disajikan_hanya_bila_di_folder_sendiri_dan_ada_di_disk(): void
    {
        $path = $this->simpanPdf('pindaian-surat-masuk/2026/a.pdf');
        $surat = $this->service()->catat($this->petugas, $this->data(['pindaian' => $path]));
        $tanpa = $this->service()->catat($this->petugas, $this->data());
        $luar = SuratMasuk::factory()->create(['pindaian' => 'pindaian-surat-masuk/2026/../../.env', 'dicatat_oleh' => $this->petugas->id]);
        $hilang = SuratMasuk::factory()->create(['pindaian' => 'pindaian-surat-masuk/2026/hilang.pdf', 'dicatat_oleh' => $this->petugas->id]);

        $this->assertSame($path, $this->service()->pathPindaianUntukDisajikan($surat));
        $this->assertNull($this->service()->pathPindaianUntukDisajikan($tanpa));
        $this->assertNull($this->service()->pathPindaianUntukDisajikan($luar));
        $this->assertNull($this->service()->pathPindaianUntukDisajikan($hilang));
    }

    public function test_mime_pindaian_dibaca_dari_isi_berkas_dan_hanya_untuk_tipe_yang_diizinkan(): void
    {
        $pdf = $this->simpanPdf('pindaian-surat-masuk/2026/a.pdf');
        Storage::disk('local')->put('pindaian-surat-masuk/2026/b.pdf', (string) base64_decode(self::PNG));
        Storage::disk('local')->put('pindaian-surat-masuk/2026/c.pdf', 'teks biasa');

        $this->assertSame('application/pdf', $this->service()->mimePindaian($pdf));
        $this->assertSame('image/png', $this->service()->mimePindaian('pindaian-surat-masuk/2026/b.pdf'));
        $this->assertNull($this->service()->mimePindaian('pindaian-surat-masuk/2026/c.pdf'));
        $this->assertNull($this->service()->mimePindaian('pindaian-surat-masuk/2026/hilang.pdf'));
        $this->assertNull($this->service()->mimePindaian('../.env'));
    }

    public function test_catat_yang_gagal_di_tengah_tidak_menghabiskan_nomor_agenda(): void
    {
        try {
            $this->service()->catat($this->petugas, $this->data(['hal' => '']));
        } catch (ValidationException) {
            // diharapkan
        }

        $this->assertSame(1, $this->service()->catat($this->petugas, $this->data())->urut);
    }

    private function service(): SuratMasukService
    {
        return app(SuratMasukService::class);
    }

    /**
     * @param  array<string, mixed>  $ubah
     * @return array<string, mixed>
     */
    private function data(array $ubah = []): array
    {
        return array_merge([
            'tanggal_terima' => '2026-01-15',
            'nomor_surat' => '800/001/DIKBUD/2026',
            'tanggal_surat' => '2026-01-10',
            'instansi_pengirim' => 'Dinas Pendidikan Provinsi',
            'hal' => 'Undangan rapat koordinasi',
            'sifat' => 'biasa',
        ], $ubah);
    }

    private function simpanPdf(string $path): string
    {
        Storage::disk('local')->put($path, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");

        return $path;
    }
}
