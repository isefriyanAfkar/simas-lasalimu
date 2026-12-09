<?php

namespace Tests\Feature\Domains\Attendance\Policies;

use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Attendance\Policies\RekapPresensiKelasPolicy;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Hak lihat rekap presensi kelas lewat gate, dengan jadwal contoh
 * JadwalMengajarContoh: Hafida wali X-A, Darto kepala sekolah, Sari guru BK
 * X-B (mapel BK berlayanan BK), Rudi guru biasa.
 */
class RekapPresensiKelasPolicyTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private Ptk $rudi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => 'bk']);
        app(WaliKelasService::class)->tetapkan($this->operator, $this->xa, ['ptk_id' => $this->hafida->id, 'tanggal_mulai' => '2026-07-13']);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $this->darto->id;
        $pengaturan->save();
        $this->rudi = $this->guruContoh('Rudi');
    }

    public function test_wali_kelas_hanya_melihat_rombelnya_secara_lengkap(): void
    {
        $this->assertHak($this->hafida->user, [
            'lihatRekapPresensiKelas' => true,
            'lihatRekapRombel X-A' => true,
            'lihatRekapRombel X-B' => false,
            'lihatRekapLengkap X-A' => true,
            'lihatRekapLengkap X-B' => false,
            'lihatRekapSemuaRombel' => false,
            'lihatJamTidakTerisiPerGuru' => false,
            'lihatGerbangSemester X-A' => true,
            'lihatGerbangSemester X-B' => false,
        ]);
        $this->assertSame([$this->xa->id => 'X-A'], $this->policy()->pilihanRombel($this->hafida->user));
    }

    public function test_wali_yang_sudah_diakhiri_tidak_melihat_apa_pun(): void
    {
        $wali = app(WaliKelasService::class)->waliAktif($this->xa);
        app(WaliKelasService::class)->akhiri($this->operator, $wali, ['tanggal_selesai' => '2026-12-01', 'catatan' => 'Tugas belajar']);

        $this->assertHak($this->hafida->user, [
            'lihatRekapPresensiKelas' => false,
            'lihatRekapRombel X-A' => false,
            'lihatRekapLengkap X-A' => false,
            'lihatGerbangSemester X-A' => false,
        ]);
        $this->assertSame([], $this->policy()->pilihanRombel($this->hafida->user));
    }

    public function test_kepala_sekolah_melihat_semua_dan_jam_tidak_terisi_per_guru(): void
    {
        $this->assertHak($this->darto->user, [
            'lihatRekapPresensiKelas' => true,
            'lihatRekapRombel X-A' => true,
            'lihatRekapRombel X-B' => true,
            'lihatRekapLengkap X-B' => true,
            'lihatRekapSemuaRombel' => true,
            'lihatJamTidakTerisiPerGuru' => true,
            'lihatGerbangSemester X-B' => false,
        ]);
        $this->assertSame([$this->xa->id => 'X-A', $this->xb->id => 'X-B'], $this->policy()->pilihanRombel($this->darto->user));
    }

    public function test_guru_bk_melihat_semua_rombel_hanya_alpa_dan_bolos(): void
    {
        $this->assertHak($this->sari->user, [
            'lihatRekapPresensiKelas' => true,
            'lihatRekapRombel X-A' => true,
            'lihatRekapRombel X-B' => true,
            'lihatRekapLengkap X-A' => false,
            'lihatRekapLengkap X-B' => false,
            'lihatRekapSemuaRombel' => true,
            'lihatJamTidakTerisiPerGuru' => false,
            'lihatGerbangSemester X-B' => false,
        ]);
    }

    public function test_mapel_layanan_perpustakaan_tidak_menjadikan_guru_bk(): void
    {
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => 'perpustakaan']);

        $this->assertHak($this->sari->user, ['lihatRekapPresensiKelas' => false, 'lihatRekapSemuaRombel' => false]);
    }

    public function test_guru_biasa_dan_akun_tanpa_ptk_ditolak(): void
    {
        foreach ([$this->rudi->user, $this->operator] as $pengguna) {
            $this->assertHak($pengguna, [
                'lihatRekapPresensiKelas' => false,
                'lihatRekapRombel X-A' => false,
                'lihatRekapLengkap X-A' => false,
                'lihatRekapSemuaRombel' => false,
                'lihatJamTidakTerisiPerGuru' => false,
                'lihatGerbangSemester X-A' => false,
            ]);
            $this->assertSame([], $this->policy()->pilihanRombel($pengguna));
        }
    }

    public function test_hak_yang_dirangkap_digabung(): void
    {
        $wali = app(WaliKelasService::class)->waliAktif($this->xa);
        app(WaliKelasService::class)->ganti($this->operator, $this->xa, ['ptk_id' => $this->sari->id, 'tanggal' => '2026-12-01', 'catatan' => 'Pergantian']);

        $this->assertNotNull($wali);
        $this->assertHak($this->sari->user, [
            'lihatRekapLengkap X-A' => true,
            'lihatRekapLengkap X-B' => false,
            'lihatRekapSemuaRombel' => true,
            'lihatGerbangSemester X-A' => true,
        ]);
        $this->assertSame([$this->xa->id => 'X-A', $this->xb->id => 'X-B'], $this->policy()->pilihanRombel($this->sari->user));
    }

    /**
     * @param  array<string, bool>  $harapan  "nama gate" atau "nama gate rombel" => boleh
     */
    private function assertHak(User $pengguna, array $harapan): void
    {
        $nyata = [];

        foreach (array_keys($harapan) as $kunci) {
            [$gate, $rombel] = array_pad(explode(' ', $kunci), 2, null);
            $nyata[$kunci] = $rombel === null
                ? $pengguna->can($gate)
                : $pengguna->can($gate, [$rombel === 'X-A' ? $this->xa : $this->xb]);
        }

        $this->assertSame($harapan, $nyata);
    }

    private function policy(): RekapPresensiKelasPolicy
    {
        return app(RekapPresensiKelasPolicy::class);
    }
}
