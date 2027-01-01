<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Catatan gerbang buatan permohonan yang masih aktif tidak bisa dikoreksi lewat
 * Presensi Harian selama semester tanggalnya belum berakhir. Permohonan dicatat
 * Senin 7 Desember 2026 pukul 07.10 oleh Sari, wali kelas X-A.
 */
class PermohonanKoreksiTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();

        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
    }

    public function test_catatan_dari_permohonan_aktif_tidak_bisa_dikoreksi_peran_apa_pun(): void
    {
        $permohonan = $this->catat();
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);
        $pesan = "Catatan ini berasal dari Permohonan #{$permohonan->id}. Batalkan permohonannya lebih dulu; bila Anda tidak berwenang, hubungi operator.";

        foreach ([$this->operator, $petugas, User::factory()->superAdmin()->create()] as $pelaku) {
            $this->assertSame(['status' => [$pesan]], $this->tolakan($pelaku, '2026-12-07', ['status' => 'sakit', 'alasan' => 'Surat dokter']));
            // Keterangan saja pun ditolak.
            $this->assertSame(['status' => [$pesan]], $this->tolakan($pelaku, '2026-12-07', ['status' => 'izin', 'keterangan' => 'Acara', 'alasan' => 'Rapikan']));
        }

        $rekap = $this->presensi('2026-12-07');
        $this->assertSame([StatusPresensi::Izin, "Permohonan #{$permohonan->id}"], [$rekap->status, $rekap->keterangan]);
        $this->assertSame(0, Activity::query()->where('event', 'presensi_dikoreksi')->count());
    }

    public function test_alpa_yang_diubah_menjadi_izin_oleh_permohonan_juga_terkunci(): void
    {
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->catat();

        $this->assertSame(StatusPresensi::Izin, $this->presensi('2026-12-07')->status);
        $this->assertArrayHasKey('status', $this->tolakan($this->operator, '2026-12-07', ['status' => 'alpa', 'alasan' => 'Salah']));
    }

    public function test_sesudah_permohonan_dibatalkan_koreksi_berjalan_seperti_biasa(): void
    {
        $permohonan = $this->catat();
        $this->tutupGerbang('2026-12-07 18:00:00');
        app(PermohonanPresensiService::class)->batalkan($this->operator, $permohonan);

        $this->koreksi($this->operator, '2026-12-07', ['status' => 'sakit', 'alasan' => 'Surat dokter']);

        $this->assertSame(StatusPresensi::Sakit, $this->presensi('2026-12-07')->status);
    }

    public function test_tanggal_yang_dipendekkan_bisa_dikoreksi_yang_masih_berlaku_tidak(): void
    {
        $permohonan = $this->catat('2026-12-04', '2026-12-07');
        $this->tutupGerbang('2026-12-07 18:00:00');
        app(PermohonanPresensiService::class)->pendekkan($this->operator, $permohonan, '2026-12-07');

        $this->koreksi($this->operator, '2026-12-07', ['status' => 'sakit', 'alasan' => 'Surat dokter']);

        $this->assertSame(StatusPresensi::Sakit, $this->presensi('2026-12-07')->status);
        $this->assertArrayHasKey('status', $this->tolakan($this->operator, '2026-12-04', ['status' => 'sakit', 'alasan' => 'Surat dokter']));
    }

    public function test_sesudah_semester_berakhir_catatan_permohonan_bisa_dikoreksi(): void
    {
        $this->pukul('2026-12-31 07:10:00');
        $this->catat('2026-12-31');
        $this->pukul('2027-01-04 09:00:00');

        $this->koreksi($this->operator, '2026-12-31', ['status' => 'sakit', 'alasan' => 'Surat dokter']);

        $this->assertSame(StatusPresensi::Sakit, $this->presensi('2026-12-31')->status);
    }

    private function catat(string $mulai = '2026-12-07', ?string $selesai = null): PermohonanPresensi
    {
        return app(PermohonanPresensiService::class)->catat($this->sari->user, [
            'siswa_id' => $this->andi->id, 'jenis' => 'izin',
            'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai ?? $mulai, 'alasan' => 'Acara keluarga',
        ]);
    }

    private function pukul(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
    }

    private function tutupGerbang(string $waktu): void
    {
        $this->pukul($waktu);
        app(PenutupanPresensiService::class)->jalankan();
    }

    private function presensi(string $tanggal): PresensiHarian
    {
        return PresensiHarian::query()->where('siswa_id', $this->andi->id)->where('tanggal', $tanggal)->sole();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function koreksi(User $pelaku, string $tanggal, array $data): void
    {
        app(PresensiGerbangService::class)->koreksi($pelaku, $this->presensi($tanggal), $data);
    }

    /**
     * Pesan penolakan koreksi, per kolom.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>
     */
    private function tolakan(User $pelaku, string $tanggal, array $data): array
    {
        try {
            $this->koreksi($pelaku, $tanggal, $data);
        } catch (ValidationException $galat) {
            return $galat->errors();
        }

        $this->fail('Koreksi seharusnya ditolak.');
    }
}
