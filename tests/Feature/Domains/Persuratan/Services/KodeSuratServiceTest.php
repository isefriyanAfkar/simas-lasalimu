<?php

namespace Tests\Feature\Domains\Persuratan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\KodeSuratService;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * KodeSuratService: satu-satunya penulis kode klasifikasi surat.
 */
class KodeSuratServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $pelaku;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->pelaku = User::factory()->operator()->create();
    }

    public function test_tambah_menyimpan_kode_dan_nama_yang_dipangkas_dalam_keadaan_aktif(): void
    {
        $kode = $this->service()->tambah($this->pelaku, ['kode' => ' 421.3 ', 'nama' => '  Kurikulum  ']);

        $kode = $kode->fresh();
        $this->assertNotNull($kode);
        $this->assertSame('421.3', $kode->kode);
        $this->assertSame('Kurikulum', $kode->nama);
        $this->assertTrue($kode->aktif);
    }

    public function test_tambah_mengabaikan_status_dari_isian(): void
    {
        $kode = $this->service()->tambah($this->pelaku, ['kode' => '421.3', 'nama' => 'Kurikulum', 'aktif' => false]);

        $this->assertTrue($kode->fresh()->aktif);
    }

    public function test_tambah_dicatat_di_log_aktivitas(): void
    {
        $kode = $this->service()->tambah($this->pelaku, ['kode' => '421.3', 'nama' => 'Kurikulum']);

        $log = Activity::query()->where('event', 'kode_surat_ditambah')->sole();
        $this->assertTrue($log->causer->is($this->pelaku));
        $this->assertSame($kode->getKey(), $log->subject_id);
        $this->assertSame('421.3', $log->attribute_changes['attributes']['kode']);
    }

    public function test_kode_harus_unik_dengan_pesan_indonesia_yang_menyebut_pemiliknya(): void
    {
        KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);

        try {
            $this->service()->tambah($this->pelaku, ['kode' => '421.3', 'nama' => 'Lain']);
            $this->fail('Kode ganda seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sudah dipakai', $e->errors()['kode'][0]);
            $this->assertStringContainsString('Kurikulum', $e->errors()['kode'][0]);
        }

        $this->assertSame(1, KodeSurat::query()->count());
    }

    public function test_kode_yang_sama_dengan_kode_nonaktif_ditolak_dan_pesannya_menyebut_nonaktif(): void
    {
        KodeSurat::factory()->nonaktif()->create(['kode' => '421.3']);

        try {
            $this->service()->tambah($this->pelaku, ['kode' => '421.3', 'nama' => 'Lain']);
            $this->fail('Kode ganda seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('tidak aktif', $e->errors()['kode'][0]);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function isianTidakSah(): array
    {
        return [
            'kode kosong' => [['kode' => '  ', 'nama' => 'Kurikulum'], 'kode'],
            'kode memuat garis miring' => [['kode' => '421/3', 'nama' => 'Kurikulum'], 'kode'],
            'kode memuat huruf' => [['kode' => '421.A', 'nama' => 'Kurikulum'], 'kode'],
            'kode berakhir titik' => [['kode' => '421.', 'nama' => 'Kurikulum'], 'kode'],
            'kode berawal titik' => [['kode' => '.421', 'nama' => 'Kurikulum'], 'kode'],
            'kode dua titik berurutan' => [['kode' => '421..3', 'nama' => 'Kurikulum'], 'kode'],
            'kode memuat spasi di dalam' => [['kode' => '421 3', 'nama' => 'Kurikulum'], 'kode'],
            'kode lebih dari 20 karakter' => [['kode' => '1.2.3.4.5.6.7.8.9.0.1', 'nama' => 'Kurikulum'], 'kode'],
            'nama kosong' => [['kode' => '421.3', 'nama' => '   '], 'nama'],
            'nama lebih dari 150 karakter' => [['kode' => '421.3', 'nama' => str_repeat('a', 151)], 'nama'],
        ];
    }

    /**
     * @param  array{kode: string, nama: string}  $isian
     */
    #[DataProvider('isianTidakSah')]
    public function test_tambah_menolak_isian_tidak_sah(array $isian, string $kolom): void
    {
        try {
            $this->service()->tambah($this->pelaku, $isian);
            $this->fail('Isian tidak sah seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($kolom, $e->errors());
        }

        $this->assertSame(0, KodeSurat::query()->count());
    }

    public function test_kode_bertitik_dan_kode_tanpa_titik_sah(): void
    {
        $this->service()->tambah($this->pelaku, ['kode' => '800', 'nama' => 'Kepegawaian']);
        $this->service()->tambah($this->pelaku, ['kode' => '421.3.1', 'nama' => 'Rinci']);

        $this->assertSame(['421.3.1', '800'], KodeSurat::query()->orderBy('kode')->pluck('kode')->all());
    }

    public function test_ubah_nama_mengganti_nama_dan_mencatat_log(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Lama']);

        $this->service()->ubahNama($this->pelaku, $kode, '  Kurikulum dan Pembelajaran ');

        $this->assertSame('Kurikulum dan Pembelajaran', $kode->fresh()->nama);
        $log = Activity::query()->where('event', 'kode_surat_nama_diubah')->sole();
        $this->assertSame('Lama', $log->attribute_changes['old']['nama']);
        $this->assertSame('Kurikulum dan Pembelajaran', $log->attribute_changes['attributes']['nama']);
    }

    public function test_ubah_nama_menolak_nama_kosong(): void
    {
        $kode = KodeSurat::factory()->create(['nama' => 'Lama']);

        $this->expectException(ValidationException::class);

        try {
            $this->service()->ubahNama($this->pelaku, $kode, ' ');
        } finally {
            $this->assertSame('Lama', $kode->fresh()->nama);
        }
    }

    public function test_ubah_kode_mengganti_kode_dengan_aturan_yang_sama_dan_mencatat_log(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3']);
        KodeSurat::factory()->create(['kode' => '800']);

        $this->service()->ubahKode($this->pelaku, $kode, '421.4');

        $this->assertSame('421.4', $kode->fresh()->kode);
        $log = Activity::query()->where('event', 'kode_surat_kode_diubah')->sole();
        $this->assertSame('421.3', $log->attribute_changes['old']['kode']);
        $this->assertSame('421.4', $log->attribute_changes['attributes']['kode']);

        foreach (['800', '421/4'] as $tidakSah) {
            try {
                $this->service()->ubahKode($this->pelaku, $kode, $tidakSah);
                $this->fail("Kode {$tidakSah} seharusnya ditolak.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('kode', $e->errors());
            }
        }

        $this->assertSame('421.4', $kode->fresh()->kode);
    }

    public function test_ubah_kode_ke_kode_miliknya_sendiri_tidak_dianggap_ganda(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3']);

        $this->service()->ubahKode($this->pelaku, $kode, '421.3');

        $this->assertSame('421.3', $kode->fresh()->kode);
    }

    public function test_ubah_menulis_kode_dan_nama_sekaligus_dan_tidak_mengubah_apa_pun_bila_salah_satunya_ditolak(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Lama']);

        $this->service()->ubah($this->pelaku, $kode, ['kode' => '421.5', 'nama' => 'Baru']);

        $kode->refresh();
        $this->assertSame('421.5', $kode->kode);
        $this->assertSame('Baru', $kode->nama);

        try {
            $this->service()->ubah($this->pelaku, $kode, ['kode' => '421.6', 'nama' => ' ']);
            $this->fail('Nama kosong seharusnya ditolak.');
        } catch (ValidationException) {
            // diharapkan
        }

        $this->assertSame('421.5', $kode->fresh()->kode);

        try {
            $this->service()->ubah($this->pelaku, $kode, ['kode' => '421/6', 'nama' => 'Nama lain']);
            $this->fail('Kode salah seharusnya ditolak.');
        } catch (ValidationException) {
            // diharapkan
        }

        $this->assertSame('Baru', $kode->fresh()->nama);
    }

    public function test_nonaktifkan_dan_aktifkan_tercatat_di_log_dan_hanya_sekali_per_perubahan(): void
    {
        $kode = KodeSurat::factory()->create();

        $this->service()->nonaktifkan($this->pelaku, $kode);
        $this->service()->nonaktifkan($this->pelaku, $kode);
        $this->assertFalse($kode->fresh()->aktif);

        $this->service()->aktifkan($this->pelaku, $kode);
        $this->service()->aktifkan($this->pelaku, $kode);
        $this->assertTrue($kode->fresh()->aktif);

        $nonaktif = Activity::query()->where('event', 'kode_surat_dinonaktifkan')->sole();
        $this->assertTrue($nonaktif->causer->is($this->pelaku));
        $this->assertSame($kode->getKey(), $nonaktif->subject_id);
        $this->assertSame(1, Activity::query()->where('event', 'kode_surat_diaktifkan')->count());
    }

    public function test_hapus_menghapus_baris_dan_mencatat_kode_serta_nama_di_log(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);

        $this->service()->hapus($this->pelaku, $kode);

        $this->assertSame(0, KodeSurat::query()->count());
        $log = Activity::query()->where('event', 'kode_surat_dihapus')->sole();
        $this->assertSame('421.3', $log->attribute_changes['old']['kode']);
        $this->assertSame('Kurikulum', $log->attribute_changes['old']['nama']);
    }

    public function test_pilihan_aktif_hanya_memuat_kode_aktif_berformat_kode_dan_nama_terurut_menurut_kode(): void
    {
        $b = KodeSurat::factory()->create(['kode' => '800', 'nama' => 'Kepegawaian']);
        $a = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);
        KodeSurat::factory()->nonaktif()->create(['kode' => '100', 'nama' => 'Tidak dipakai']);

        $this->assertSame([
            $a->getKey() => '421.3 — Kurikulum',
            $b->getKey() => '800 — Kepegawaian',
        ], $this->service()->pilihanAktif());
    }

    public function test_ubah_kode_ditolak_bila_dipakai_surat_bernomor_dan_kode_tetap(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);
        SuratKeluar::factory()->bernomor(2026, 1, '421.3/001/I/2026', '2026-01-15')->create(['kode_surat_id' => $kode->getKey()]);

        try {
            $this->service()->ubahKode($this->pelaku, $kode, '421.4');
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertStringContainsString('sudah dipakai oleh 1 surat bernomor', $galat->errors()['kode'][0]);
        }

        $this->assertSame('421.3', $kode->fresh()->kode);
        $this->assertSame(0, Activity::query()->where('event', 'kode_surat_kode_diubah')->count());
    }

    public function test_ubah_menolak_perubahan_kode_pada_kode_yang_dipakai_surat_bernomor_dan_tidak_mengubah_nama(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);
        SuratKeluar::factory()->bernomor(2026, 1, '421.3/001/I/2026', '2026-01-15')->create(['kode_surat_id' => $kode->getKey()]);

        try {
            $this->service()->ubah($this->pelaku, $kode, ['kode' => '421.4', 'nama' => 'Nama baru']);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->assertSame('Kurikulum', $kode->fresh()->nama);
    }

    public function test_ubah_kode_boleh_bila_surat_pemakainya_belum_bernomor(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3']);
        SuratKeluar::factory()->create(['kode_surat_id' => $kode->getKey()]);

        $this->service()->ubahKode($this->pelaku, $kode, '421.4');

        $this->assertSame('421.4', $kode->fresh()->kode);
    }

    public function test_nama_dan_status_tetap_boleh_diubah_walau_kode_dipakai_surat_bernomor(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);
        SuratKeluar::factory()->bernomor(2026, 1, '421.3/001/I/2026', '2026-01-15')->create(['kode_surat_id' => $kode->getKey()]);

        $this->service()->ubahNama($this->pelaku, $kode, 'Kurikulum dan pembelajaran');
        $this->service()->nonaktifkan($this->pelaku, $kode);
        $this->service()->aktifkan($this->pelaku, $kode);

        $this->assertSame('Kurikulum dan pembelajaran', $kode->fresh()->nama);
        $this->assertTrue($kode->fresh()->aktif);
    }

    public function test_hapus_ditolak_bila_kode_dipakai_surat_keluar_walau_belum_bernomor(): void
    {
        $kode = KodeSurat::factory()->create(['kode' => '421.3']);
        SuratKeluar::factory()->create(['kode_surat_id' => $kode->getKey()]);

        try {
            $this->service()->hapus($this->pelaku, $kode);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertStringContainsString('sudah dipakai oleh 1 surat keluar; nonaktifkan saja.', $galat->errors()['kode'][0]);
        }

        $this->assertNotNull($kode->fresh());
        $this->assertSame(0, Activity::query()->where('event', 'kode_surat_dihapus')->count());
    }

    private function service(): KodeSuratService
    {
        return app(KodeSuratService::class);
    }
}
