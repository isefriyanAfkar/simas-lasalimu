<?php

namespace Tests\Feature\Domains\BukuTamu\Services;

use App\Domains\BukuTamu\Enums\GolonganTamu;
use App\Domains\BukuTamu\Enums\JenisTamu;
use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\BukuTamu\Services\CetakBukuTamu;
use App\Domains\BukuTamu\Services\PengaturanBukuTamuService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Aturan penyimpanan buku tamu: golongan, jenis tidak dikenal, orang tua,
 * rombongan, kiriman ganda, penutupan, golongan dan tanda sampah oleh
 * operator, dan log tanpa isi formulir.
 */
class BukuTamuServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');
    }

    public function test_golongan_diturunkan_dari_jenis_dan_waktu_dari_server(): void
    {
        foreach (['dinas' => 'khusus', 'instansi' => 'umum', 'lainnya' => 'umum'] as $jenis => $golongan) {
            $this->layanan()->catat($this->isian(['jenis' => $jenis, 'nama' => "Tamu {$jenis}", 'golongan' => 'khusus', 'tanggal' => '2000-01-01', 'waktu' => '2000-01-01 00:00:00']));

            $tamu = Tamu::query()->where('nama', "Tamu {$jenis}")->firstOrFail();
            $this->assertSame(GolonganTamu::from($golongan), $tamu->golongan, $jenis);
            $this->assertSame('2026-12-21', $tamu->tanggal->toDateString());
            $this->assertSame('08:00', $tamu->waktu->format('H:i'));
        }
    }

    public function test_orang_tua_mengisi_nama_siswa_dan_kelas_bebas_tanpa_asal(): void
    {
        $this->layanan()->catat($this->isian(['jenis' => 'orang_tua', 'asal' => 'diabaikan', 'nama_siswa' => 'Siswa Tidak Ada', 'kelas' => 'Z-99']));

        $tamu = Tamu::query()->firstOrFail();
        $this->assertNull($tamu->asal);
        $this->assertSame('Wali dari Siswa Tidak Ada (Z-99)', $tamu->asalTampil());
        $this->assertSame(GolonganTamu::Umum, $tamu->golongan);
    }

    public function test_rombongan_bawaan_satu_orang_dan_bisa_lebih_dengan_nama_anggota(): void
    {
        $this->layanan()->catat($this->isian(['nama' => 'Sendiri', 'jumlah_orang' => null]));
        $this->layanan()->catat($this->isian(['nama' => 'Ketua', 'jumlah_orang' => '12', 'nama_anggota' => "Ani\r\nBudi"]));

        $this->assertSame(1, Tamu::query()->where('nama', 'Sendiri')->value('jumlah_orang'));
        $ketua = Tamu::query()->where('nama', 'Ketua')->firstOrFail();
        $this->assertSame(12, $ketua->jumlah_orang);
        $this->assertSame("Ani\nBudi", $ketua->nama_anggota);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function isianDitolak(): array
    {
        return [
            'jenis tidak dikenal' => [['jenis' => 'pejabat'], 'jenis'],
            'jenis huruf besar' => [['jenis' => 'DINAS'], 'jenis'],
            'jenis kosong' => [['jenis' => ''], 'jenis'],
            'jenis array' => [['jenis' => ['dinas']], 'jenis'],
            'nama kosong' => [['nama' => '   '], 'nama'],
            'nama array' => [['nama' => ['x']], 'nama'],
            'nama terlalu panjang' => [['nama' => str_repeat('a', 101)], 'nama'],
            'nama bukan UTF-8' => [['nama' => "Budi\xC3\x28"], 'nama'],
            'keperluan terlalu panjang' => [['keperluan' => str_repeat('a', 501)], 'keperluan'],
            'saran terlalu panjang' => [['saran' => str_repeat('a', 1001)], 'saran'],
            'nomor HP bukan angka' => [['nomor_hp' => 'hubungi saya'], 'nomor_hp'],
            'jumlah nol' => [['jumlah_orang' => '0'], 'jumlah_orang'],
            'jumlah terlalu banyak' => [['jumlah_orang' => '201'], 'jumlah_orang'],
            'jumlah bukan angka' => [['jumlah_orang' => 'banyak'], 'jumlah_orang'],
            'asal kosong' => [['asal' => ''], 'asal'],
            'orang tua tanpa nama siswa' => [['jenis' => 'orang_tua', 'kelas' => 'X-1'], 'nama_siswa'],
            'orang tua tanpa kelas' => [['jenis' => 'orang_tua', 'nama_siswa' => 'Ani'], 'kelas'],
        ];
    }

    /**
     * @param  array<string, mixed>  $perubahan
     */
    #[DataProvider('isianDitolak')]
    public function test_isian_tidak_sah_ditolak_pada_kolomnya_dan_tidak_disimpan(array $perubahan, string $kolom): void
    {
        try {
            $this->layanan()->catat($this->isian($perubahan));
            $this->fail('Isian seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($kolom, $exception->errors());
        }

        $this->assertSame(0, Tamu::query()->count());
    }

    public function test_isian_bergaya_sql_injection_dan_html_disimpan_apa_adanya_sebagai_teks(): void
    {
        $sql = "' OR 1=1; DROP TABLE buku_tamu; --";
        $html = '<script>alert("x")</script>';

        $this->layanan()->catat($this->isian(['nama' => $sql, 'keperluan' => $html]));

        $tamu = Tamu::query()->firstOrFail();
        $this->assertSame($sql, $tamu->nama);
        $this->assertSame($html, $tamu->keperluan);
    }

    public function test_karakter_kendali_dibuang(): void
    {
        $this->layanan()->catat($this->isian(['nama' => "Bu\0di\x07"]));

        $this->assertSame('Budi', Tamu::query()->value('nama'));
    }

    public function test_kiriman_ganda_dalam_sepuluh_menit_tidak_disimpan_dua_kali(): void
    {
        $this->assertTrue($this->layanan()->catat($this->isian()));
        $this->travelTo('2026-12-21 08:09:59');
        $this->assertFalse($this->layanan()->catat($this->isian(['nama' => '  RINA WATI  '])));
        $this->assertSame(1, Tamu::query()->count());

        $this->travelTo('2026-12-21 08:10:00');
        $this->assertTrue($this->layanan()->catat($this->isian()));
        $this->assertSame(2, Tamu::query()->count());
    }

    public function test_isian_berbeda_tidak_dianggap_ganda(): void
    {
        $this->assertTrue($this->layanan()->catat($this->isian()));
        $this->assertTrue($this->layanan()->catat($this->isian(['keperluan' => 'Keperluan lain'])));
        $this->assertSame(2, Tamu::query()->count());
    }

    public function test_pemeriksaan_ganda_mengunci_baris_kunci_sebelum_menyimpan(): void
    {
        $kueri = [];
        DB::listen(function ($peristiwa) use (&$kueri): void {
            $kueri[] = strtolower($peristiwa->sql);
        });

        $this->layanan()->catat($this->isian());

        $kunci = null;
        $simpan = null;
        foreach ($kueri as $urutan => $sql) {
            if ($kunci === null && str_contains($sql, 'kunci_kiriman_tamu') && str_contains($sql, 'for update')) {
                $kunci = $urutan;
            }
            if ($simpan === null && str_starts_with($sql, 'insert into `buku_tamu`')) {
                $simpan = $urutan;
            }
        }

        $this->assertNotNull($kunci, 'Baris kunci tidak dikunci dengan for update.');
        $this->assertNotNull($simpan);
        $this->assertLessThan($simpan, $kunci);
    }

    public function test_formulir_ditutup_menolak_penyimpanan(): void
    {
        $this->tutup();

        $this->expectException(ValidationException::class);
        $this->layanan()->catat($this->isian());
    }

    public function test_hanya_operator_dan_super_admin_yang_membuka_dan_menutup_formulir(): void
    {
        $pengaturan = app(PengaturanBukuTamuService::class);

        foreach ([Ptk::factory()->create()->user, $this->kepalaSekolah()->user, User::factory()->create()] as $akun) {
            try {
                $pengaturan->aturFormulir($akun, false);
                $this->fail('Seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->assertTrue(app(PengaturanBukuTamu::class)->refresh()->formulir_dibuka);
            }
        }

        $pengaturan->aturFormulir(User::factory()->superAdmin()->create(), false);
        $this->assertFalse($this->layanan()->formulirDibuka());
        $pengaturan->aturFormulir(User::factory()->operator()->create(), true);
        $this->assertTrue($this->layanan()->formulirDibuka());
        $this->assertSame(2, Activity::query()->where('log_name', BukuTamuService::LOG_NAME)->count());
    }

    public function test_operator_mengubah_golongan_dan_tercatat_tanpa_isi_formulir(): void
    {
        $operator = User::factory()->operator()->create();
        $tamu = Tamu::factory()->create(['nama' => 'Nama Rahasia', 'nomor_hp' => '081234567890']);

        $this->layanan()->ubahGolongan($operator, $tamu, 'khusus');

        $this->assertSame(GolonganTamu::Khusus, $tamu->refresh()->golongan);
        $log = Activity::query()->where('log_name', BukuTamuService::LOG_NAME)->firstOrFail();
        $this->assertSame('golongan_tamu_diubah', $log->event);
        $this->assertStringNotContainsString('Nama Rahasia', json_encode($log->toArray()));
        $this->assertStringNotContainsString('081234567890', json_encode($log->toArray()));
    }

    public function test_golongan_tidak_dikenal_ditolak_dan_tidak_berubah(): void
    {
        $tamu = Tamu::factory()->create();

        try {
            $this->layanan()->ubahGolongan(User::factory()->operator()->create(), $tamu, 'vip');
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('golongan', $exception->errors());
        }

        $this->assertSame(GolonganTamu::Umum, $tamu->refresh()->golongan);
    }

    public function test_operator_menandai_dan_membatalkan_sampah_tercatat_sekali_tiap_perubahan(): void
    {
        $operator = User::factory()->operator()->create();
        $tamu = Tamu::factory()->create();

        $this->layanan()->tandaiSampah($operator, $tamu);
        $this->layanan()->tandaiSampah($operator, $tamu);
        $this->assertTrue($tamu->refresh()->adalahSampah());
        $this->assertSame($operator->getKey(), $tamu->ditandai_sampah_oleh);

        $this->layanan()->batalTandaSampah($operator, $tamu);
        $this->assertFalse($tamu->refresh()->adalahSampah());
        $this->assertNull($tamu->ditandai_sampah_oleh);
        $this->assertSame(1, Tamu::query()->count());
        $this->assertSame(
            ['tamu_ditandai_sampah', 'tanda_sampah_tamu_dibatalkan'],
            Activity::query()->where('log_name', BukuTamuService::LOG_NAME)->orderBy('id')->pluck('event')->all(),
        );
    }

    public function test_kepala_sekolah_guru_dan_siswa_tidak_boleh_mengubah_data(): void
    {
        $tamu = Tamu::factory()->create();

        foreach ([$this->kepalaSekolah()->user, Ptk::factory()->create()->user, User::factory()->create()] as $akun) {
            foreach ([
                fn () => $this->layanan()->ubahGolongan($akun, $tamu, 'khusus'),
                fn () => $this->layanan()->tandaiSampah($akun, $tamu),
                fn () => $this->layanan()->batalTandaSampah($akun, $tamu),
            ] as $aksi) {
                try {
                    $aksi();
                    $this->fail('Seharusnya ditolak.');
                } catch (AuthorizationException) {
                    $this->assertSame(GolonganTamu::Umum, $tamu->refresh()->golongan);
                    $this->assertFalse($tamu->adalahSampah());
                }
            }
        }
    }

    public function test_daftar_di_pdf_rekap_dibatasi_dengan_catatan_sementara_angka_tetap_lengkap(): void
    {
        $operator = User::factory()->superAdmin()->create();
        Tamu::factory()->pada('2026-12-01')->create(['keperluan' => str_repeat('k', 151)]);
        Tamu::factory()->count(299)->pada('2026-12-02')->create();

        $pas = app(CetakBukuTamu::class)->htmlRekap($operator, 2026, 12);
        $this->assertStringContainsString(str_repeat('k', 150).'…', $pas);
        $this->assertStringNotContainsString(str_repeat('k', 151), $pas);
        $this->assertStringNotContainsString('tidak dimuat', $pas);

        Tamu::factory()->pada('2026-12-03')->create(['nama' => 'Tamu Terakhir']);
        Tamu::factory()->pada('2026-12-04')->create();

        $lebih = app(CetakBukuTamu::class)->htmlRekap($operator, 2026, 12);
        $this->assertStringNotContainsString('Tamu Terakhir', $lebih);
        $this->assertStringContainsString('2 tamu lainnya tidak dimuat', $lebih);
        $this->assertStringContainsString('<th class="angka">302</th>', $lebih);
    }

    private function layanan(): BukuTamuService
    {
        return app(BukuTamuService::class);
    }

    private function tutup(): void
    {
        $pengaturan = app(PengaturanBukuTamu::class);
        $pengaturan->formulir_dibuka = false;
        $pengaturan->save();
    }

    private function kepalaSekolah(): Ptk
    {
        $kepala = Ptk::factory()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $kepala->getKey();
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        return $kepala;
    }

    /**
     * @param  array<string, mixed>  $perubahan
     * @return array<string, mixed>
     */
    private function isian(array $perubahan = []): array
    {
        return array_merge([
            'jenis' => JenisTamu::Instansi->value,
            'nama' => 'Rina Wati',
            'asal' => 'Universitas Halu Oleo',
            'keperluan' => 'Observasi',
        ], $perubahan);
    }
}
