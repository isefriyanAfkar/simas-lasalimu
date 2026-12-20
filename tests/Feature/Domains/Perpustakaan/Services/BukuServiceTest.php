<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisBuku;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\BukuService;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * P-20 (isian buku), P-21 (total hanya lewat catat ulang), P-22 (nonaktif
 * atau hapus), hanya oleh Petugas Perpustakaan (P-1).
 */
class BukuServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_petugas_menambah_buku_dengan_total_dan_waktu_pencatatan(): void
    {
        CarbonImmutable::setTestNow('2026-12-21 09:30:00');
        $mapel = MataPelajaran::factory()->create();

        $buku = $this->service()->tambah($this->petugas(), [
            'judul' => '  Matematika Kelas X  ',
            'pengarang' => 'Tim Penulis',
            'penerbit' => 'Kemendikbud',
            'tahun_terbit' => 2021,
            'jenis' => JenisBuku::PaketSiswa->value,
            'mata_pelajaran_id' => $mapel->getKey(),
            'tingkat' => Tingkat::X->value,
            'jumlah_total' => 40,
            'keterangan' => 'Kurikulum Merdeka',
        ]);

        $this->assertSame('Matematika Kelas X', $buku->judul);
        $this->assertSame(JenisBuku::PaketSiswa, $buku->jenis);
        $this->assertSame(Tingkat::X, $buku->tingkat);
        $this->assertSame(40, $buku->jumlah_total);
        $this->assertSame(0, $buku->revisi_total);
        $this->assertTrue($buku->aktif);
        $this->assertSame('2026-12-21 09:30:00', $buku->total_dicatat_pada->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('buku', ['judul' => 'Matematika Kelas X', 'jumlah_total' => 40]);
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::BukuDitambah->value)->count());
    }

    public function test_isian_wajib_dan_batas_ditolak(): void
    {
        $mapelNonaktif = MataPelajaran::factory()->nonaktif()->create();
        $dasar = ['judul' => 'Fisika', 'jenis' => 'umum', 'jumlah_total' => 5];

        $kasus = [
            'judul kosong' => [['judul' => '  '], 'judul'],
            'judul terlalu panjang' => [['judul' => str_repeat('a', 256)], 'judul'],
            'jenis tidak dikenal' => [['jenis' => 'komik'], 'jenis'],
            'total negatif' => [['jumlah_total' => -1], 'jumlah_total'],
            'total bukan angka' => [['jumlah_total' => 'banyak'], 'jumlah_total'],
            'total tanpa isi' => [['jumlah_total' => null], 'jumlah_total'],
            'tingkat tidak dikenal' => [['tingkat' => 99], 'tingkat'],
            'tahun terbit terlalu tua' => [['tahun_terbit' => 999], 'tahun_terbit'],
            'mapel nonaktif' => [['mata_pelajaran_id' => $mapelNonaktif->getKey()], 'mata_pelajaran_id'],
            'mapel tidak ada' => [['mata_pelajaran_id' => 999999], 'mata_pelajaran_id'],
        ];

        foreach ($kasus as $nama => [$ubah, $kolom]) {
            try {
                $this->service()->tambah($this->petugas(), [...$dasar, ...$ubah]);
                $this->fail("{$nama}: seharusnya ditolak.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($kolom, $e->errors(), $nama);
            }
        }

        $this->assertSame(0, Buku::query()->count());
    }

    public function test_hanya_petugas_yang_boleh_menulis(): void
    {
        $this->petugas();
        $buku = Buku::factory()->create();
        $bukanPetugas = [
            User::factory()->operator()->create(),
            User::factory()->superAdmin()->create(),
            Ptk::factory()->create()->user,
            Ptk::factory()->tendik()->create()->user,
        ];

        foreach ($bukanPetugas as $pelaku) {
            foreach ([
                fn () => $this->service()->tambah($pelaku, ['judul' => 'X', 'jenis' => 'umum', 'jumlah_total' => 1]),
                fn () => $this->service()->ubah($pelaku, $buku, ['judul' => 'Y', 'jenis' => 'umum']),
                fn () => $this->service()->catatUlangTotal($pelaku, $buku, 3),
                fn () => $this->service()->nonaktifkan($pelaku, $buku),
                fn () => $this->service()->aktifkan($pelaku, $buku),
                fn () => $this->service()->hapus($pelaku, $buku),
            ] as $aksi) {
                try {
                    $aksi();
                    $this->fail('Seharusnya ditolak.');
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        $this->assertSame(1, Buku::query()->count());
        $this->assertSame($buku->judul, $buku->refresh()->judul);
    }

    public function test_ubah_mengganti_isian_tetapi_tidak_total(): void
    {
        $buku = Buku::factory()->total(10)->create(['judul' => 'Lama']);

        $hasil = $this->service()->ubah($this->petugas(), $buku, [
            'judul' => 'Baru',
            'jenis' => 'fiksi',
            'jumlah_total' => 99,
        ]);

        $this->assertSame('Baru', $hasil->judul);
        $this->assertSame(JenisBuku::Fiksi, $hasil->jenis);
        $this->assertSame(10, $buku->refresh()->jumlah_total);
        $this->assertSame(0, $buku->revisi_total);
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::BukuDiubah->value)->count());
    }

    public function test_ubah_tanpa_perubahan_tidak_mencatat_log(): void
    {
        $buku = Buku::factory()->create(['judul' => 'Tetap', 'jenis' => JenisBuku::Umum]);

        $this->service()->ubah($this->petugas(), $buku, ['judul' => 'Tetap', 'jenis' => 'umum']);

        $this->assertSame(0, Activity::query()->where('event', AksiPerpustakaan::BukuDiubah->value)->count());
    }

    public function test_catat_ulang_total_mengganti_angka_menaikkan_revisi_dan_mencatat_log(): void
    {
        CarbonImmutable::setTestNow('2026-12-21 10:00:00');
        $buku = Buku::factory()->total(10)->create(['total_dicatat_pada' => '2026-12-01 08:00:00']);

        $hasil = $this->service()->catatUlangTotal($this->petugas(), $buku, 7);

        $this->assertSame(7, $hasil->jumlah_total);
        $this->assertSame(1, $hasil->revisi_total);
        $this->assertSame('2026-12-21 10:00:00', $hasil->total_dicatat_pada->format('Y-m-d H:i:s'));

        $log = Activity::query()->where('event', AksiPerpustakaan::BukuTotalDicatatUlang->value)->sole();
        $this->assertSame(10, $log->attribute_changes['old']['jumlah_total']);
        $this->assertSame(7, $log->attribute_changes['attributes']['jumlah_total']);
    }

    public function test_waktu_pencatatan_total_memakai_zona_waktu_sekolah(): void
    {
        config(['app.timezone' => 'Asia/Jayapura']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 02:30:00', 'UTC'));

        $baru = $this->service()->tambah($this->petugas(), ['judul' => 'Fisika', 'jenis' => JenisBuku::Umum->value, 'jumlah_total' => 5]);
        $this->assertSame('2026-12-21 11:30:00', $baru->total_dicatat_pada->format('Y-m-d H:i:s'));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 03:00:00', 'UTC'));
        $hasil = $this->service()->catatUlangTotal($this->petugas(), $baru, 4);
        $this->assertSame('2026-12-21 12:00:00', $hasil->total_dicatat_pada->format('Y-m-d H:i:s'));
    }

    public function test_batas_tahun_terbit_mengikuti_tahun_di_zona_waktu_sekolah(): void
    {
        config(['app.timezone' => 'Asia/Jayapura']);
        // 31 Des 2026 23.30 di zona proses (WITA), tetapi sudah 1 Jan 2027 00.30 WIT di sekolah.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31 15:30:00', 'UTC'));

        $diterima = $this->service()->tambah($this->petugas(), ['judul' => 'Terbitan Baru', 'jenis' => JenisBuku::Umum->value, 'jumlah_total' => 1, 'tahun_terbit' => 2028]);
        $this->assertSame(2028, $diterima->tahun_terbit);

        $this->expectException(ValidationException::class);
        $this->service()->tambah($this->petugas(), ['judul' => 'Terlalu Baru', 'jenis' => JenisBuku::Umum->value, 'jumlah_total' => 1, 'tahun_terbit' => 2029]);
    }

    public function test_catat_ulang_dengan_angka_sama_tetap_menaikkan_revisi(): void
    {
        $buku = Buku::factory()->total(10)->create();

        $this->service()->catatUlangTotal($this->petugas(), $buku, 10);
        $this->service()->catatUlangTotal($this->petugas(), $buku, 10);

        $this->assertSame(2, $buku->refresh()->revisi_total);
    }

    public function test_catat_ulang_menolak_angka_negatif(): void
    {
        $buku = Buku::factory()->total(10)->create();

        $this->expectException(ValidationException::class);

        try {
            $this->service()->catatUlangTotal($this->petugas(), $buku, -1);
        } finally {
            $this->assertSame(10, $buku->refresh()->jumlah_total);
            $this->assertSame(0, $buku->revisi_total);
        }
    }

    public function test_nonaktifkan_dan_aktifkan_idempoten_dan_dicatat(): void
    {
        $buku = Buku::factory()->create();
        $petugas = $this->petugas();

        $this->assertFalse($this->service()->nonaktifkan($petugas, $buku)->aktif);
        $this->service()->nonaktifkan($petugas, $buku);
        $this->assertTrue($this->service()->aktifkan($petugas, $buku)->aktif);
        $this->service()->aktifkan($petugas, $buku);

        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::BukuDinonaktifkan->value)->count());
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::BukuDiaktifkan->value)->count());
    }

    public function test_buku_tanpa_pinjaman_boleh_dihapus_dan_dicatat(): void
    {
        $buku = Buku::factory()->create(['judul' => 'Salah ketik']);

        $this->service()->hapus($this->petugas(), $buku);

        $this->assertDatabaseMissing('buku', ['id' => $buku->getKey()]);
        $log = Activity::query()->where('event', AksiPerpustakaan::BukuDihapus->value)->sole();
        $this->assertSame('Salah ketik', $log->attribute_changes['old']['judul']);
    }

    public function test_buku_yang_pernah_dipinjam_tidak_dihapus_hanya_dinonaktifkan(): void
    {
        $buku = Buku::factory()->create();
        Pinjaman::factory()->for($buku)->kembali()->create();

        try {
            $this->service()->hapus($this->petugas(), $buku);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sudah dipakai oleh 1 pinjaman', $e->errors()['buku'][0]);
            $this->assertStringContainsString('nonaktifkan', $e->errors()['buku'][0]);
        }

        $this->assertDatabaseHas('buku', ['id' => $buku->getKey()]);
    }

    public function test_pilihan_mapel_hanya_yang_aktif_dan_pilihan_tingkat_memuat_label(): void
    {
        $aktif = MataPelajaran::factory()->create(['nama' => 'Biologi']);
        $nonaktif = MataPelajaran::factory()->nonaktif()->create();

        $mapel = $this->service()->pilihanMapel();

        $this->assertSame('Biologi', $mapel[(int) $aktif->getKey()]);
        $this->assertArrayNotHasKey((int) $nonaktif->getKey(), $mapel);
        $this->assertSame('X', $this->service()->pilihanTingkat()[Tingkat::X->value]);
    }

    private function service(): BukuService
    {
        return app(BukuService::class);
    }

    private function petugas(): User
    {
        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [...$pengaturan->petugas_ptk_ids, (int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        return $tendik->user;
    }
}
