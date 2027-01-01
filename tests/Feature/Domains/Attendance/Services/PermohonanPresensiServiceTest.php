<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Enums\KeadaanAwal;
use App\Domains\Attendance\Enums\PemeriksaanPermohonan;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Mencatat permohonan izin atau sakit oleh wali kelas dan menerapkannya ke
 * presensi gerbang. Hari ini Senin 7 Desember 2026 pukul 07.10; presensi
 * berlaku mulai Selasa 1 Desember. Sari adalah wali kelas X-A.
 */
class PermohonanPresensiServiceTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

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

    public function test_izin_hari_ini_langsung_tercatat_di_gerbang(): void
    {
        $permohonan = $this->catat($this->andi);

        $this->assertSame(
            [$this->andi->id, $this->xa->id, $this->ganjil->tahun_ajaran_id, self::ALASAN, $this->wali->id, PemeriksaanPermohonan::BelumDiperiksa],
            [$permohonan->siswa_id, $permohonan->rombel_id, $permohonan->tahun_ajaran_id, $permohonan->alasan, $permohonan->diajukan_oleh, $permohonan->pemeriksaan],
        );
        $rekap = $this->presensi($this->andi, '2026-12-07');
        $this->assertSame(
            [StatusPresensi::Izin, SumberPresensi::Manual, "Permohonan #{$permohonan->id}", $this->wali->id],
            [$rekap->status, $rekap->sumber, $rekap->keterangan, $rekap->dicatat_oleh],
        );
        $hari = $permohonan->hari->sole();
        $this->assertSame(
            [StatusPermohonanHari::Diterapkan, KeadaanAwal::Kosong, $rekap->id, '2026-12-07 07:10:00'],
            [$hari->status, $hari->keadaan_awal, $hari->presensi_harian_id, $hari->diterapkan_pada?->format('Y-m-d H:i:s')],
        );
    }

    public function test_sakit_dicatat_sebagai_sakit(): void
    {
        $this->catat($this->andi, ['jenis' => 'sakit']);

        $this->assertSame(StatusPresensi::Sakit, $this->presensi($this->andi, '2026-12-07')?->status);
    }

    public function test_alasan_wali_kelas_tidak_pernah_masuk_log_atau_presensi(): void
    {
        $this->tutupGerbangSampaiKemarin();

        $this->catat($this->andi, ['tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-12-07']);

        $this->assertStringNotContainsString(self::ALASAN, json_encode(Activity::query()->get()->toArray(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(self::ALASAN, json_encode(PresensiHarian::query()->get()->toArray(), JSON_THROW_ON_ERROR));
        $log = Activity::query()->where('event', 'permohonan_dicatat')->sole();
        $this->assertTrue($log->causer->is($this->wali));
        $this->assertSame(
            ['siswa_id' => $this->andi->id, 'jenis' => 'izin', 'tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-12-07', 'jumlah_hari' => 4],
            $log->properties->only(['siswa_id', 'jenis', 'tanggal_mulai', 'tanggal_selesai', 'jumlah_hari'])->all(),
        );
    }

    public function test_alpa_dari_penutupan_dikoreksi_menjadi_izin(): void
    {
        $this->tutupGerbangSampaiKemarin();
        $this->assertSame(StatusPresensi::Alpa, $this->presensi($this->andi, '2026-12-04')?->status);

        $permohonan = $this->catat($this->andi, ['tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-12-04']);

        $this->assertSame(StatusPresensi::Izin, $this->presensi($this->andi, '2026-12-04')?->status);
        $this->assertSame(KeadaanAwal::Alpa, $permohonan->hari->sole()->keadaan_awal);
    }

    /**
     * @param  array<string, mixed>  $kolom
     */
    #[DataProvider('catatanYangTidakDitimpa')]
    public function test_catatan_petugas_atau_scan_tidak_ditimpa_dan_disebutkan(array $kolom, string $alasanLewat): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->andi->id, 'tanggal' => '2026-12-04', ...$kolom]);
        $sebelum = $rekap->refresh()->getAttributes();

        $permohonan = $this->catat($this->andi, ['tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-12-04']);

        $hari = $permohonan->hari->sole();
        $this->assertSame([StatusPermohonanHari::Dilewati, $alasanLewat], [$hari->status, $hari->alasan_lewat]);
        $this->assertSame($sebelum, $rekap->refresh()->getAttributes());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function catatanYangTidakDitimpa(): array
    {
        return [
            'hadir' => [['status' => 'hadir', 'menit_terlambat' => 0], 'Sudah tercatat Hadir.'],
            'terlambat' => [['status' => 'hadir', 'jam_masuk' => '07:27:00', 'menit_terlambat' => 12], 'Terlambat 12 menit.'],
            'alpa tulisan petugas' => [['status' => 'alpa', 'sumber' => 'koreksi', 'jam_masuk' => null, 'menit_terlambat' => null], 'Alpa ditulis petugas.'],
            'sakit dari petugas' => [['status' => 'sakit', 'sumber' => 'manual', 'jam_masuk' => null, 'menit_terlambat' => null], 'Sudah dicatat Sakit oleh petugas.'],
        ];
    }

    public function test_hari_skorsing_tidak_ditimpa(): void
    {
        SkorsingSiswa::factory()->create(['siswa_id' => $this->andi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);

        $permohonan = $this->catat($this->andi);

        $hari = $permohonan->hari->sole();
        $this->assertSame([StatusPermohonanHari::Dilewati, 'Siswa diskors pada hari itu.'], [$hari->status, $hari->alasan_lewat]);
        $this->assertNull($this->presensi($this->andi, '2026-12-07'));
    }

    public function test_akhir_pekan_dan_hari_libur_dilewati(): void
    {
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-12-04']);

        $permohonan = $this->catat($this->andi, ['tanggal_mulai' => '2026-12-04', 'tanggal_selesai' => '2026-12-07']);

        $this->assertSame(
            ['2026-12-04 dilewati Bukan hari sekolah.', '2026-12-05 dilewati Bukan hari sekolah.', '2026-12-06 dilewati Bukan hari sekolah.', '2026-12-07 diterapkan -'],
            $this->rincian($permohonan),
        );
        $this->assertSame(['2026-12-07'], PresensiHarian::query()->where('siswa_id', $this->andi->id)->get()->map(fn (PresensiHarian $rekap): string => $rekap->tanggal->toDateString())->all());
    }

    public function test_tanggal_mendatang_hanya_menunggu(): void
    {
        $permohonan = $this->catat($this->andi, ['tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-09']);

        $this->assertSame(
            ['2026-12-07 diterapkan -', '2026-12-08 menunggu -', '2026-12-09 menunggu -'],
            $this->rincian($permohonan),
        );
        $this->assertSame(1, PresensiHarian::query()->where('siswa_id', $this->andi->id)->count());
    }

    public function test_penolakan_dari_presensi_manual_menjadi_alasan_dilewati(): void
    {
        $permohonan = $this->catat($this->andi, ['tanggal_mulai' => '2026-11-30', 'tanggal_selesai' => '2026-11-30']);

        $hari = $permohonan->hari->sole();
        $this->assertSame([StatusPermohonanHari::Dilewati, 'Presensi baru berlaku mulai 2026-12-01.'], [$hari->status, $hari->alasan_lewat]);
    }

    public function test_galat_tak_terduga_disimpan_sebagai_gagal_tanpa_alasan_di_log(): void
    {
        Log::spy();
        PresensiHarian::creating(function (): never {
            throw new RuntimeException('Koneksi putus: '.self::ALASAN);
        });

        $permohonan = $this->catat($this->andi);

        $hari = $permohonan->hari->sole();
        $this->assertSame(
            [StatusPermohonanHari::Gagal, 'Gagal diterapkan karena galat sistem. Dicoba lagi otomatis.'],
            [$hari->status, $hari->alasan_lewat],
        );
        Log::shouldHaveReceived('error')->once()->with('Penerapan permohonan gagal.', ['permohonan_id' => $permohonan->id, 'galat' => RuntimeException::class, 'kode' => 0]);
    }

    public function test_hari_yang_gagal_bisa_diterapkan_lagi(): void
    {
        $sekali = false;
        PresensiHarian::creating(function () use (&$sekali): void {
            if (! $sekali) {
                $sekali = true;

                throw new RuntimeException('Koneksi putus.');
            }
        });
        $hari = $this->catat($this->andi)->hari->sole();
        $this->assertSame(StatusPermohonanHari::Gagal, $hari->status);

        $this->service()->terapkanHari($hari);

        $hari->refresh();
        $this->assertSame([StatusPermohonanHari::Diterapkan, null], [$hari->status, $hari->alasan_lewat]);
        $this->assertSame(StatusPresensi::Izin, $this->presensi($this->andi, '2026-12-07')?->status);
    }

    public function test_menerapkan_dua_kali_tidak_menulis_apa_pun_lagi(): void
    {
        $hari = $this->catat($this->andi)->hari->sole();
        $sebelum = Activity::query()->count();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));
        $this->service()->terapkanHari($hari);

        $this->assertSame('2026-12-07 07:10:00', $hari->refresh()->diterapkan_pada?->format('Y-m-d H:i:s'));
        $this->assertSame($sebelum, Activity::query()->count());
    }

    public function test_hari_menunggu_belum_diterapkan_sebelum_harinya(): void
    {
        $permohonan = $this->catat($this->andi, ['tanggal_mulai' => '2026-12-08', 'tanggal_selesai' => '2026-12-08']);

        $this->service()->terapkanHari($permohonan->hari->sole());

        $this->assertSame(StatusPermohonanHari::Menunggu, $permohonan->hari()->sole()->status);
        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_rentang_tiga_puluh_hari_diterima(): void
    {
        $permohonan = $this->catat($this->andi, ['tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2027-01-05']);

        $this->assertSame(30, $permohonan->hari->count());
    }

    /**
     * @param  array<string, mixed>  $ganti
     */
    #[DataProvider('isianTidakSah')]
    public function test_isian_tidak_sah_ditolak_tanpa_menyimpan_apa_pun(array $ganti, string $kolom, string $pesan): void
    {
        $galat = $this->tolakan(fn () => $this->catat($this->andi, $ganti));

        $this->assertSame($pesan, $galat[$kolom][0] ?? null);
        $this->assertSame(0, PermohonanPresensi::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function isianTidakSah(): array
    {
        return [
            'tanpa alasan' => [['alasan' => '   '], 'alasan', 'Alasan wajib diisi.'],
            'alasan terlalu panjang' => [['alasan' => str_repeat('a', 501)], 'alasan', 'Alasan maksimal berisi 500 karakter.'],
            'jenis lain' => [['jenis' => 'dispensasi'], 'jenis', 'Jenis yang dipilih tidak valid.'],
            'selesai sebelum mulai' => [['tanggal_selesai' => '2026-12-06'], 'tanggal_selesai', 'Tanggal selesai tidak boleh sebelum tanggal mulai.'],
            '31 hari' => [['tanggal_selesai' => '2027-01-06'], 'tanggal_selesai', 'Satu permohonan paling lama 30 hari.'],
            'mundur 8 hari' => [['tanggal_mulai' => '2026-11-29'], 'tanggal_mulai', 'Tanggal mulai paling jauh 7 hari ke belakang, yaitu 2026-11-30.'],
            'sesudah tahun ajaran' => [['tanggal_mulai' => '2027-06-25', 'tanggal_selesai' => '2027-06-28'], 'tanggal_selesai', 'Tanggal harus berada di tahun ajaran aktif (2026-07-13 sampai 2027-06-26).'],
        ];
    }

    public function test_tanggal_di_semester_yang_sudah_berakhir_ditolak(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 07:10:00', 'Asia/Jakarta'));

        $galat = $this->tolakan(fn () => $this->catat($this->andi, ['tanggal_mulai' => '2026-12-31', 'tanggal_selesai' => '2027-01-04']));

        $this->assertSame(['tanggal_mulai' => ['Semester untuk tanggal 2026-12-31 sudah berakhir. Hubungi operator.']], $galat);
        $this->assertSame(0, PermohonanPresensi::query()->count());
    }

    public function test_tanggal_yang_sudah_punya_permohonan_ditolak_dan_disebutkan(): void
    {
        $this->catat($this->andi, ['tanggal_mulai' => '2026-12-08', 'tanggal_selesai' => '2026-12-09']);

        $galat = $this->tolakan(fn () => $this->catat($this->andi, ['tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-10']));

        $this->assertSame(['tanggal_mulai' => ['Sudah ada permohonan untuk tanggal 2026-12-08, 2026-12-09.']], $galat);
        $this->assertSame(1, PermohonanPresensi::query()->count());
        $this->assertSame(2, PermohonanPresensiHari::query()->count());
    }

    public function test_tanggal_yang_pernah_ditolak_operator_tidak_bisa_dicatat_ulang(): void
    {
        $hari = $this->catat($this->andi, ['tanggal_mulai' => '2026-12-08', 'tanggal_selesai' => '2026-12-08'])->hari->sole();
        $hari->update(['status' => StatusPermohonanHari::Dibatalkan, 'ditolak' => true]);

        $galat = $this->tolakan(fn () => $this->catat($this->andi, ['tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-08']));

        $this->assertSame(['tanggal_mulai' => ['Tanggal 2026-12-08 pernah ditolak operator. Hubungi operator.']], $galat);
    }

    public function test_hanya_wali_kelas_aktif_rombel_siswa_yang_boleh_mencatat(): void
    {
        $bekas = WaliKelas::factory()->create(['rombel_id' => $this->xb->id, 'ptk_id' => $this->hafida->id, 'tanggal_selesai' => '2026-12-01']);
        $waliXb = WaliKelas::factory()->create(['rombel_id' => $this->xb->id, 'ptk_id' => $this->darto->id]);

        // Bekas wali X-B, wali rombel lain, dan operator.
        foreach ([[$bekas->ptk->user, $this->eka], [$waliXb->ptk->user, $this->andi], [$this->operator, $this->andi]] as [$pelaku, $siswa]) {
            $this->assertThrows(fn () => $this->catat($siswa, pelaku: $pelaku), AuthorizationException::class);
        }

        $this->assertSame(0, PermohonanPresensi::query()->count());
    }

    public function test_wali_kelas_yang_akunnya_dinonaktifkan_ditolak(): void
    {
        $this->wali->forceFill(['status_aktif' => false])->save();

        $this->expectException(AuthorizationException::class);

        $this->catat($this->andi);
    }

    /**
     * @param  array<string, mixed>  $ganti
     */
    private function catat(Siswa $siswa, array $ganti = [], ?User $pelaku = null): PermohonanPresensi
    {
        return $this->service()->catat($pelaku ?? $this->wali, [
            'siswa_id' => $siswa->id,
            'jenis' => 'izin',
            'tanggal_mulai' => '2026-12-07',
            'tanggal_selesai' => $ganti['tanggal_mulai'] ?? '2026-12-07',
            'alasan' => self::ALASAN,
            ...$ganti,
        ]);
    }

    private function presensi(Siswa $siswa, string $tanggal): ?PresensiHarian
    {
        return PresensiHarian::query()->where('siswa_id', $siswa->id)->where('tanggal', $tanggal)->first();
    }

    /**
     * "tanggal status alasan" setiap hari.
     *
     * @return list<string>
     */
    private function rincian(PermohonanPresensi $permohonan): array
    {
        return $permohonan->hari()->get()
            ->map(fn (PermohonanPresensiHari $hari): string => $hari->tanggal->toDateString().' '.$hari->status->value.' '.($hari->alasan_lewat ?? '-'))
            ->values()->all();
    }

    private function tutupGerbangSampaiKemarin(): void
    {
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

    private function service(): PermohonanPresensiService
    {
        return app(PermohonanPresensiService::class);
    }
}
