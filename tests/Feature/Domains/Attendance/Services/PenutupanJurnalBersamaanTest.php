<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Services\IsolasiSnapshot;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Penutupan jurnal yang berbalapan dengan guru yang menyimpan jurnal di sesi
 * database lain. Datanya di-commit (DatabaseTerkomit), tanpa transaksi test
 * yang membungkus, seperti di produksi.
 */
class PenutupanJurnalBersamaanTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }
    use JadwalMengajarContoh;

    private ?Jenjang $jenjangSemula;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jenjangSemula = app(PengaturanSekolah::class)->jenjang;
        $this->siapkanJadwalMengajar();
        $this->jurnalMulaiBerlaku('2026-12-07');
    }

    /**
     * Tabel settings tidak dikosongkan di antara test (DatabaseTerkomit),
     * jadi pengaturannya dikembalikan.
     */
    protected function tearDown(): void
    {
        $this->jurnalMulaiBerlaku(null);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = $this->jenjangSemula;
        $pengaturan->save();

        // jalankan() men-commit penutupan_jurnal_terakhir; tabel settings
        // tidak di-truncate (exceptTables), jadi direset eksplisit.
        $catatan = app(CatatanKesehatan::class);
        $catatan->penutupan_jurnal_terakhir = null;
        $catatan->save();
        $this->app->forgetInstance(CatatanKesehatan::class);

        $this->tearDownTerkomit();
    }

    /**
     * Guru menyimpan jurnal jam ke-1–2 (Citra tidak hadir) dari sesi lain
     * dan meng-commit-nya sesudah penutupan membaca daftar jurnal tanggal
     * itu dan sebelum menetapkan alpa. Kehadiran "tidak hadir" itu tetap
     * menjadi alpa; tidak ada yang tertinggal berstatus tidak hadir. Dengan
     * innodb_snapshot_isolation menyala (bawaan MariaDB 11.6.2+), transaksi
     * penutupan ditolak lalu diulang.
     */
    public function test_jurnal_yang_tersimpan_sesudah_daftar_jurnal_dibaca_tetap_ditetapkan_alpa(): void
    {
        $this->balapanDenganGuru();
    }

    /**
     * Sama, dengan innodb_snapshot_isolation mati (MySQL, MariaDB lama):
     * tidak ada penolakan, jadi daftar jurnal harus dibaca dengan kunci.
     */
    public function test_jurnal_yang_tersimpan_sesudah_daftar_jurnal_dibaca_tetap_ditetapkan_alpa_tanpa_isolasi_snapshot(): void
    {
        IsolasiSnapshot::nonaktifkanSelama(fn () => $this->balapanDenganGuru());
    }

    private function balapanDenganGuru(): void
    {
        $kedua = DB::connection($this->koneksiKedua(5));
        $penutupanDimulai = false;
        $sudahDisimpan = false;
        DB::listen(function (QueryExecuted $query) use ($kedua, &$penutupanDimulai, &$sudahDisimpan): void {
            if ($query->connectionName === $kedua->getName() || $sudahDisimpan) {
                return;
            }

            if (str_contains($query->sql, 'into `penutupan_jurnal`')) {
                $penutupanDimulai = true;
            } elseif ($penutupanDimulai && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '`pertemuan_kelas`')) {
                $sudahDisimpan = true;
                $this->simpanJurnalDiSesiLain();
            }
        });
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:10:00', 'Asia/Jakarta'));

        $hasil = app(PenutupanJurnalService::class)->jalankan();

        $this->assertTrue($sudahDisimpan);
        $this->assertSame([1], array_column($hasil, 'alpa'));
        $this->assertSame(['Citra alpa'], KehadiranKelas::query()->with('siswa.user')->get()->map(fn (KehadiranKelas $baris): string => $baris->siswa->user->name.' '.$baris->status->value)->all());
    }

    /**
     * Jurnal terlaksana Darto untuk X-A Matematika jam ke-1–2 dengan Citra
     * tidak hadir, disisipkan dan di-commit oleh koneksi kedua.
     */
    private function simpanJurnalDiSesiLain(): void
    {
        $kedua = DB::connection(self::KONEKSI_KEDUA);
        $kedua->transaction(function () use ($kedua): void {
            $jurnal = $kedua->table('pertemuan_kelas')->insertGetId([
                'semester_id' => $this->ganjil->id,
                'tanggal' => '2026-12-07',
                'jam_mulai_ke' => 1,
                'jam_selesai_ke' => 2,
                'mulai' => '07:00:00',
                'selesai' => '08:30:00',
                'rombel_id' => $this->xa->id,
                'mata_pelajaran_id' => $this->mtk->id,
                'jenis' => 'terjadwal',
                'status' => 'terlaksana',
                'materi' => 'Persamaan kuadrat',
                'ptk_id' => $this->darto->id,
                'penugasan_mengajar_id' => PenugasanMengajar::query()->where('ptk_id', $this->darto->id)->where('rombel_id', $this->xa->id)->where('mata_pelajaran_id', $this->mtk->id)->value('id'),
                'diisi_oleh' => $this->darto->user_id,
                'created_at' => '2026-12-07 23:59:00',
                'updated_at' => '2026-12-07 23:59:00',
            ]);
            $kedua->table('kehadiran_kelas')->insert([
                'pertemuan_kelas_id' => $jurnal,
                'siswa_id' => $this->citra->id,
                'rombel_id' => $this->xa->id,
                'status' => 'tidak_hadir',
                'asal_status' => 'guru',
                'created_at' => '2026-12-07 23:59:00',
                'updated_at' => '2026-12-07 23:59:00',
            ]);
        });
    }

    private function jurnalMulaiBerlaku(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->jurnal_mulai_berlaku = $tanggal;
        $pengaturan->save();
    }
}
