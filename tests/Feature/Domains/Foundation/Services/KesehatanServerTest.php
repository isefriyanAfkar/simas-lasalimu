<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Services\KesehatanServer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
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

    public function test_server_yang_memenuhi_semua_syarat_cukup_semua(): void
    {
        $this->assertSame([
            ['nama' => 'Versi PHP', 'nilai' => '8.4.12', 'cukup' => true, 'alasan' => 'SIMAS memerlukan PHP 8.4 atau lebih baru.'],
            ['nama' => 'upload_max_filesize', 'nilai' => '16M', 'cukup' => true, 'alasan' => 'Minimal 16M, supaya foto 15 MB tidak dibuang PHP sebelum sampai ke SIMAS.'],
            ['nama' => 'post_max_size', 'nilai' => '20M', 'cukup' => true, 'alasan' => 'Minimal 20M, supaya kiriman foto beserta isian form tidak ditolak.'],
            ['nama' => 'memory_limit', 'nilai' => '512M', 'cukup' => true, 'alasan' => 'Minimal 512M, supaya foto sampai 40 megapiksel bisa dibuka GD.'],
            ['nama' => 'max_execution_time', 'nilai' => '30 detik', 'cukup' => true, 'alasan' => 'Minimal 30 detik (atau tanpa batas), supaya pemrosesan foto dan cetak roster selesai.'],
            ['nama' => 'Ekstensi gd', 'nilai' => 'aktif', 'cukup' => true, 'alasan' => 'Dipakai untuk mengecilkan foto bukti mengajar.'],
            ['nama' => 'Ekstensi exif', 'nilai' => 'aktif', 'cukup' => true, 'alasan' => 'Dipakai untuk membaca arah foto dari kamera ponsel.'],
            ['nama' => 'Zona waktu', 'nilai' => 'aplikasi Asia/Makassar, sekolah Asia/Makassar', 'cukup' => true, 'alasan' => 'Zona waktu aplikasi harus sama dengan zona waktu sekolah di Pengaturan Sekolah.'],
            ['nama' => 'Penjadwal (schedule:run)', 'nilai' => 'terakhir berjalan 07/12/2026 07.08', 'cukup' => true, 'alasan' => 'Cron menjalankan schedule:run setiap menit. Lebih dari 5 menit tanpa catatan berarti cron tidak berjalan.'],
            ['nama' => 'Batas foto', 'nilai' => '15 MB (unggahan sementara Livewire 15 MB)', 'cukup' => true, 'alasan' => 'Batas PemrosesFoto dan unggahan sementara Livewire harus sama, supaya guru selalu melihat pesan yang sama.'],
        ], $this->service()->nilai($this->bacaan()));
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
        ]));

        $this->assertSame([
            ['Versi PHP', '8.2.28', false],
            ['upload_max_filesize', '2M', false],
            ['post_max_size', '8M', false],
            ['memory_limit', '128M', false],
            ['max_execution_time', '10 detik', false],
            ['Ekstensi gd', 'tidak aktif', false],
            ['Ekstensi exif', 'tidak aktif', false],
            ['Zona waktu', 'aplikasi UTC, sekolah Asia/Makassar', false],
            ['Penjadwal (schedule:run)', 'terakhir berjalan 07/12/2026 07.04', false],
            ['Batas foto', '15 MB (unggahan sementara Livewire 12 MB)', false],
        ], array_map(fn (array $baris): array => [$baris['nama'], $baris['nilai'], $baris['cukup']], $hasil));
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
            array_map(fn (int $i): array => [$hasil[$i]['nilai'], $hasil[$i]['cukup']], [1, 2, 3, 4, 8]),
        );
    }

    public function test_penjadwal_yang_belum_pernah_tercatat_kurang(): void
    {
        $penjadwal = $this->service()->nilai($this->bacaan(['jadwal_terakhir' => null]))[8];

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

        $this->assertCount(10, $hasil);
        $this->assertSame(PHP_VERSION, $hasil[0]['nilai']);
        $this->assertSame((string) ini_get('upload_max_filesize'), $hasil[1]['nilai']);
        $this->assertSame('15 MB (unggahan sementara Livewire 15 MB)', $hasil[9]['nilai']);

        foreach ($hasil as $baris) {
            $this->assertStringNotContainsString(base_path(), $baris['nilai']);
        }
    }

    private function service(): KesehatanServer
    {
        return app(KesehatanServer::class);
    }

    /**
     * @return array{nama: string, nilai: string, cukup: bool, alasan: string}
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
     * @return array{versi_php: string, upload_max_filesize: string|false, post_max_size: string|false, memory_limit: string|false, max_execution_time: string|false, gd: bool, exif: bool, zona_aplikasi: string, zona_sekolah: string, jadwal_terakhir: CarbonImmutable|null, sekarang: CarbonImmutable, batas_livewire_kb: int|null}
     */
    private function bacaan(array $ubah = []): array
    {
        /** @var array{versi_php: string, upload_max_filesize: string|false, post_max_size: string|false, memory_limit: string|false, max_execution_time: string|false, gd: bool, exif: bool, zona_aplikasi: string, zona_sekolah: string, jadwal_terakhir: CarbonImmutable|null, sekarang: CarbonImmutable, batas_livewire_kb: int|null} */
        return [
            'versi_php' => '8.4.12',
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
            ...$ubah,
        ];
    }
}
