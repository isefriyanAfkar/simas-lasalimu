<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Events\PresensiDihapus;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Bagian PresensiGerbangService yang dipakai permohonan izin: membaca catatan
 * dan tap yang ditolak, menarik catatan izin, dan mengembalikannya. Hari ini
 * Senin 7 Desember 2026 pukul 07.10 (JadwalMengajarContoh); Andi dicatat
 * Izin, lalu kios dipakai sungguhan.
 */
class PresensiGerbangIzinTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private ?User $perangkat = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
    }

    public function test_koreksi_dengan_status_yang_sudah_berubah_ditolak_tanpa_mengubah_apa_pun(): void
    {
        $rekap = $this->catatIzin($this->andi);

        $galat = $this->tolakan(fn () => $this->service()->koreksi(
            $this->operator, $rekap, ['status' => 'sakit', 'alasan' => 'Surat dokter'], StatusPresensi::Alpa,
        ));

        $this->assertSame(['status' => ['Presensi ini baru saja diubah petugas lain. Periksa lagi.']], $galat);
        $this->assertSame(StatusPresensi::Izin, $rekap->refresh()->status);
    }

    public function test_koreksi_dengan_status_yang_masih_cocok_berjalan(): void
    {
        $rekap = $this->catatIzin($this->andi);

        $this->service()->koreksi($this->operator, $rekap, ['status' => 'sakit', 'alasan' => 'Surat dokter'], StatusPresensi::Izin);

        $this->assertSame(StatusPresensi::Sakit, $rekap->refresh()->status);
    }

    public function test_catatan_siswa_dibaca_per_siswa_dan_tanggal(): void
    {
        $rekap = $this->catatIzin($this->andi);

        $this->assertSame($rekap->id, $this->service()->catatanSiswa($this->andi->id, '2026-12-07')?->id);
        $this->assertNull($this->service()->catatanSiswa($this->budi->id, '2026-12-07'));
        $this->assertNull($this->service()->catatanSiswa($this->andi->id, '2026-12-08'));
    }

    public function test_jam_tap_pertama_yang_ditolak_sesudah_izin_diterapkan(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->tap($this->andi, '07:20:00');
        $this->tap($this->andi, '07:30:00');

        $this->assertSame('07:20:00', $this->service()->jamTapDitolakPertama($rekap, $this->pada('07:10:00')));
        $this->assertSame('07:30:00', $this->service()->jamTapDitolakPertama($rekap, $this->pada('07:25:00')));
        $this->assertNull($this->service()->jamTapDitolakPertama($rekap, $this->pada('08:00:00')));
    }

    public function test_ada_scan_hanya_sesudah_kartu_ditap(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->assertFalse($this->service()->adaScan($rekap));

        $this->tap($this->andi, '07:20:00');

        $this->assertTrue($this->service()->adaScan($rekap));
    }

    public function test_gerbang_ditutup_sesudah_penutupan_hari_itu(): void
    {
        $this->assertFalse($this->service()->gerbangSudahDitutup('2026-12-07'));

        $this->tutupGerbang();

        $this->assertTrue($this->service()->gerbangSudahDitutup('2026-12-07'));
    }

    public function test_catatan_izin_ditarik_tercatat_di_log_dan_diumumkan(): void
    {
        $rekap = $this->catatIzin($this->andi);
        Event::fake([PresensiDihapus::class]);

        $this->service()->tarikCatatan($this->operator, $rekap, StatusPresensi::Izin, 'Permohonan #1 dibatalkan');

        $this->assertNull(PresensiHarian::query()->find($rekap->id));
        $log = Activity::query()->where('event', 'catatan_izin_ditarik')->sole();
        $this->assertTrue($log->causer->is($this->operator));
        $this->assertSame('izin', $log->attribute_changes['old']['status']);
        $this->assertSame('Permohonan #1 dibatalkan', $log->properties['alasan']);
        Event::assertDispatched(PresensiDihapus::class, fn (PresensiDihapus $event): bool => [$event->tanggal, $event->siswaId] === ['2026-12-07', [$this->andi->id]]);
    }

    public function test_catatan_yang_statusnya_sudah_berubah_tidak_ditarik(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->service()->koreksi($this->operator, $rekap, ['status' => 'sakit', 'alasan' => 'Surat dokter']);

        $galat = $this->tolakan(fn () => $this->service()->tarikCatatan($this->operator, $rekap, StatusPresensi::Izin, 'Permohonan #1 dibatalkan'));

        $this->assertSame(['status' => ['Presensi ini baru saja diubah petugas lain. Periksa lagi.']], $galat);
        $this->assertNotNull(PresensiHarian::query()->find($rekap->id));
    }

    public function test_catatan_yang_ditunjuk_scan_tidak_ditarik(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->tap($this->andi, '07:20:00');

        $galat = $this->tolakan(fn () => $this->service()->tarikCatatan($this->operator, $rekap, StatusPresensi::Izin, 'Permohonan #1 dibatalkan'));

        $this->assertSame(['status' => ['Catatan ini sudah ditunjuk scan kartu, jadi tidak bisa ditarik.']], $galat);
        $this->assertNotNull(PresensiHarian::query()->find($rekap->id));
    }

    public function test_catatan_pada_hari_sekolah_yang_sudah_ditutup_tidak_ditarik(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->tutupGerbang();

        $galat = $this->tolakan(fn () => $this->service()->tarikCatatan($this->operator, $rekap, StatusPresensi::Izin, 'Permohonan #1 dibatalkan'));

        $this->assertSame(['status' => ['Presensi gerbang hari itu sudah ditutup, jadi catatan tidak bisa ditarik.']], $galat);
        $this->assertNotNull(PresensiHarian::query()->find($rekap->id));
    }

    public function test_sesudah_ditutup_catatan_tetap_bisa_ditarik_bila_hari_itu_kini_libur(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->tutupGerbang();
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);

        $this->service()->tarikCatatan($this->operator, $rekap, StatusPresensi::Izin, 'Permohonan #1 dibatalkan');

        $this->assertNull(PresensiHarian::query()->find($rekap->id));
    }

    public function test_sesudah_ditutup_catatan_tetap_bisa_ditarik_bila_siswa_diskors(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->tutupGerbang();
        SkorsingSiswa::factory()->create(['siswa_id' => $this->andi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);

        $this->service()->tarikCatatan($this->operator, $rekap, StatusPresensi::Izin, 'Permohonan #1 dibatalkan');

        $this->assertNull(PresensiHarian::query()->find($rekap->id));
    }

    public function test_dikembalikan_tanpa_tap_menjadi_alpa_otomatis(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->tutupGerbang();
        Event::fake([PresensiTercatat::class]);

        $this->service()->kembalikanDariIzin($this->operator, $rekap, StatusPresensi::Izin, null, 'Permohonan #1 dibatalkan');

        $rekap->refresh();
        $this->assertSame(
            [StatusPresensi::Alpa, SumberPresensi::Otomatis, null, null, null],
            [$rekap->status, $rekap->sumber, $rekap->jam_masuk, $rekap->jam_pulang, $rekap->keterangan],
        );
        $this->assertSame(1, Activity::query()->where('event', 'presensi_dikembalikan')->count());
        Event::assertDispatched(PresensiTercatat::class, fn (PresensiTercatat $event): bool => [$event->presensiHarianId, $event->jenis] === [$rekap->id, JenisKejadianPresensi::Koreksi]);
    }

    public function test_dikembalikan_dengan_tap_pulang_menjadi_hadir_tanpa_jam_masuk(): void
    {
        $rekap = $this->catatIzin($this->andi);

        $this->service()->kembalikanDariIzin($this->operator, $rekap, StatusPresensi::Izin, '15:05:00', 'Permohonan #1 dibatalkan');

        $rekap->refresh();
        $this->assertSame(
            [StatusPresensi::Hadir, SumberPresensi::Koreksi, null, '15:05:00', 'Tidak scan masuk.'],
            [$rekap->status, $rekap->sumber, $rekap->jam_masuk, $rekap->jam_pulang, $rekap->keterangan],
        );
    }

    public function test_yang_statusnya_sudah_berubah_tidak_dikembalikan(): void
    {
        $rekap = $this->catatIzin($this->andi);
        $this->service()->koreksi($this->operator, $rekap, ['status' => 'sakit', 'alasan' => 'Surat dokter']);

        $galat = $this->tolakan(fn () => $this->service()->kembalikanDariIzin($this->operator, $rekap, StatusPresensi::Izin, null, 'Permohonan #1 dibatalkan'));

        $this->assertSame(['status' => ['Presensi ini baru saja diubah petugas lain. Periksa lagi.']], $galat);
        $this->assertSame(StatusPresensi::Sakit, $rekap->refresh()->status);
    }

    private function catatIzin(Siswa $siswa): PresensiHarian
    {
        return $this->service()->catatManual($this->operator, [
            'kelompok' => 'siswa', 'orang_id' => $siswa->id, 'tanggal' => '2026-12-07', 'status' => 'izin', 'keterangan' => 'Permohonan #1',
        ]);
    }

    private function tap(Siswa $siswa, string $jam): void
    {
        if ($this->perangkat === null) {
            $this->perangkat = User::factory()->create();
            $this->perangkat->assignRole(Peran::PerangkatPresensi->value);
        }

        $kartu = KartuPresensi::query()->where('siswa_id', $siswa->id)->first()
            ?? KartuPresensi::factory()->create(['siswa_id' => $siswa->id]);
        $this->travelTo($this->pada($jam));

        $hasil = $this->service()->pindai($this->perangkat, $kartu->kode);

        $this->assertSame('Sudah tercatat Izin hari ini. Hubungi petugas presensi.', $hasil->pesan);
    }

    private function pada(string $jam): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-12-07 {$jam}", 'Asia/Jakarta');
    }

    private function tutupGerbang(): void
    {
        $this->travelTo($this->pada('18:00:00'));

        app(PenutupanPresensiService::class)->jalankan();
    }

    /**
     * @return array<string, list<string>>
     */
    private function tolakan(callable $aksi): array
    {
        try {
            $aksi();
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        $this->fail('Aksi tidak ditolak.');
    }

    private function service(): PresensiGerbangService
    {
        return app(PresensiGerbangService::class);
    }
}
