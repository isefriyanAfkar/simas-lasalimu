<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\RencanaHariBatal;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\Feature\Domains\Attendance\TapKios;
use Tests\TestCase;

/**
 * Membatalkan dan memendekkan permohonan. Permohonan dicatat Senin 7
 * Desember 2026 pukul 07.10 oleh Sari, wali kelas X-A. Jam gerbang: masuk
 * sampai 07.15, pulang mulai 14.00, ditutup sesudah 17.00.
 */
class PermohonanPembatalanTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;
    use TapKios;

    private const string ALASAN = 'Menjenguk nenek di Kendari';

    private User $wali;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();

        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
        $this->wali = $this->sari->user;
    }

    public function test_tanggal_mendatang_dibatalkan_sebelum_berlaku(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-09');

        $hasil = $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(
            ['2026-12-08 Dibatalkan sebelum berlaku.', '2026-12-09 Dibatalkan sebelum berlaku.'],
            $this->ringkas($hasil),
        );
        $this->assertSame(['2026-12-08 dibatalkan', '2026-12-09 dibatalkan'], $this->hari($permohonan));
        $permohonan->refresh();
        $this->assertSame([$this->wali->id, '2026-12-07 07:10:00'], [$permohonan->dibatalkan_oleh, $permohonan->dibatalkan_pada?->format('Y-m-d H:i:s')]);
        $this->assertSame(2, $this->catat('2026-12-08', '2026-12-09')->hari->count());
    }

    public function test_belum_tap_dan_gerbang_belum_ditutup_catatan_ditarik(): void
    {
        $permohonan = $this->catat();

        $hasil = $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(['2026-12-07 Catatan izin dihapus; belum ada presensi.'], $this->ringkas($hasil));
        $this->assertNull($this->presensi('2026-12-07'));
        $this->assertTrue($this->tapKios($this->andi, '2026-12-07 07:14:00')->diterima);
    }

    public function test_tap_yang_ditolak_karena_izin_menjadi_jam_masuk(): void
    {
        $permohonan = $this->catat();
        $this->tapKios($this->andi, '2026-12-07 07:20:30');
        $this->pukul('2026-12-07 09:00:00');

        $this->service()->batalkan($this->wali, $permohonan);

        $rekap = $this->presensi('2026-12-07');
        $this->assertSame(
            [StatusPresensi::Hadir, '07:20:00', 5, null, SumberPresensi::Koreksi],
            [$rekap?->status, $rekap?->jam_masuk, $rekap?->menit_terlambat, $rekap?->keterangan, $rekap?->sumber],
        );
        $this->assertSame(['2026-12-07 dibatalkan'], $this->hari($permohonan));
    }

    public function test_pratinjau_menyebut_status_hasil_tanpa_menulis(): void
    {
        $permohonan = $this->catat('2026-12-07', '2026-12-08');
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        $this->pukul('2026-12-07 09:00:00');
        $log = Activity::query()->count();

        $hasil = $this->service()->rencanaPembatalan($this->wali, $permohonan);

        $this->assertSame(
            ['2026-12-07 Menjadi Terlambat 5 menit (tap pukul 07.20).', '2026-12-08 Dibatalkan sebelum berlaku.'],
            $this->ringkas($hasil),
        );
        $this->assertSame(['2026-12-07 diterapkan', '2026-12-08 menunggu'], $this->hari($permohonan));
        $this->assertSame(StatusPresensi::Izin, $this->presensi('2026-12-07')?->status);
        $this->assertSame($log, Activity::query()->count());
    }

    public function test_yang_dipakai_tap_pertama_yang_ditolak(): void
    {
        $permohonan = $this->catat();
        $this->tapKios($this->andi, '2026-12-07 07:12:00');
        $this->tapKios($this->andi, '2026-12-07 07:40:00');

        $this->service()->batalkan($this->wali, $permohonan);

        $rekap = $this->presensi('2026-12-07');
        $this->assertSame([StatusPresensi::Hadir, '07:12:00', 0], [$rekap?->status, $rekap?->jam_masuk, $rekap?->menit_terlambat]);
    }

    public function test_tap_pada_jam_pulang_menjadi_hadir_tanpa_jam_masuk(): void
    {
        $permohonan = $this->catat();
        $this->tapKios($this->andi, '2026-12-07 14:10:00');

        $hasil = $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(['2026-12-07 Menjadi Hadir, tanpa jam masuk (tap pukul 14.10, jam pulang).'], $this->ringkas($hasil));
        $rekap = $this->presensi('2026-12-07');
        $this->assertSame(
            [StatusPresensi::Hadir, null, '14:10:00', 'Tidak scan masuk.'],
            [$rekap?->status, $rekap?->jam_masuk, $rekap?->jam_pulang, $rekap?->keterangan],
        );
    }

    public function test_gerbang_sudah_ditutup_tanpa_tap_menjadi_alpa_dari_penutupan(): void
    {
        $permohonan = $this->catat();
        $this->tutupGerbang('2026-12-07 18:00:00');

        $hasil = $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(['2026-12-07 Menjadi Alpa.'], $this->ringkas($hasil));
        $rekap = $this->presensi('2026-12-07');
        $this->assertSame([StatusPresensi::Alpa, SumberPresensi::Otomatis], [$rekap?->status, $rekap?->sumber]);
    }

    public function test_gerbang_sudah_ditutup_tetapi_ada_tap_tetap_dari_jam_tap(): void
    {
        $permohonan = $this->catat();
        $this->tapKios($this->andi, '2026-12-07 07:14:00');
        $this->tutupGerbang('2026-12-07 18:00:00');

        $this->service()->batalkan($this->wali, $permohonan);

        $rekap = $this->presensi('2026-12-07');
        $this->assertSame([StatusPresensi::Hadir, '07:14:00', 0], [$rekap?->status, $rekap?->jam_masuk, $rekap?->menit_terlambat]);
    }

    public function test_tap_yang_ditolak_karena_sebab_lain_tidak_dihitung(): void
    {
        $permohonan = $this->catat();
        $this->assertSame('Presensi hari ini sudah ditutup pukul 17.00.', $this->tapKios($this->andi, '2026-12-07 17:30:00')->pesan);
        $this->tutupGerbang('2026-12-07 18:00:00');

        $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(StatusPresensi::Alpa, $this->presensi('2026-12-07')?->status);
    }

    public function test_catatan_yang_sudah_diubah_petugas_tidak_disentuh(): void
    {
        $permohonan = $this->catat();
        // Koreksi lewat layar ditolak selama permohonannya aktif, jadi catatannya diubah langsung.
        $this->presensi('2026-12-07')?->update(['status' => StatusPresensi::Sakit]);

        $hasil = $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(['2026-12-07 Presensinya sudah diubah petugas, tidak disentuh.'], $this->ringkas($hasil));
        $this->assertSame(StatusPresensi::Sakit, $this->presensi('2026-12-07')?->status);
        $this->assertSame(['2026-12-07 dibatalkan'], $this->hari($permohonan));
    }

    public function test_hari_yang_kini_libur_ditarik_tanpa_alpa(): void
    {
        $permohonan = $this->catat();
        $this->tutupGerbang('2026-12-07 18:00:00');
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);

        $this->service()->batalkan($this->wali, $permohonan);

        $this->assertNull($this->presensi('2026-12-07'));
    }

    public function test_hari_diskors_yang_ada_tap_tidak_disentuh(): void
    {
        $permohonan = $this->catat();
        $this->tapKios($this->andi, '2026-12-07 07:14:00');
        SkorsingSiswa::factory()->create(['siswa_id' => $this->andi->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);

        $hasil = $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(['2026-12-07 Hari itu libur, siswa diskors, atau belum masuk sekolah, dan ada tap kartu, tidak disentuh.'], $this->ringkas($hasil));
        $this->assertSame(StatusPresensi::Izin, $this->presensi('2026-12-07')?->status);
    }

    public function test_tanggal_sebelum_siswa_masuk_sekolah_ditarik_bukan_menjadi_alpa(): void
    {
        $this->andi->update(['tanggal_masuk' => '2026-12-04']);
        $permohonan = $this->catat('2026-12-03', '2026-12-04');
        $this->tutupGerbang('2026-12-07 07:11:00');

        $hasil = $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(
            ['2026-12-03 Catatan izin dihapus; belum ada presensi.', '2026-12-04 Menjadi Alpa.'],
            $this->ringkas($hasil),
        );
        $this->assertNull($this->presensi('2026-12-03'));
        $this->assertSame(StatusPresensi::Alpa, $this->presensi('2026-12-04')?->status);
    }

    public function test_wali_kelas_terikat_tujuh_hari_per_tanggal(): void
    {
        $permohonan = $this->catat('2026-12-01', '2026-12-07');
        $this->pukul('2026-12-10 09:00:00');

        $hasil = $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame([
            '2026-12-01 Lebih dari 7 hari yang lalu, tetap berlaku. Hubungi operator.',
            '2026-12-02 Lebih dari 7 hari yang lalu, tetap berlaku. Hubungi operator.',
            '2026-12-03 Catatan izin dihapus; belum ada presensi.',
            '2026-12-04 Catatan izin dihapus; belum ada presensi.',
            '2026-12-07 Catatan izin dihapus; belum ada presensi.',
        ], $this->ringkas($hasil));
        $this->assertSame(StatusPresensi::Izin, $this->presensi('2026-12-02')?->status);
        $this->assertNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_operator_tidak_terikat_tujuh_hari(): void
    {
        $permohonan = $this->catat('2026-12-01', '2026-12-07');
        $this->pukul('2026-12-10 09:00:00');

        $this->service()->batalkan($this->operator, $permohonan);

        $this->assertNull($this->presensi('2026-12-01'));
        $this->assertSame($this->operator->id, $permohonan->refresh()->dibatalkan_oleh);
    }

    public function test_tanggal_di_semester_yang_sudah_berakhir_tetap_berlaku(): void
    {
        $this->pukul('2026-12-31 07:10:00');
        $permohonan = $this->catat('2026-12-31', '2027-01-01');
        $this->pukul('2027-01-04 09:00:00');

        $hasil = $this->service()->batalkan($this->operator, $permohonan);

        $this->assertSame(
            ['2026-12-31 Semester sudah berakhir, tetap berlaku.', '2027-01-01 Dibatalkan sebelum berlaku.'],
            $this->ringkas($hasil),
        );
        $this->assertSame(StatusPresensi::Izin, $this->presensi('2026-12-31')?->status);
        $this->assertNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_ditolak_bila_tidak_ada_satu_tanggal_pun_yang_bisa_dibatalkan(): void
    {
        $permohonan = $this->catat('2026-12-01', '2026-12-01');
        $this->pukul('2026-12-10 09:00:00');

        $galat = $this->tolakan(fn () => $this->service()->batalkan($this->wali, $permohonan));

        $this->assertSame(['permohonan' => ['Tidak ada tanggal yang bisa dibatalkan: sudah lewat batas 7 hari. Hubungi operator.']], $galat);
        $this->assertSame(['2026-12-01 diterapkan'], $this->hari($permohonan));
    }

    public function test_memendekkan_hanya_membatalkan_mulai_tanggal_masuk(): void
    {
        $permohonan = $this->catat('2026-12-07', '2026-12-09');

        $hasil = $this->service()->pendekkan($this->wali, $permohonan, '2026-12-08');

        $this->assertSame(
            ['2026-12-08 Dibatalkan sebelum berlaku.', '2026-12-09 Dibatalkan sebelum berlaku.'],
            $this->ringkas($hasil),
        );
        $this->assertSame(['2026-12-07 diterapkan', '2026-12-08 dibatalkan', '2026-12-09 dibatalkan'], $this->hari($permohonan));
        $this->assertNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_memendekkan_tidak_memeriksa_batas_mundur_untuk_tanggal_sebelum_masuk(): void
    {
        $this->pukul('2027-01-11 07:10:00');
        $permohonan = $this->catat('2027-01-10', '2027-01-25');
        $this->pukul('2027-01-20 07:10:00');
        $this->service()->terapkanYangJatuhTempo();
        // 16 tanggal: sepuluh yang pertama adalah 10 sampai 19 Januari.
        $sebelum = $this->hari($permohonan);
        $presensiSebelum = PresensiHarian::query()->where('tanggal', '<', '2027-01-20')->orderBy('id')->get()->toArray();

        $hasil = $this->service()->pendekkan($this->wali, $permohonan, '2027-01-20');

        $this->assertSame(
            ['2027-01-20', '2027-01-21', '2027-01-22', '2027-01-23', '2027-01-24', '2027-01-25'],
            array_map(fn (RencanaHariBatal $satu): string => $satu->tanggal, $hasil),
        );
        $sesudah = $this->hari($permohonan);
        $this->assertSame(array_slice($sebelum, 0, 10), array_slice($sesudah, 0, 10));
        $this->assertSame(
            ['2027-01-20 dibatalkan', '2027-01-21 dibatalkan', '2027-01-22 dibatalkan', '2027-01-23 dibatalkan', '2027-01-24 dibatalkan', '2027-01-25 dibatalkan'],
            array_slice($sesudah, 10),
        );
        $this->assertSame($presensiSebelum, PresensiHarian::query()->where('tanggal', '<', '2027-01-20')->orderBy('id')->get()->toArray());
        $this->assertSame(StatusPresensi::Izin, $this->presensi('2027-01-11')?->status);
        $this->assertNull($this->presensi('2027-01-20'));
    }

    public function test_memendekkan_sejak_tanggal_mulai_membatalkan_seluruhnya(): void
    {
        $permohonan = $this->catat('2026-12-07', '2026-12-08');

        $this->service()->pendekkan($this->wali, $permohonan, '2026-12-07');

        $this->assertNotNull($permohonan->refresh()->dibatalkan_pada);
    }

    public function test_tanggal_masuk_sesudah_rentang_ditolak(): void
    {
        $permohonan = $this->catat('2026-12-07', '2026-12-08');

        $galat = $this->tolakan(fn () => $this->service()->pendekkan($this->wali, $permohonan, '2026-12-09'));

        $this->assertSame(['tanggal_masuk' => ['Tanggal masuk harus di dalam rentang permohonan (sampai 2026-12-08).']], $galat);
        $this->assertSame(['2026-12-07 diterapkan', '2026-12-08 menunggu'], $this->hari($permohonan));
    }

    public function test_hak_membatalkan_mengikuti_wali_rombel_siswa_saat_ini(): void
    {
        $waliXb = WaliKelas::factory()->create(['rombel_id' => $this->xb->id, 'ptk_id' => $this->darto->id])->ptk->user;
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);
        $permohonan = $this->catat('2026-12-08', '2026-12-08');

        foreach ([$waliXb, $petugas, $this->hafida->user] as $pelaku) {
            $this->assertThrows(fn () => $this->service()->batalkan($pelaku, $permohonan), AuthorizationException::class);
        }

        PenempatanRombel::query()->where('siswa_id', $this->andi->id)->update(['rombel_id' => $this->xb->id]);

        $this->assertThrows(fn () => $this->service()->batalkan($this->wali, $permohonan), AuthorizationException::class);
        $this->assertSame(['2026-12-08 menunggu'], $this->hari($permohonan));

        $this->service()->batalkan($waliXb, $permohonan);

        $this->assertSame(['2026-12-08 dibatalkan'], $this->hari($permohonan));
    }

    public function test_super_admin_boleh_membatalkan(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-08');

        $this->service()->batalkan(User::factory()->superAdmin()->create(), $permohonan);

        $this->assertSame(['2026-12-08 dibatalkan'], $this->hari($permohonan));
    }

    public function test_yang_sudah_dibatalkan_tidak_bisa_dibatalkan_lagi(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-08');
        $this->service()->batalkan($this->wali, $permohonan);

        $galat = $this->tolakan(fn () => $this->service()->batalkan($this->operator, $permohonan));

        $this->assertSame(['permohonan' => ['Permohonan ini sudah dibatalkan.']], $galat);
        $this->assertSame($this->wali->id, $permohonan->refresh()->dibatalkan_oleh);
    }

    public function test_pembatalan_dan_pemendekan_masuk_log_tanpa_alasan_izin(): void
    {
        $permohonan = $this->catat('2026-12-07', '2026-12-08');

        $this->service()->pendekkan($this->wali, $permohonan, '2026-12-08');
        $this->service()->batalkan($this->wali, $permohonan);

        $log = Activity::query()->whereIn('event', ['permohonan_dipendekkan', 'permohonan_dibatalkan'])->orderBy('id')->get();
        $this->assertSame(['permohonan_dipendekkan', 'permohonan_dibatalkan'], $log->pluck('event')->all());
        $this->assertSame([$this->wali->id, $this->wali->id], $log->pluck('causer_id')->all());
        $this->assertSame([1, 1], $log->map(fn (Activity $satu): int => $satu->properties['jumlah_hari'])->all());
        $this->assertSame(0, Activity::query()->where('properties', 'like', '%'.self::ALASAN.'%')->count());
    }

    public function test_galat_pada_satu_tanggal_membatalkan_seluruh_pembatalan(): void
    {
        $permohonan = $this->catat('2026-12-03', '2026-12-04');
        $this->tutupGerbang('2026-12-07 07:11:00');
        $sekali = false;
        PresensiHarian::updating(function (PresensiHarian $rekap) use (&$sekali): void {
            if (! $sekali && $rekap->tanggal->toDateString() === '2026-12-04') {
                $sekali = true;

                throw new RuntimeException('Koneksi putus.');
            }
        });

        $this->assertThrows(fn () => $this->service()->batalkan($this->wali, $permohonan), RuntimeException::class);

        $this->assertTrue($sekali);
        $this->assertSame(['2026-12-03 diterapkan', '2026-12-04 diterapkan'], $this->hari($permohonan));
        $this->assertSame(StatusPresensi::Izin, $this->presensi('2026-12-03')?->status);
    }

    private function catat(string $mulai = '2026-12-07', ?string $selesai = null, ?Siswa $siswa = null): PermohonanPresensi
    {
        return $this->service()->catat($this->wali, [
            'siswa_id' => ($siswa ?? $this->andi)->id, 'jenis' => 'izin',
            'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai ?? $mulai, 'alasan' => self::ALASAN,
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

    private function presensi(string $tanggal): ?PresensiHarian
    {
        return PresensiHarian::query()->where('siswa_id', $this->andi->id)->where('tanggal', $tanggal)->first();
    }

    /**
     * "tanggal status" setiap hari.
     *
     * @return list<string>
     */
    private function hari(PermohonanPresensi $permohonan): array
    {
        return $permohonan->hari()->get()
            ->map(fn (PermohonanPresensiHari $hari): string => $hari->tanggal->toDateString().' '.$hari->status->value)
            ->values()->all();
    }

    /**
     * @param  list<RencanaHariBatal>  $rencana
     * @return list<string>
     */
    private function ringkas(array $rencana): array
    {
        return array_map(fn (RencanaHariBatal $satu): string => "{$satu->tanggal} {$satu->keterangan()}", $rencana);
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

    private function service(): PermohonanPresensiService
    {
        return app(PermohonanPresensiService::class);
    }
}
