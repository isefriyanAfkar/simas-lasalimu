<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\KecocokanHariSekolah;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Hari pelajaran (jadwal jam pelajaran mingguan yang berlaku) dibanding
 * hari sekolah di waktu presensi siswa, dengan jadwal contoh: pola Reguler
 * Senin sampai Jumat, gerbang siswa bawaan Senin sampai Jumat. Hari ini
 * Senin 7 Desember 2026.
 */
class KecocokanHariPelajaranGerbangTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
    }

    public function test_hari_pelajaran_dan_hari_gerbang_yang_sama_cocok(): void
    {
        $this->assertSame([], app(KecocokanHariSekolah::class)->ketidakcocokan());
    }

    /**
     * Versi mingguan siswa tujuh hari dibaca dalam satu query, tetap per
     * tanggal: versi Jumat yang mulai 11 Desember (dalam tujuh hari) dipakai,
     * versi Kamis yang mulai 17 Desember (sesudahnya) belum.
     */
    public function test_versi_mingguan_tujuh_hari_dibaca_sekali_dan_tetap_per_tanggal(): void
    {
        $libur = ['kelompok' => 'siswa', 'hari_sekolah' => false, 'mulai_masuk' => null, 'batas_masuk' => null, 'mulai_pulang' => null, 'batas_pulang' => null];
        WaktuPresensi::query()->create([...$libur, 'hari' => Hari::Jumat->value, 'berlaku_mulai' => '2026-12-11']);
        WaktuPresensi::query()->create([...$libur, 'hari' => Hari::Kamis->value, 'berlaku_mulai' => '2026-12-17']);
        $bacaWaktuPresensi = 0;
        DB::listen(function (QueryExecuted $query) use (&$bacaWaktuPresensi): void {
            if (str_contains($query->sql, 'waktu_presensi')) {
                $bacaWaktuPresensi++;
            }
        });

        $this->assertSame(['Jumat: ada pelajaran, tetapi tidak ada jam gerbang siswa.'], app(KecocokanHariSekolah::class)->ketidakcocokan());
        $this->assertSame(1, $bacaWaktuPresensi);
    }

    /**
     * Sabtu belajar tanpa jam gerbang siswa, Rabu gerbangnya ditutup tetapi
     * tetap belajar, dan Minggu gerbangnya dibuka tanpa pelajaran.
     */
    public function test_hari_yang_tidak_cocok_disebut_urut_senin_sampai_minggu(): void
    {
        PolaJamMingguan::query()->create(['hari' => Hari::Sabtu, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => PolaJam::query()->value('id')]);
        WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Rabu->value)->update(['hari_sekolah' => false, 'mulai_masuk' => null, 'batas_masuk' => null, 'mulai_pulang' => null, 'batas_pulang' => null]);
        WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Minggu->value)->update(['hari_sekolah' => true, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '12:00:00', 'batas_pulang' => '14:00:00']);
        WaktuPresensi::query()->where('kelompok', 'ptk')->where('hari', Hari::Sabtu->value)->update(['hari_sekolah' => true, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '12:00:00', 'batas_pulang' => '14:00:00']);

        $this->assertSame([
            'Rabu: ada pelajaran, tetapi tidak ada jam gerbang siswa.',
            'Sabtu: ada pelajaran, tetapi tidak ada jam gerbang siswa.',
            'Minggu: ada jam gerbang siswa, tetapi tidak ada pelajaran.',
        ], app(KecocokanHariSekolah::class)->ketidakcocokan());
    }

    /**
     * Blok pelajaran terakhir Jumat 11.00–11.45: Mulai pulang siswa 11.00
     * diperingatkan karena siswa sudah bisa pulang sebelum blok itu selesai;
     * 11.45 tepat saat blok selesai tidak.
     */
    public function test_mulai_pulang_siswa_sebelum_blok_pelajaran_terakhir_selesai_diperingatkan(): void
    {
        WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Jumat->value)->update(['mulai_pulang' => '11:00:00']);

        $this->assertSame(['Jumat: Mulai pulang siswa 11.00 lebih awal dari blok pelajaran terakhir (11.00–11.45).'], app(KecocokanHariSekolah::class)->ketidakcocokan());

        WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Jumat->value)->update(['mulai_pulang' => '11:45:00']);

        $this->assertSame([], app(KecocokanHariSekolah::class)->ketidakcocokan());
    }

    /**
     * Sebelum jadwal jam pelajaran mingguan diatur sama sekali, belum ada
     * yang bisa dibandingkan.
     */
    public function test_tanpa_jadwal_jam_pelajaran_mingguan_tidak_ada_peringatan(): void
    {
        PolaJamMingguan::query()->delete();

        $this->assertSame([], app(KecocokanHariSekolah::class)->ketidakcocokan());
    }
}
