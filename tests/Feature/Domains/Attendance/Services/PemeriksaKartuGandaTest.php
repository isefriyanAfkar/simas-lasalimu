<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Services\PemeriksaKartuGanda;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Indeks unik kartu_presensi menolak data ganda, jadi query pemeriksa diuji
 * pada tabel sementara tanpa indeks unik (CREATE TEMPORARY TABLE tidak
 * meng-commit transaksi pengujian). Perakit pesan diuji dengan data larik.
 */
class PemeriksaKartuGandaTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TABEL = 'kartu_tiruan';

    public function test_daftar_kosong_tidak_menghasilkan_pesan(): void
    {
        $this->assertNull((new PemeriksaKartuGanda)->rakitPesan([]));
    }

    public function test_pesan_memuat_setiap_id_kartu_dan_pemiliknya_dengan_qr_disamarkan(): void
    {
        $pesan = (new PemeriksaKartuGanda)->rakitPesan([
            ['jenis' => 'rfid', 'siswa_id' => 12, 'ptk_id' => null, 'kartu' => [['id' => 5, 'kode' => '0000000111'], ['id' => 9, 'kode' => '0000000222']]],
            ['jenis' => 'qr', 'siswa_id' => null, 'ptk_id' => 3, 'kartu' => [['id' => 7, 'kode' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'], ['id' => 8, 'kode' => '01ARZ3NDEKTSV4RRFFQ69G5WXY']]],
        ]);

        $this->assertSame(
            "Ada orang yang memegang lebih dari satu kartu aktif sejenis, sehingga indeks unik satu kartu aktif per jenis per orang tidak bisa dibuat. Nonaktifkan kartu yang berlebih, lalu jalankan migrate lagi. Rincian:\n"
            ."- Kartu RFID, siswa_id 12: kartu 5 (kode 0000000111), kartu 9 (kode 0000000222)\n"
            .'- Kartu QR, ptk_id 3: kartu 7 (kode ****5FAV), kartu 8 (kode ****5WXY)',
            $pesan,
        );
        $this->assertStringNotContainsString('01ARZ3NDEKTSV4RRFFQ69G5FAV', (string) $pesan);
    }

    public function test_query_mengambil_hanya_orang_dengan_lebih_dari_satu_kartu_aktif_sejenis(): void
    {
        DB::statement('create temporary table `'.self::TABEL.'` (id int unsigned not null auto_increment primary key, jenis varchar(10) not null, kode varchar(64) not null, siswa_id bigint unsigned null, ptk_id bigint unsigned null, dinonaktifkan_pada datetime null)');
        $baris = fn (string $jenis, string $kode, ?int $siswaId, ?int $ptkId, ?string $nonaktif = null): array => ['jenis' => $jenis, 'kode' => $kode, 'siswa_id' => $siswaId, 'ptk_id' => $ptkId, 'dinonaktifkan_pada' => $nonaktif];
        DB::table(self::TABEL)->insert([
            $baris('rfid', '0000000111', 12, null),
            $baris('rfid', '0000000222', 12, null),
            $baris('rfid', '0000000333', 12, null),
            $baris('qr', 'QRSATU', 12, null),
            $baris('qr', 'QRNONAKTIF1', 12, null, '2026-12-01 07:00:00'),
            $baris('qr', 'QRNONAKTIF2', 12, null, '2026-12-02 07:00:00'),
            $baris('qr', 'QRPTK1', null, 3),
            $baris('qr', 'QRPTK2', null, 3),
            $baris('rfid', '0000000444', 13, null),
            $baris('rfid', '0000000555', null, 3),
        ]);

        $hasil = (new PemeriksaKartuGanda)->cari(self::TABEL);

        $this->assertSame([
            ['jenis' => 'rfid', 'siswa_id' => 12, 'ptk_id' => null, 'kartu' => [['id' => 1, 'kode' => '0000000111'], ['id' => 2, 'kode' => '0000000222'], ['id' => 3, 'kode' => '0000000333']]],
            ['jenis' => 'qr', 'siswa_id' => null, 'ptk_id' => 3, 'kartu' => [['id' => 7, 'kode' => 'QRPTK1'], ['id' => 8, 'kode' => 'QRPTK2']]],
        ], $hasil);
    }

    public function test_query_pada_tabel_kartu_presensi_yang_bersih_tidak_menemukan_apa_pun(): void
    {
        $this->assertSame([], (new PemeriksaKartuGanda)->cari());
    }
}
