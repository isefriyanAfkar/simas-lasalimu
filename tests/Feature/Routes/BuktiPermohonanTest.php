<?php

namespace Tests\Feature\Routes;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Bukti permohonan disajikan lewat rute berizin (permohonan.bukti) hanya
 * kepada wali kelas aktif siswa saat ini, operator, dan super admin. Sari wali
 * kelas X-A; Andi siswa X-A.
 */
class BuktiPermohonanTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private const string PATH = 'bukti-permohonan/2026/contoh.png';

    private WaliKelas $waliKelas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        Storage::fake('local');
        $this->waliKelas = WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
    }

    private function permohonan(?string $path = self::PATH): PermohonanPresensi
    {
        if ($path !== null) {
            Storage::disk('local')->put($path, (string) base64_decode(self::PNG));
        }

        return PermohonanPresensi::factory()->create([
            'siswa_id' => $this->andi->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $this->xa->id,
            'bukti_path' => $path,
        ]);
    }

    private function rute(PermohonanPresensi $permohonan): string
    {
        return route('permohonan.bukti', $permohonan);
    }

    public function test_pengunjung_yang_belum_masuk_diarahkan_ke_halaman_masuk(): void
    {
        $permohonan = $this->permohonan();

        $this->get($this->rute($permohonan))->assertRedirect();
        $this->assertGuest();
    }

    public function test_wali_kelas_operator_dan_super_admin_membuka_bukti_dengan_header_aman(): void
    {
        $permohonan = $this->permohonan();

        foreach ([
            'wali kelas' => $this->sari->user,
            'operator' => $this->operator,
            'super admin' => User::factory()->superAdmin()->create(),
        ] as $nama => $akun) {
            $respons = $this->actingAs($akun)->get($this->rute($permohonan));

            $respons->assertOk();
            $respons->assertHeader('Content-Type', 'image/png');
            $respons->assertHeader('X-Content-Type-Options', 'nosniff');
            $cache = array_map(trim(...), explode(',', (string) $respons->headers->get('Cache-Control')));
            sort($cache);
            $this->assertSame(['no-store', 'private'], $cache, $nama);
            $this->assertSame("inline; filename=bukti-permohonan-{$permohonan->id}.png", $respons->headers->get('Content-Disposition'), $nama);
            $respons->assertStreamedContent((string) base64_decode(self::PNG));
        }
    }

    public function test_wali_lama_guru_lain_petugas_presensi_dan_kepala_sekolah_ditolak(): void
    {
        $permohonan = $this->permohonan();
        $this->waliKelas->update(['ptk_id' => $this->darto->id]);

        $piket = $this->guruContoh('Piket');
        $piket->user->assignRole(Peran::PetugasPresensi->value);
        $kepala = $this->guruContoh('Kepala');
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $kepala->id;
        $pengaturan->save();

        foreach ([
            'wali lama' => $this->sari->user,
            'guru lain' => $this->hafida->user,
            'petugas presensi' => $piket->user,
            'kepala sekolah' => $kepala->user,
            'siswanya sendiri' => $this->andi->user,
            'akun tanpa peran' => User::factory()->create(),
        ] as $nama => $akun) {
            $this->assertSame(403, $this->actingAs($akun)->get($this->rute($permohonan))->status(), $nama);
        }

        $this->actingAs($this->darto->user)->get($this->rute($permohonan))->assertOk();
    }

    public function test_sesudah_siswa_pindah_rombel_hak_mengikuti_wali_rombel_barunya(): void
    {
        $permohonan = $this->permohonan();
        WaliKelas::factory()->create(['rombel_id' => $this->xb->id, 'ptk_id' => $this->hafida->id]);

        PenempatanRombel::query()->where('siswa_id', $this->andi->id)->update(['rombel_id' => $this->xb->id]);

        $this->actingAs($this->sari->user)->get($this->rute($permohonan))->assertForbidden();
        $this->actingAs($this->hafida->user)->get($this->rute($permohonan))->assertOk();
    }

    public function test_akun_yang_dinonaktifkan_dengan_sesi_masih_hidup_ditolak(): void
    {
        $permohonan = $this->permohonan();

        // Super admin lolos lewat Gate::before, jadi status aktifnya diperiksa rutenya sendiri.
        foreach ([$this->sari->user, $this->operator, User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get($this->rute($permohonan))->assertOk();

            $akun->update(['status_aktif' => false]);

            $this->get($this->rute($permohonan))->assertForbidden();
        }
    }

    public function test_tanpa_bukti_berkas_hilang_path_di_luar_folder_dan_isi_tak_sah_memberi_404(): void
    {
        Storage::disk('local')->put('rahasia/akta.png', (string) base64_decode(self::PNG));
        Storage::disk('local')->put('bukti-permohonan/2026/palsu.png', '<html><script>alert(1)</script></html>');
        $this->actingAs($this->operator);

        foreach ([
            'tanpa bukti' => null,
            'berkas hilang' => 'bukti-permohonan/2026/tidak-ada.png',
            'di luar folder' => 'rahasia/akta.png',
            'naik folder' => 'bukti-permohonan/2026/../../rahasia/akta.png',
            'isi bukan jpg png pdf' => 'bukti-permohonan/2026/palsu.png',
        ] as $nama => $path) {
            $permohonan = PermohonanPresensi::factory()->create([
                'siswa_id' => $this->andi->id,
                'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
                'bukti_path' => $path,
            ]);

            $this->assertSame(404, $this->get($this->rute($permohonan))->status(), $nama);
        }
    }

    public function test_permohonan_yang_tidak_ada_memberi_404(): void
    {
        $this->actingAs($this->operator)->get('/permohonan/999999/bukti')->assertNotFound();
    }
}
