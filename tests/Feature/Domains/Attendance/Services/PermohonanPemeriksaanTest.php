<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Enums\PemeriksaanPermohonan;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\RencanaHariBatal;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\Feature\Domains\Attendance\TapKios;
use Tests\TestCase;

/**
 * Pemeriksaan permohonan oleh operator. Permohonan dicatat Senin 7 Desember
 * 2026 pukul 07.10 oleh Sari, wali kelas X-A.
 */
class PermohonanPemeriksaanTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;
    use TapKios;

    private const string ALASAN = 'Menjenguk nenek di Kendari';

    private const string PENOLAKAN = 'Nomor orang tua tidak membenarkan';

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

    public function test_konfirmasi_hanya_menandai(): void
    {
        $permohonan = $this->catat('2026-12-07', '2026-12-08');
        $sebelum = PresensiHarian::query()->get()->toArray();
        $this->pukul('2026-12-07 09:00:00');

        $this->service()->konfirmasi($this->operator, $permohonan);

        $permohonan->refresh();
        $this->assertSame(
            [PemeriksaanPermohonan::Dikonfirmasi, $this->operator->id, '2026-12-07 09:00:00', null],
            [$permohonan->pemeriksaan, $permohonan->diperiksa_oleh, $permohonan->diperiksa_pada?->format('Y-m-d H:i:s'), $permohonan->dibatalkan_pada],
        );
        $this->assertSame($sebelum, PresensiHarian::query()->get()->toArray());
        $this->assertSame(['2026-12-07 diterapkan', '2026-12-08 menunggu'], $this->hari($permohonan));
        $this->assertSame($this->operator->id, Activity::query()->where('event', 'permohonan_dikonfirmasi')->sole()->causer_id);
    }

    public function test_belum_diperiksa_tidak_menahan_tanggal_mendatang(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-08');
        $this->pukul('2026-12-08 00:15:00');

        $this->service()->terapkanYangJatuhTempo();

        $this->assertSame(['2026-12-08 diterapkan'], $this->hari($permohonan));
    }

    public function test_menolak_membatalkan_semua_tanggal_lewat_jalur_pembatalan(): void
    {
        $permohonan = $this->catat('2026-12-07', '2026-12-08');
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        $this->pukul('2026-12-07 09:00:00');

        $hasil = $this->service()->tolak($this->operator, $permohonan, '  '.self::PENOLAKAN.'  ');

        $this->assertSame(
            ['Menjadi Terlambat 5 menit (tap pukul 07.20).', 'Dibatalkan sebelum berlaku.'],
            array_map(fn (RencanaHariBatal $satu): string => $satu->keterangan(), $hasil),
        );
        $permohonan->refresh();
        $this->assertSame(
            [PemeriksaanPermohonan::Ditolak, $this->operator->id, self::PENOLAKAN],
            [$permohonan->pemeriksaan, $permohonan->diperiksa_oleh, $permohonan->alasan_penolakan],
        );
        $this->assertSame(StatusPresensi::Hadir, PresensiHarian::query()->sole()->status);
        $this->assertSame(['2026-12-07 dibatalkan', '2026-12-08 dibatalkan'], $this->hari($permohonan));
        $this->assertSame([true, true], PermohonanPresensiHari::query()->orderBy('tanggal')->pluck('ditolak')->all());

        $this->pukul('2026-12-08 00:15:00');
        $this->service()->terapkanYangJatuhTempo();

        $this->assertSame(1, PresensiHarian::query()->count());
        $this->assertSame(0, Activity::query()->where('properties', 'like', '%'.self::PENOLAKAN.'%')->orWhere('attribute_changes', 'like', '%'.self::PENOLAKAN.'%')->count());
        $this->assertSame(1, Activity::query()->where('event', 'permohonan_ditolak')->count());
    }

    public function test_tanggal_yang_ditolak_tidak_bisa_dicatat_ulang_wali_kelas(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-08');
        $this->service()->tolak($this->operator, $permohonan, self::PENOLAKAN);

        $galat = $this->tolakan(fn () => $this->catat('2026-12-08', '2026-12-08'));

        $this->assertSame(['tanggal_mulai' => ['Tanggal 2026-12-08 pernah ditolak operator. Hubungi operator.']], $galat);
    }

    public function test_alasan_penolakan_wajib(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-08');

        $galat = $this->tolakan(fn () => $this->service()->tolak($this->operator, $permohonan, '   '));

        $this->assertSame(['alasan' => ['Alasan penolakan wajib diisi.']], $galat);
        $this->assertSame(PemeriksaanPermohonan::BelumDiperiksa, $permohonan->refresh()->pemeriksaan);
        $this->assertSame(['2026-12-08 menunggu'], $this->hari($permohonan));
    }

    public function test_operator_menolak_tanpa_batas_tujuh_hari(): void
    {
        $permohonan = $this->catat('2026-12-01', '2026-12-01');
        $this->pukul('2026-12-20 09:00:00');

        $this->service()->tolak($this->operator, $permohonan, self::PENOLAKAN);

        $this->assertSame(0, PresensiHarian::query()->count());
        $this->assertSame(['2026-12-01 dibatalkan'], $this->hari($permohonan));
    }

    public function test_ditolak_seluruhnya_bila_sebagian_tanggal_di_semester_yang_sudah_berakhir(): void
    {
        $this->pukul('2026-12-31 07:10:00');
        $permohonan = $this->catat('2026-12-31', '2027-01-01');
        $this->pukul('2027-01-04 09:00:00');

        $galat = $this->tolakan(fn () => $this->service()->tolak($this->operator, $permohonan, self::PENOLAKAN));

        $this->assertSame(['permohonan' => ['Sebagian tanggal permohonan ini ada di semester yang sudah berakhir, jadi tidak bisa ditolak.']], $galat);
        $this->assertSame(PemeriksaanPermohonan::BelumDiperiksa, $permohonan->refresh()->pemeriksaan);
        $this->assertSame(['2026-12-31 diterapkan', '2027-01-01 menunggu'], $this->hari($permohonan));
    }

    public function test_hanya_operator_dan_super_admin_yang_boleh_memeriksa(): void
    {
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);
        $permohonan = $this->catat('2026-12-08', '2026-12-08');

        foreach ([$this->wali, $petugas] as $pelaku) {
            $this->assertThrows(fn () => $this->service()->konfirmasi($pelaku, $permohonan), AuthorizationException::class);
            $this->assertThrows(fn () => $this->service()->tolak($pelaku, $permohonan, self::PENOLAKAN), AuthorizationException::class);
        }

        $this->assertSame(PemeriksaanPermohonan::BelumDiperiksa, $permohonan->refresh()->pemeriksaan);

        $this->service()->konfirmasi(User::factory()->superAdmin()->create(), $permohonan);

        $this->assertSame(PemeriksaanPermohonan::Dikonfirmasi, $permohonan->refresh()->pemeriksaan);
    }

    public function test_pemeriksa_kedua_mendapat_pesan_bukan_menimpa(): void
    {
        $kedua = User::factory()->operator()->create();
        $permohonan = $this->catat('2026-12-08', '2026-12-08');
        $salinanLama = PermohonanPresensi::query()->findOrFail($permohonan->id);
        $this->service()->konfirmasi($this->operator, $permohonan);

        foreach ([
            fn () => $this->service()->tolak($kedua, $salinanLama, self::PENOLAKAN),
            fn () => $this->service()->konfirmasi($kedua, $salinanLama),
        ] as $aksi) {
            $this->assertSame(['permohonan' => ['Permohonan ini sudah diperiksa: Dikonfirmasi.']], $this->tolakan($aksi));
        }

        $this->assertSame($this->operator->id, $permohonan->refresh()->diperiksa_oleh);
        $this->assertSame(['2026-12-08 menunggu'], $this->hari($permohonan));
    }

    public function test_yang_ditolak_tidak_bisa_dikonfirmasi(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-08');
        $this->service()->tolak($this->operator, $permohonan, self::PENOLAKAN);

        $galat = $this->tolakan(fn () => $this->service()->konfirmasi($this->operator, $permohonan));

        $this->assertSame(['permohonan' => ['Permohonan ini sudah diperiksa: Ditolak.']], $galat);
    }

    public function test_yang_dikonfirmasi_masih_bisa_dibatalkan(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-08');
        $this->service()->konfirmasi($this->operator, $permohonan);

        $this->service()->batalkan($this->wali, $permohonan);

        $this->assertSame(['2026-12-08 dibatalkan'], $this->hari($permohonan));
        $this->assertSame(PemeriksaanPermohonan::Dikonfirmasi, $permohonan->refresh()->pemeriksaan);
    }

    public function test_memendekkan_tidak_mengubah_hasil_pemeriksaan(): void
    {
        $permohonan = $this->catat('2026-12-07', '2026-12-08');
        $this->service()->konfirmasi($this->operator, $permohonan);

        $this->service()->pendekkan($this->wali, $permohonan, '2026-12-08');

        $permohonan->refresh();
        $this->assertSame([PemeriksaanPermohonan::Dikonfirmasi, $this->operator->id], [$permohonan->pemeriksaan, $permohonan->diperiksa_oleh]);
    }

    public function test_yang_sudah_dibatalkan_tidak_bisa_diperiksa(): void
    {
        $permohonan = $this->catat('2026-12-08', '2026-12-08');
        $this->service()->batalkan($this->wali, $permohonan);

        $galat = $this->tolakan(fn () => $this->service()->konfirmasi($this->operator, $permohonan));

        $this->assertSame(['permohonan' => ['Permohonan ini sudah dibatalkan.']], $galat);
        $this->assertSame(PemeriksaanPermohonan::BelumDiperiksa, $permohonan->refresh()->pemeriksaan);
    }

    private function catat(string $mulai, string $selesai): PermohonanPresensi
    {
        return $this->service()->catat($this->wali, [
            'siswa_id' => $this->andi->id, 'jenis' => 'izin', 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai, 'alasan' => self::ALASAN,
        ]);
    }

    private function pukul(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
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
