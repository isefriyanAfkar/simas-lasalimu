<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Services\PtkService;
use App\Domains\People\Services\SiswaService;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Kartu presensi dilepas otomatis saat status siswa menjadi lulus, mutasi
 * keluar, atau keluar, dan saat status guru/staf menjadi mutasi, pensiun,
 * atau berhenti: semua kartu aktifnya (RFID dan QR) dinonaktifkan dalam
 * transaksi ubahStatus yang sama, dicatat di log presensi, dan tidak
 * dipulihkan saat orangnya aktif kembali.
 */
class PelepasanKartuOtomatisTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string KODE_QR = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->operator = User::factory()->operator()->create();
        $this->bekukanWaktu('2026-12-10 09:30:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function statusKeluarSiswa(): array
    {
        return [
            'lulus' => ['lulus', 'Lulus'],
            'mutasi keluar' => ['mutasi_keluar', 'Mutasi keluar'],
            'keluar' => ['keluar', 'Keluar'],
        ];
    }

    #[DataProvider('statusKeluarSiswa')]
    public function test_siswa_yang_keluar_dilepas_semua_kartu_aktifnya_dan_tercatat_di_log_presensi(string $status, string $label): void
    {
        $siswa = $this->siswaBudi();
        [$rfid, $qr] = $this->kartuSiswa($siswa);

        $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa(['status' => $status]));

        foreach ([$rfid, $qr] as $kartu) {
            $kartu->refresh();
            $this->assertFalse($kartu->aktif());
            $this->assertSame($status, $kartu->alasan_nonaktif?->value);
            $this->assertSame('2026-12-10 09:30:00', $kartu->dinonaktifkan_pada?->toDateTimeString());
            $this->assertSame("Dilepas otomatis karena status siswa menjadi {$label}.", $kartu->keterangan_nonaktif);
        }

        $log = Activity::query()->where('event', 'kartu_dilepas')->orderBy('id')->get();
        $this->assertCount(2, $log);
        $this->assertSame(['presensi', 'presensi'], $log->pluck('log_name')->all());
        $this->assertSame('Kartu presensi dilepas', $log[0]->description);
        $this->assertTrue($log[0]->causer->is($this->operator));
        $this->assertTrue($log[0]->subject->is($rfid));
        $this->assertTrue($log[1]->subject->is($qr));
        $this->assertSame(['alasan_nonaktif' => $status, 'keterangan_nonaktif' => "Dilepas otomatis karena status siswa menjadi {$label}."], $log[0]->attribute_changes['attributes']);
        $this->assertSame('Kartu RFID 0000000111 milik Budi Santoso (NIS 2026000123)', $log[0]->properties['label']);
        $this->assertSame('Kartu QR ****5FAV milik Budi Santoso (NIS 2026000123)', $log[1]->properties['label']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function statusKeluarPtk(): array
    {
        return [
            'mutasi' => ['mutasi', 'Mutasi'],
            'pensiun' => ['pensiun', 'Pensiun'],
            'berhenti' => ['berhenti', 'Berhenti'],
        ];
    }

    #[DataProvider('statusKeluarPtk')]
    public function test_guru_atau_staf_yang_keluar_dilepas_semua_kartu_aktifnya_dan_tercatat_di_log_presensi(string $status, string $label): void
    {
        $ptk = Ptk::factory()->create();
        [$rfid, $qr] = $this->kartuPtk($ptk);

        $this->ptkService()->ubahStatus($this->operator, $ptk, $this->keluarPtk(['status' => $status]));

        foreach ([$rfid, $qr] as $kartu) {
            $kartu->refresh();
            $this->assertFalse($kartu->aktif());
            $this->assertSame($status, $kartu->alasan_nonaktif?->value);
            $this->assertSame('2026-12-10 09:30:00', $kartu->dinonaktifkan_pada?->toDateTimeString());
            $this->assertSame("Dilepas otomatis karena status guru/staf menjadi {$label}.", $kartu->keterangan_nonaktif);
        }

        $log = Activity::query()->where('event', 'kartu_dilepas')->orderBy('id')->get();
        $this->assertCount(2, $log);
        $this->assertSame(['presensi', 'presensi'], $log->pluck('log_name')->all());
        $this->assertTrue($log[0]->causer->is($this->operator));
        $this->assertTrue($log[0]->subject->is($rfid));
        $this->assertTrue($log[1]->subject->is($qr));
        $this->assertSame(['alasan_nonaktif' => $status, 'keterangan_nonaktif' => "Dilepas otomatis karena status guru/staf menjadi {$label}."], $log[1]->attribute_changes['attributes']);
    }

    public function test_kartu_yang_sudah_nonaktif_sebelumnya_tidak_diubah(): void
    {
        $siswa = $this->siswaBudi();
        $lama = KartuPresensi::factory()->create([
            'siswa_id' => $siswa->id,
            'kode' => '0000000999',
            'dinonaktifkan_pada' => '2026-11-01 08:00:00',
            'alasan_nonaktif' => 'rusak',
            'keterangan_nonaktif' => 'Patah',
        ]);
        $aktif = KartuPresensi::factory()->create(['siswa_id' => $siswa->id, 'kode' => '0000000111']);

        $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa(['status' => 'lulus']));

        $lama->refresh();
        $this->assertSame(['2026-11-01 08:00:00', 'rusak', 'Patah'], [$lama->dinonaktifkan_pada?->toDateTimeString(), $lama->alasan_nonaktif?->value, $lama->keterangan_nonaktif]);
        $this->assertSame('lulus', $aktif->refresh()->alasan_nonaktif?->value);
        $this->assertSame(1, Activity::query()->where('event', 'kartu_dilepas')->count());
    }

    public function test_kartu_orang_lain_tidak_ikut_dilepas(): void
    {
        $siswa = $this->siswaBudi();
        $this->kartuSiswa($siswa);
        $lain = KartuPresensi::factory()->create(['kode' => '0000000555']);

        $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa());

        $this->assertTrue($lain->refresh()->aktif());
    }

    public function test_uid_yang_dilepas_langsung_bisa_didaftarkan_ke_siswa_lain(): void
    {
        $siswa = $this->siswaBudi();
        $this->kartuSiswa($siswa);
        $lain = Siswa::factory()->create();

        $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa(['status' => 'lulus']));
        $baru = app(KartuPresensiService::class)->tambah($this->operator, ['kelompok' => 'siswa', 'pemegang_id' => $lain->id, 'jenis' => 'rfid', 'kode' => '0000000111']);

        $this->assertSame([$lain->id, '0000000111', true], [$baru->siswa_id, $baru->kode, $baru->aktif()]);
    }

    public function test_ubah_status_siswa_yang_gagal_validasi_tidak_melepas_kartu(): void
    {
        $siswa = $this->siswaBudi();
        [$rfid, $qr] = $this->kartuSiswa($siswa);

        try {
            $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa(['tanggal_keluar' => '2026-12-11']));
            $this->fail('Tanggal keluar di masa depan diterima.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal_keluar'], array_keys($exception->errors()));
        }

        $this->assertTrue($rfid->refresh()->aktif() && $qr->refresh()->aktif());
        $this->assertSame(0, Activity::query()->where('event', 'kartu_dilepas')->count());
    }

    public function test_ubah_status_ptk_yang_gagal_validasi_tidak_melepas_kartu(): void
    {
        $ptk = Ptk::factory()->create();
        [$rfid, $qr] = $this->kartuPtk($ptk);

        try {
            $this->ptkService()->ubahStatus($this->operator, $ptk, $this->keluarPtk(['tanggal_keluar' => '2026-12-11']));
            $this->fail('Tanggal keluar di masa depan diterima.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal_keluar'], array_keys($exception->errors()));
        }

        $this->assertTrue($rfid->refresh()->aktif() && $qr->refresh()->aktif());
        $this->assertSame(0, Activity::query()->where('event', 'kartu_dilepas')->count());
    }

    public function test_transaksi_ubah_status_yang_dibatalkan_mengembalikan_kartu_dan_status(): void
    {
        $siswa = $this->siswaBudi();
        [$rfid, $qr] = $this->kartuSiswa($siswa);

        try {
            DB::transaction(function () use ($siswa): void {
                $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa());

                throw new RuntimeException('Dibatalkan.');
            });
        } catch (RuntimeException) {
        }

        $this->assertTrue($rfid->refresh()->aktif() && $qr->refresh()->aktif());
        $this->assertSame(StatusSiswa::Aktif, $siswa->fresh()->status);
        $this->assertSame(0, Activity::query()->where('event', 'kartu_dilepas')->count());
    }

    public function test_siswa_aktif_kembali_tidak_memulihkan_kartu(): void
    {
        $siswa = $this->siswaBudi();
        [$rfid, $qr] = $this->kartuSiswa($siswa);
        $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa(['status' => 'keluar']));
        $this->assertFalse($rfid->refresh()->aktif());

        $this->siswaService()->aktifkanKembali($this->operator, $siswa->fresh());

        $this->assertSame(StatusSiswa::Aktif, $siswa->fresh()->status);
        $this->assertSame([false, false, 'keluar', 'keluar'], [$rfid->refresh()->aktif(), $qr->refresh()->aktif(), $rfid->alasan_nonaktif?->value, $qr->alasan_nonaktif?->value]);
    }

    public function test_ptk_aktif_kembali_tidak_memulihkan_kartu(): void
    {
        $ptk = Ptk::factory()->create();
        [$rfid, $qr] = $this->kartuPtk($ptk);
        $this->ptkService()->ubahStatus($this->operator, $ptk, $this->keluarPtk(['status' => 'berhenti']));
        $this->assertFalse($rfid->refresh()->aktif());

        $this->ptkService()->aktifkanKembali($this->operator, $ptk->fresh());

        $this->assertSame(StatusPtk::Aktif, $ptk->fresh()->status);
        $this->assertSame([false, false, 'berhenti', 'berhenti'], [$rfid->refresh()->aktif(), $qr->refresh()->aktif(), $rfid->alasan_nonaktif?->value, $qr->alasan_nonaktif?->value]);
    }

    public function test_kios_menolak_kartu_siswa_yang_sudah_lulus_sebagai_kartu_nonaktif(): void
    {
        $siswa = $this->siswaBudi();
        $this->kartuSiswa($siswa);
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa(['status' => 'lulus']));

        $hasil = app(PresensiGerbangService::class)->pindai($perangkat, '0000000111');

        $this->assertFalse($hasil->diterima);
        $this->assertSame('Kartu ini sudah dinonaktifkan (Lulus). Hubungi petugas presensi.', $hasil->pesan);
    }

    public function test_kartu_dikunci_sesudah_baris_siswa_dan_tanpa_kunci_baru_yang_terbalik(): void
    {
        $siswa = $this->siswaBudi();
        $this->kartuSiswa($siswa);

        $sql = $this->rekamSql(fn () => $this->siswaService()->ubahStatus($this->operator, $siswa, $this->keluarSiswa()));

        $this->assertUrutanKunci($sql, 'siswa');
    }

    public function test_kartu_dikunci_sesudah_baris_ptk_dan_tanpa_kunci_baru_yang_terbalik(): void
    {
        $ptk = Ptk::factory()->create();
        $this->kartuPtk($ptk);

        $sql = $this->rekamSql(fn () => $this->ptkService()->ubahStatus($this->operator, $ptk, $this->keluarPtk()));

        $this->assertUrutanKunci($sql, 'ptk');
    }

    /**
     * @param  list<string>  $sql
     */
    private function assertUrutanKunci(array $sql, string $tabelOrang): void
    {
        $kunci = fn (string $tabel): array => array_keys(array_filter($sql, fn (string $kalimat): bool => str_contains($kalimat, "from `{$tabel}`") && str_contains($kalimat, 'for update')));

        $baris = $kunci($tabelOrang);
        $kartu = $kunci('kartu_presensi');

        $this->assertNotSame([], $baris, "Baris {$tabelOrang} tidak dikunci.");
        $this->assertNotSame([], $kartu, 'Baris kartu tidak dikunci.');
        $this->assertGreaterThan($baris[0], $kartu[0]);

        foreach ($sql as $urutan => $kalimat) {
            if ($urutan > $kartu[0]) {
                $this->assertStringNotContainsString('get_lock', $kalimat);
                $this->assertStringNotContainsString('kunci_identitas', $kalimat);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function rekamSql(callable $operasi): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = strtolower($query->sql);
        });

        $operasi();

        return $sql;
    }

    private function bekukanWaktu(string $waktu): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, (string) config('app.timezone')));
    }

    private function siswaBudi(): Siswa
    {
        $siswa = Siswa::factory()->create(['nis' => '2026000123']);
        $siswa->user->update(['name' => 'Budi Santoso']);

        return $siswa;
    }

    /**
     * @return array{KartuPresensi, KartuPresensi}
     */
    private function kartuSiswa(Siswa $siswa): array
    {
        return [
            KartuPresensi::factory()->create(['siswa_id' => $siswa->id, 'kode' => '0000000111']),
            KartuPresensi::factory()->create(['siswa_id' => $siswa->id, 'jenis' => JenisKartu::Qr, 'kode' => self::KODE_QR]),
        ];
    }

    /**
     * @return array{KartuPresensi, KartuPresensi}
     */
    private function kartuPtk(Ptk $ptk): array
    {
        return [
            KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->id, 'kode' => '0000000222']),
            KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->id, 'jenis' => JenisKartu::Qr, 'kode' => self::KODE_QR]),
        ];
    }

    /**
     * @param  array<string, mixed>  $ubahan
     * @return array<string, mixed>
     */
    private function keluarSiswa(array $ubahan = []): array
    {
        return ['status' => 'keluar', 'tanggal_keluar' => '2026-12-10', 'keterangan_keluar' => 'Pindah sekolah', ...$ubahan];
    }

    /**
     * @param  array<string, mixed>  $ubahan
     * @return array<string, mixed>
     */
    private function keluarPtk(array $ubahan = []): array
    {
        return ['status' => 'berhenti', 'tanggal_keluar' => '2026-12-10', 'keterangan_keluar' => 'Mengundurkan diri', ...$ubahan];
    }

    private function siswaService(): SiswaService
    {
        return app(SiswaService::class);
    }

    private function ptkService(): PtkService
    {
        return app(PtkService::class);
    }
}
