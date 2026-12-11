<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Services\KecocokanHariSekolah;
use App\Domains\Foundation\Services\KesehatanServer;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * Pemeriksaan kesehatan server: setiap nilai dari PHP yang melayani web
 * diberi tanda cukup atau kurang beserta alasannya, dengan batas yang
 * sama dengan docs/pemasangan-hostinger.md.
 */
class KesehatanServerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Singleton settings perlu di-reset tiap test supaya rollback
        // LazilyRefreshDatabase tidak meninggalkan nilai lama di memori.
        $this->app->forgetInstance(CatatanKesehatan::class);
    }

    public function test_server_yang_memenuhi_semua_syarat_cukup_semua(): void
    {
        $this->assertSame([
            ['nama' => 'Versi PHP', 'nilai' => '8.4.12', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'SIMAS memerlukan PHP 8.4 atau lebih baru.'],
            ['nama' => 'Versi database', 'nilai' => 'mysql 11.8-MariaDB', 'cukup' => true, 'tanda' => 'Info', 'alasan' => 'Versi database server yang sedang terhubung.'],
            ['nama' => 'upload_max_filesize', 'nilai' => '16M', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Minimal 16M, supaya foto 15 MB tidak dibuang PHP sebelum sampai ke SIMAS.'],
            ['nama' => 'post_max_size', 'nilai' => '20M', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Minimal 20M, supaya kiriman foto beserta isian form tidak ditolak.'],
            ['nama' => 'memory_limit', 'nilai' => '512M', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Minimal 512M, supaya foto sampai 40 megapiksel bisa dibuka GD.'],
            ['nama' => 'max_execution_time', 'nilai' => '30 detik', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Minimal 30 detik (atau tanpa batas), supaya pemrosesan foto dan cetak roster selesai.'],
            ['nama' => 'Ekstensi gd', 'nilai' => 'aktif', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Dipakai untuk mengecilkan foto bukti mengajar.'],
            ['nama' => 'Ekstensi exif', 'nilai' => 'aktif', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Dipakai untuk membaca arah foto dari kamera ponsel.'],
            ['nama' => 'Zona waktu', 'nilai' => 'aplikasi Asia/Makassar, sekolah Asia/Makassar', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Zona waktu aplikasi harus sama dengan zona waktu sekolah di Pengaturan Sekolah.'],
            ['nama' => 'Penjadwal (schedule:run)', 'nilai' => 'terakhir berjalan 07/12/2026 07.08', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Cron menjalankan schedule:run setiap menit. Lebih dari 5 menit tanpa catatan berarti cron tidak berjalan.'],
            ['nama' => 'Batas foto', 'nilai' => '15 MB (unggahan sementara Livewire 15 MB)', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Batas PemrosesFoto dan unggahan sementara Livewire harus sama, supaya guru selalu melihat pesan yang sama.'],
            ['nama' => 'Penutupan jurnal terakhir berhasil', 'nilai' => '07/12/2026 00.15', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Penutupan jurnal (simas:tutup-jurnal) berjalan setiap 15 menit. Lebih dari 1 hari tanpa penutupan yang berhasil berarti ada tanggal yang gagal ditutup; lihat log aplikasi.'],
            ['nama' => 'Hari pelajaran dan hari gerbang siswa', 'nilai' => 'cocok', 'cukup' => true, 'tanda' => 'Cukup', 'alasan' => 'Hari yang punya pelajaran di jadwal jam pelajaran mingguan harus punya jam gerbang siswa di Pengaturan Presensi, dan sebaliknya.'],
        ], $this->service()->nilai($this->bacaan()));
    }

    public function test_hari_pelajaran_yang_tidak_cocok_dengan_hari_gerbang_perlu_dicek(): void
    {
        $this->app->instance(KecocokanHariSekolah::class, new class implements KecocokanHariSekolah
        {
            public function ketidakcocokan(): array
            {
                return ['Sabtu: ada pelajaran, tetapi tidak ada jam gerbang siswa.'];
            }
        });

        $baris = $this->baris('Hari pelajaran dan hari gerbang siswa');

        $this->assertSame(['Sabtu: ada pelajaran, tetapi tidak ada jam gerbang siswa.', false, 'Perlu dicek'], [$baris['nilai'], $baris['cukup'], $baris['tanda']]);
    }

    public function test_setiap_nilai_di_bawah_batas_kurang(): void
    {
        $hasil = $this->service()->nilai($this->bacaan([
            'versi_php' => '8.2.28',
            'upload_max_filesize' => '2M',
            'post_max_size' => '8M',
            'memory_limit' => '128M',
            'max_execution_time' => '10',
            'gd' => false,
            'exif' => false,
            'zona_aplikasi' => 'UTC',
            'jadwal_terakhir' => CarbonImmutable::parse('2026-12-07 07:04:59', 'Asia/Makassar'),
            'batas_livewire_kb' => 12288,
            'penutupan_jurnal_terakhir' => CarbonImmutable::parse('2026-12-06 07:09:59', 'Asia/Makassar'),
            'hari_tidak_cocok' => ['Sabtu: ada pelajaran, tetapi tidak ada jam gerbang siswa.', 'Minggu: ada jam gerbang siswa, tetapi tidak ada pelajaran.'],
        ]));

        $this->assertSame([
            ['Versi PHP', '8.2.28', false, 'Kurang'],
            ['Versi database', 'mysql 11.8-MariaDB', true, 'Info'],
            ['upload_max_filesize', '2M', false, 'Kurang'],
            ['post_max_size', '8M', false, 'Kurang'],
            ['memory_limit', '128M', false, 'Kurang'],
            ['max_execution_time', '10 detik', false, 'Kurang'],
            ['Ekstensi gd', 'tidak aktif', false, 'Kurang'],
            ['Ekstensi exif', 'tidak aktif', false, 'Kurang'],
            ['Zona waktu', 'aplikasi UTC, sekolah Asia/Makassar', false, 'Kurang'],
            ['Penjadwal (schedule:run)', 'terakhir berjalan 07/12/2026 07.04', false, 'Kurang'],
            ['Batas foto', '15 MB (unggahan sementara Livewire 12 MB)', false, 'Kurang'],
            ['Penutupan jurnal terakhir berhasil', '06/12/2026 07.09', false, 'Perlu dicek'],
            ['Hari pelajaran dan hari gerbang siswa', 'Sabtu: ada pelajaran, tetapi tidak ada jam gerbang siswa. Minggu: ada jam gerbang siswa, tetapi tidak ada pelajaran.', false, 'Perlu dicek'],
        ], array_map(fn (array $baris): array => [$baris['nama'], $baris['nilai'], $baris['cukup'], $baris['tanda']], $hasil));
    }

    public function test_penutupan_jurnal_tepat_1_hari_cukup_belum_tercatat_perlu_dicek_dan_belum_berlaku_tidak_diperiksa(): void
    {
        $penutupan = fn (array $ubah): array => array_values(array_intersect_key($this->service()->nilai($this->bacaan($ubah))[11], ['nilai' => 0, 'cukup' => 0, 'tanda' => 0]));

        $this->assertSame(['06/12/2026 07.10', true, 'Cukup'], $penutupan(['penutupan_jurnal_terakhir' => CarbonImmutable::parse('2026-12-06 07:10:00', 'Asia/Makassar')]));
        $this->assertSame(['belum pernah tercatat', false, 'Perlu dicek'], $penutupan(['penutupan_jurnal_terakhir' => null]));
        $this->assertSame(['jurnal belum berlaku', true, 'Cukup'], $penutupan(['penutupan_jurnal_terakhir' => null, 'jurnal_mulai_berlaku' => null]));
    }

    public function test_penutupan_jurnal_yang_berhasil_tercatat_untuk_halaman(): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->jurnal_mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 00:15:00', (string) config('app.timezone')));
        $this->assertSame('belum pernah tercatat', $this->baris('Penutupan jurnal terakhir berhasil')['nilai']);

        $this->service()->catatPenutupanJurnal();
        $this->travel(3)->hours();

        $this->assertSame(['07/12/2026 00.15', 'Cukup'], array_values(array_intersect_key($this->baris('Penutupan jurnal terakhir berhasil'), ['nilai' => 0, 'tanda' => 0])));
    }

    public function test_batas_tepat_dan_tanpa_batas_cukup(): void
    {
        $hasil = $this->service()->nilai($this->bacaan([
            'upload_max_filesize' => '16384K',
            'post_max_size' => '1G',
            'memory_limit' => '-1',
            'max_execution_time' => '0',
            'jadwal_terakhir' => CarbonImmutable::parse('2026-12-07 07:05:00', 'Asia/Makassar'),
        ]));

        $this->assertSame(
            [['16384K', true], ['1G', true], ['tanpa batas', true], ['tanpa batas', true], ['terakhir berjalan 07/12/2026 07.05', true]],
            array_map(fn (int $i): array => [$hasil[$i]['nilai'], $hasil[$i]['cukup']], [2, 3, 4, 5, 9]),
        );
    }

    public function test_penjadwal_yang_belum_pernah_tercatat_kurang(): void
    {
        $penjadwal = $this->service()->nilai($this->bacaan(['jadwal_terakhir' => null]))[9];

        $this->assertSame(['belum pernah tercatat', false], [$penjadwal['nilai'], $penjadwal['cukup']]);
    }

    public function test_schedule_run_mencatat_waktunya_dan_perintah_lain_tidak(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 07:08:30', (string) config('app.timezone')));

        event(new CommandStarting('queue:work', new ArrayInput([]), new NullOutput));
        $this->assertSame('belum pernah tercatat', $this->baris('Penjadwal (schedule:run)')['nilai']);

        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
        $this->travel(2)->minutes();

        $this->assertSame(['terakhir berjalan 07/12/2026 07.08', true], array_values(array_intersect_key($this->baris('Penjadwal (schedule:run)'), ['nilai' => 0, 'cukup' => 0])));
    }

    public function test_periksa_membaca_php_yang_sedang_berjalan_tanpa_path(): void
    {
        $hasil = $this->service()->periksa();

        $this->assertCount(15, $hasil);
        $this->assertSame(PHP_VERSION, $hasil[0]['nilai']);
        $this->assertSame('Info', $hasil[1]['tanda']);
        $this->assertSame((string) ini_get('upload_max_filesize'), $hasil[2]['nilai']);
        $this->assertSame('15 MB (unggahan sementara Livewire 15 MB)', $hasil[10]['nilai']);

        foreach ($hasil as $baris) {
            $this->assertStringNotContainsString(base_path(), $baris['nilai']);
        }
    }

    public function test_ip_terdeteksi_dibaca_dari_permintaan_ini_dan_hanya_informasi(): void
    {
        request()->server->set('REMOTE_ADDR', '198.51.100.7');

        $baris = $this->baris('IP terdeteksi untuk permintaan ini');

        $this->assertSame('198.51.100.7', $baris['nilai']);
        $this->assertSame('Info', $baris['tanda']);
        $this->assertTrue($baris['cukup']);
    }

    public function test_header_x_forwarded_for_ada_tanpa_menampilkan_nilainya(): void
    {
        request()->headers->set('X-Forwarded-For', '203.0.113.9, 192.0.2.1');

        $baris = $this->baris('Header X-Forwarded-For');

        $this->assertSame('ada', $baris['nilai']);
        $this->assertSame('Info', $baris['tanda']);
        $this->assertTrue($baris['cukup']);
        $this->assertStringNotContainsString('203.0.113.9', json_encode($this->service()->periksa(), JSON_THROW_ON_ERROR));
    }

    public function test_header_x_forwarded_for_tidak_ada_kalau_tidak_dikirim(): void
    {
        request()->headers->remove('X-Forwarded-For');

        $this->assertSame('tidak ada', $this->baris('Header X-Forwarded-For')['nilai']);
    }

    public function test_versi_database_hanya_informasi(): void
    {
        $baris = $this->baris('Versi database');

        $this->assertSame('Info', $baris['tanda']);
        $this->assertTrue($baris['cukup']);
        $this->assertStringContainsStringIgnoringCase('mariadb', $baris['nilai']);
    }

    public function test_catatan_kesehatan_tetap_ada_sesudah_cache_dibersihkan(): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->jurnal_mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 07:08:00', (string) config('app.timezone')));

        $this->service()->catatPenutupanJurnal();
        $this->service()->catatJadwalBerjalan();

        Cache::flush();
        $this->app->forgetInstance(CatatanKesehatan::class);

        $this->assertSame('07/12/2026 07.08', $this->baris('Penutupan jurnal terakhir berhasil')['nilai']);
        $this->assertSame('terakhir berjalan 07/12/2026 07.08', $this->baris('Penjadwal (schedule:run)')['nilai']);
    }

    private function service(): KesehatanServer
    {
        return app(KesehatanServer::class);
    }

    /**
     * @return array{nama: string, nilai: string, cukup: bool, tanda: string, alasan: string}
     */
    private function baris(string $nama): array
    {
        foreach ($this->service()->periksa() as $baris) {
            if ($baris['nama'] === $nama) {
                return $baris;
            }
        }

        $this->fail("Baris {$nama} tidak ada.");
    }

    /**
     * Bacaan server yang memenuhi semua syarat, kecuali $ubah.
     *
     * @param  array<string, mixed>  $ubah
     * @return array{versi_php: string, upload_max_filesize: string|false, post_max_size: string|false, memory_limit: string|false, max_execution_time: string|false, gd: bool, exif: bool, zona_aplikasi: string, zona_sekolah: string, jadwal_terakhir: CarbonImmutable|null, sekarang: CarbonImmutable, batas_livewire_kb: int|null, jurnal_mulai_berlaku: string|null, penutupan_jurnal_terakhir: CarbonImmutable|null, hari_tidak_cocok: list<string>}
     */
    private function bacaan(array $ubah = []): array
    {
        /** @var array{versi_php: string, driver_database: string, versi_database: string, upload_max_filesize: string|false, post_max_size: string|false, memory_limit: string|false, max_execution_time: string|false, gd: bool, exif: bool, zona_aplikasi: string, zona_sekolah: string, jadwal_terakhir: CarbonImmutable|null, sekarang: CarbonImmutable, batas_livewire_kb: int|null, jurnal_mulai_berlaku: string|null, penutupan_jurnal_terakhir: CarbonImmutable|null, hari_tidak_cocok: list<string>} */
        return [
            'versi_php' => '8.4.12',
            'driver_database' => 'mysql',
            'versi_database' => '11.8-MariaDB',
            'upload_max_filesize' => '16M',
            'post_max_size' => '20M',
            'memory_limit' => '512M',
            'max_execution_time' => '30',
            'gd' => true,
            'exif' => true,
            'zona_aplikasi' => 'Asia/Makassar',
            'zona_sekolah' => 'Asia/Makassar',
            'jadwal_terakhir' => CarbonImmutable::parse('2026-12-07 07:08:00', 'Asia/Makassar'),
            'sekarang' => CarbonImmutable::parse('2026-12-07 07:10:00', 'Asia/Makassar'),
            'batas_livewire_kb' => 15360,
            'jurnal_mulai_berlaku' => '2026-12-01',
            'penutupan_jurnal_terakhir' => CarbonImmutable::parse('2026-12-07 00:15:00', 'Asia/Makassar'),
            'hari_tidak_cocok' => [],
            ...$ubah,
        ];
    }
}
