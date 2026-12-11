<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PengenalKartu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class KartuPresensiServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->petugas = User::factory()->operator()->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_kartu_rfid_disimpan_persis_sepuluh_angka_dengan_nol_di_depan(): void
    {
        $siswa = Siswa::factory()->create();

        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0012345678']);

        $this->assertSame([JenisKartu::Rfid, '0012345678', $siswa->id, null, true], [$kartu->jenis, $kartu->kode, $kartu->siswa_id, $kartu->ptk_id, $kartu->aktif()]);
    }

    public function test_enter_dari_pembaca_di_ujung_bacaan_dibuang_saat_kartu_disimpan(): void
    {
        $ptk = Ptk::factory()->create();

        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'ptk', 'pemegang_id' => $ptk->id, 'jenis' => 'rfid', 'kode' => "0012345678\r\n"]);

        $this->assertSame(['0012345678', null, $ptk->id], [$kartu->kode, $kartu->siswa_id, $kartu->ptk_id]);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function bacaanKartuTakSah(): array
    {
        return [
            'heksadesimal' => ['00BC614E', 'UID hanya boleh berisi angka 0–9. Bacaan heksadesimal (berisi huruf A–F) ditolak; atur pembaca agar mengetik 10 angka desimal.'],
            'delapan angka' => ['12345678', 'UID harus tepat 10 angka, bacaan ini 8 angka.'],
            'spasi di tengah' => ['00123 45678', 'UID tidak boleh berisi spasi di tengah angka.'],
            'kosong' => ['  ', 'Bacaan kartu kosong. Tempelkan kartu ke pembaca.'],
            'tidak dikirim' => [null, 'Bacaan kartu kosong. Tempelkan kartu ke pembaca.'],
        ];
    }

    #[DataProvider('bacaanKartuTakSah')]
    public function test_kartu_rfid_dengan_bacaan_tak_sah_ditolak_dengan_alasan_pada_kode(mixed $kode, string $alasan): void
    {
        $siswa = Siswa::factory()->create();

        try {
            $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => $kode]);
            $this->fail('Kartu dengan bacaan tak sah tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode' => [$alasan]], $exception->errors());
        }

        $this->assertSame(0, KartuPresensi::query()->count());
    }

    public function test_mengganti_kartu_rfid_dengan_bacaan_tak_sah_ditolak_dan_kartu_lama_tetap_aktif(): void
    {
        $lama = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'rfid', 'kode' => '0000000111']);

        try {
            $this->service()->ganti($this->petugas, $lama, ['alasan' => 'hilang', 'kode' => '00BC614E']);
            $this->fail('Penggantian dengan bacaan heksadesimal tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode'], array_keys($exception->errors()));
            $this->assertStringStartsWith('UID hanya boleh berisi angka 0–9.', $exception->errors()['kode'][0]);
        }

        $this->assertTrue($lama->refresh()->aktif());
    }

    public function test_a_new_card_is_logged_in_the_name_of_the_petugas(): void
    {
        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);

        $log = Activity::query()->where('log_name', 'presensi')->where('event', 'created')->sole();
        $this->assertTrue($log->causer->is($this->petugas));
        $this->assertTrue($log->subject->is($kartu));
        $this->assertSame('Kartu presensi dibuat', $log->description);
    }

    public function test_a_qr_card_gets_a_random_code_from_the_system(): void
    {
        $siswa = Siswa::factory()->create();

        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'qr', 'kode' => 'DIABAIKAN']);

        $this->assertSame(JenisKartu::Qr, $kartu->jenis);
        $this->assertMatchesRegularExpression('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/', $kartu->kode);
        $this->assertNotSame('DIABAIKAN', $kartu->kode);
    }

    public function test_one_person_may_hold_several_active_cards(): void
    {
        $siswa = Siswa::factory()->create();

        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0000000111']);
        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'qr']);

        $this->assertSame(2, KartuPresensi::query()->where('siswa_id', $siswa->id)->whereNull('dinonaktifkan_pada')->count());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function kartuKeduaSejenis(): array
    {
        return [
            'siswa rfid' => ['siswa', 'rfid', 'RFID'],
            'siswa qr' => ['siswa', 'qr', 'QR'],
            'ptk rfid' => ['ptk', 'rfid', 'RFID'],
            'ptk qr' => ['ptk', 'qr', 'QR'],
        ];
    }

    #[DataProvider('kartuKeduaSejenis')]
    public function test_kartu_kedua_sejenis_untuk_orang_yang_sama_ditolak_dengan_pesan_yang_menyarankan_ganti(string $kelompok, string $jenis, string $label): void
    {
        $pemegang = $kelompok === 'siswa' ? Siswa::factory()->create(['nis' => '2026000123']) : Ptk::factory()->create();
        $nama = $kelompok === 'siswa' ? "{$pemegang->user->name} (NIS 2026000123)" : "{$pemegang->nama_lengkap} (guru/staf)";
        $this->service()->tambah($this->petugas, ['kelompok' => $kelompok, 'pemegang_id' => $pemegang->id, 'jenis' => $jenis, 'kode' => '0000000111']);

        try {
            $this->service()->tambah($this->petugas, ['kelompok' => $kelompok, 'pemegang_id' => $pemegang->id, 'jenis' => $jenis, 'kode' => '0000000222']);
            $this->fail('Kartu kedua sejenis tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['pemegang_id' => ["{$nama} sudah punya kartu {$label} aktif. Kalau ingin mengganti kartunya, pakai aksi \"Ganti\" pada kartu itu."]], $exception->errors());
        }

        $this->assertSame(1, KartuPresensi::query()->count());
    }

    public function test_kartu_sejenis_diterima_lagi_setelah_kartu_lama_dinonaktifkan(): void
    {
        $siswa = Siswa::factory()->create();
        $lama = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'qr']);
        $this->service()->nonaktifkan($this->petugas, $lama, ['alasan' => 'hilang']);

        $baru = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'qr']);

        $this->assertSame([true, $siswa->id], [$baru->aktif(), $baru->siswa_id]);
    }

    public function test_kartu_orang_lain_atau_jenis_lain_tidak_menghalangi(): void
    {
        $siswa = Siswa::factory()->create();
        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'qr']);

        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0000000111']);
        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);

        $this->assertSame(3, KartuPresensi::query()->whereNull('dinonaktifkan_pada')->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function kelompokPemegang(): array
    {
        return ['siswa' => ['siswa'], 'ptk' => ['ptk']];
    }

    #[DataProvider('kelompokPemegang')]
    public function test_indeks_unik_menolak_kartu_aktif_kedua_sejenis_walau_pemeriksaan_service_dilewati(string $kelompok): void
    {
        $kolom = $kelompok === 'siswa' ? 'siswa_id' : 'ptk_id';
        $pemegangId = $kelompok === 'siswa' ? Siswa::factory()->create()->id : Ptk::factory()->create()->id;
        DB::table('kartu_presensi')->insert(['jenis' => 'qr', 'kode' => 'AAAA', $kolom => $pemegangId, 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('kartu_presensi')->insert(['jenis' => 'qr', 'kode' => 'BBBB', $kolom => $pemegangId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_indeks_unik_tidak_menolak_kartu_nonaktif_atau_jenis_lain(): void
    {
        $siswa = Siswa::factory()->create();
        $ptk = Ptk::factory()->create();
        $baris = fn (string $jenis, string $kode, ?int $siswaId, ?int $ptkId, ?string $nonaktif): array => ['jenis' => $jenis, 'kode' => $kode, 'siswa_id' => $siswaId, 'ptk_id' => $ptkId, 'dinonaktifkan_pada' => $nonaktif, 'created_at' => now(), 'updated_at' => now()];

        DB::table('kartu_presensi')->insert([
            $baris('qr', 'AAAA', $siswa->id, null, null),
            $baris('rfid', 'BBBB', $siswa->id, null, null),
            $baris('qr', 'CCCC', $siswa->id, null, '2026-12-01 07:00:00'),
            $baris('qr', 'DDDD', $siswa->id, null, '2026-12-02 07:00:00'),
            $baris('qr', 'EEEE', null, $ptk->id, null),
            $baris('rfid', 'FFFF', null, $ptk->id, null),
        ]);

        $this->assertSame(6, KartuPresensi::query()->count());
    }

    #[DataProvider('kelompokPemegang')]
    public function test_kartu_kedua_yang_menyalip_pemeriksaan_menjadi_galat_pada_pemegang(string $kelompok): void
    {
        $kolom = $kelompok === 'siswa' ? 'siswa_id' : 'ptk_id';
        $pemegangId = $kelompok === 'siswa' ? Siswa::factory()->create()->id : Ptk::factory()->create()->id;
        KartuPresensi::creating(function () use ($kolom, $pemegangId): void {
            if (KartuPresensi::query()->count() === 0) {
                DB::table('kartu_presensi')->insert(['jenis' => 'rfid', 'kode' => '0000000999', $kolom => $pemegangId, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        try {
            $this->service()->tambah($this->petugas, ['kelompok' => $kelompok, 'pemegang_id' => $pemegangId, 'jenis' => 'rfid', 'kode' => '0012345678']);
            $this->fail('Kartu kedua yang menyalip tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['pemegang_id' => ['Orang ini baru saja mendapat kartu aktif sejenis. Periksa daftar kartu, lalu simpan lagi.']], $exception->errors());
        }
    }

    public function test_mengganti_kartu_qr_membuat_qr_lama_tidak_berlaku_di_kios_dan_qr_baru_berlaku(): void
    {
        $lama = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);

        $baru = $this->service()->ganti($this->petugas, $lama, ['alasan' => 'rusak']);

        $dikenaliLama = app(PengenalKartu::class)->kenali($lama->kode);
        $dikenaliBaru = app(PengenalKartu::class)->kenali($baru->kode);
        $this->assertSame([$lama->id, false], [$dikenaliLama->kartu?->id, $dikenaliLama->kartu?->aktif()]);
        $this->assertSame([$baru->id, true], [$dikenaliBaru->kartu?->id, $dikenaliBaru->kartu?->aktif()]);
    }

    public function test_a_code_held_by_an_active_card_is_refused_with_its_owner(): void
    {
        $budi = Siswa::factory()->create(['nis' => '2026000123']);
        $budi->user->update(['name' => 'Budi Santoso']);
        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'rfid', 'kode' => '0012345678']);
        $ptk = Ptk::factory()->create();

        try {
            $this->service()->tambah($this->petugas, ['kelompok' => 'ptk', 'pemegang_id' => $ptk->id, 'jenis' => 'rfid', 'kode' => "0012345678\r\n"]);
            $this->fail('A code held by an active card was saved again.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode' => ['Kode ini sudah dipakai kartu aktif milik Budi Santoso (NIS 2026000123). Nonaktifkan kartu itu dulu kalau memang dipindahkan.']], $exception->errors());
        }
    }

    public function test_the_code_of_a_deactivated_card_may_be_used_again(): void
    {
        $siswa = Siswa::factory()->create();
        $lama = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0012345678']);
        $this->service()->nonaktifkan($this->petugas, $lama, ['alasan' => 'hilang']);

        $baru = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'rfid', 'kode' => '0012345678']);

        $this->assertTrue($baru->aktif());
    }

    public function test_a_concurrent_save_of_the_same_code_ends_as_a_field_error(): void
    {
        $siswa = Siswa::factory()->create();
        $lain = Siswa::factory()->create();
        KartuPresensi::creating(function (KartuPresensi $kartu) use ($lain): void {
            if (KartuPresensi::query()->count() === 0) {
                DB::table('kartu_presensi')->insert(['jenis' => 'rfid', 'kode' => $kartu->kode, 'siswa_id' => $lain->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        try {
            $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0012345678']);
            $this->fail('The twin was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode'], array_keys($exception->errors()));
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function dataTidakSah(): array
    {
        return [
            'kode heksadesimal' => [['kode' => '00BC614E'], 'kode'],
            'kode kosong' => [['kode' => '  '], 'kode'],
            'jenis tak dikenal' => [['jenis' => 'nfc'], 'jenis'],
            'kelompok tak dikenal' => [['kelompok' => 'wali'], 'kelompok'],
            'pemegang tidak ada' => [['pemegang_id' => 999999], 'pemegang_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $ubahan
     */
    #[DataProvider('dataTidakSah')]
    public function test_invalid_cards_are_refused(array $ubahan, string $field): void
    {
        $siswa = Siswa::factory()->create();

        try {
            $this->service()->tambah($this->petugas, [...['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0012345678'], ...$ubahan]);
            $this->fail('An invalid card was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field], array_keys($exception->errors()));
        }

        $this->assertSame(0, KartuPresensi::query()->count());
    }

    public function test_a_card_is_only_made_for_an_active_student_or_staff_member(): void
    {
        $lulus = Siswa::factory()->create(['status' => StatusSiswa::Lulus]);
        $mutasi = Ptk::factory()->create(['status' => StatusPtk::Mutasi]);

        foreach ([['siswa', $lulus->id, 'Lulus'], ['ptk', $mutasi->id, 'Mutasi']] as [$kelompok, $id, $status]) {
            try {
                $this->service()->tambah($this->petugas, ['kelompok' => $kelompok, 'pemegang_id' => $id, 'jenis' => 'qr']);
                $this->fail('A card was made for someone who is not active.');
            } catch (ValidationException $exception) {
                $this->assertStringEndsWith("berstatus {$status}.", $exception->errors()['pemegang_id'][0]);
            }
        }
    }

    public function test_deactivating_a_card_keeps_it_with_the_reason_and_is_logged(): void
    {
        CarbonImmutable::setTestNow('2026-12-01 07:00:00');
        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);

        $this->service()->nonaktifkan($this->petugas, $kartu, ['alasan' => 'hilang', 'keterangan' => 'Jatuh di bus']);

        $kartu->refresh();
        $this->assertFalse($kartu->aktif());
        $this->assertSame(['2026-12-01 07:00:00', AlasanNonaktifKartu::Hilang, 'Jatuh di bus'], [$kartu->dinonaktifkan_pada?->toDateTimeString(), $kartu->alasan_nonaktif, $kartu->keterangan_nonaktif]);
        $log = Activity::query()->where('event', 'kartu_dinonaktifkan')->sole();
        $this->assertSame('presensi', $log->log_name);
        $this->assertTrue($log->causer->is($this->petugas));
        $this->assertSame(['alasan_nonaktif' => 'hilang', 'keterangan_nonaktif' => 'Jatuh di bus'], $log->attribute_changes['attributes']);
    }

    public function test_a_deactivated_card_cannot_be_deactivated_or_replaced_again(): void
    {
        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);
        $this->service()->nonaktifkan($this->petugas, $kartu, ['alasan' => 'rusak']);

        foreach ([fn () => $this->service()->nonaktifkan($this->petugas, $kartu, ['alasan' => 'hilang']), fn () => $this->service()->ganti($this->petugas, $kartu, ['alasan' => 'hilang'])] as $operasi) {
            try {
                $operasi();
                $this->fail('A deactivated card was changed.');
            } catch (PelanggaranAturanPresensi $exception) {
                $this->assertSame('Kartu ini sudah nonaktif.', $exception->getMessage());
            }
        }
    }

    public function test_the_reason_for_deactivating_must_be_one_of_the_list(): void
    {
        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);

        foreach ([null, 'diganti', 'dicuri'] as $alasan) {
            try {
                $this->service()->nonaktifkan($this->petugas, $kartu, ['alasan' => $alasan]);
                $this->fail('An invalid reason was accepted.');
            } catch (ValidationException $exception) {
                $this->assertSame(['alasan'], array_keys($exception->errors()));
            }
        }

        $this->assertTrue($kartu->refresh()->aktif());
    }

    public function test_alasan_otomatis_dari_status_orang_ditolak_pada_nonaktifkan_dan_ganti_manual(): void
    {
        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);

        foreach (['lulus', 'mutasi_keluar', 'keluar', 'mutasi', 'pensiun', 'berhenti'] as $alasan) {
            foreach ([fn () => $this->service()->nonaktifkan($this->petugas, $kartu, ['alasan' => $alasan]), fn () => $this->service()->ganti($this->petugas, $kartu, ['alasan' => $alasan])] as $operasi) {
                try {
                    $operasi();
                    $this->fail("Alasan otomatis {$alasan} diterima.");
                } catch (ValidationException $exception) {
                    $this->assertSame(['alasan'], array_keys($exception->errors()));
                }
            }
        }

        $this->assertTrue($kartu->refresh()->aktif());
    }

    public function test_replacing_an_rfid_card_deactivates_the_old_one_and_gives_the_holder_a_new_one(): void
    {
        $siswa = Siswa::factory()->create();
        $lama = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0000000111']);

        $baru = $this->service()->ganti($this->petugas, $lama, ['alasan' => 'hilang', 'kode' => '0000000222']);

        $lama->refresh();
        $this->assertFalse($lama->aktif());
        $this->assertSame(AlasanNonaktifKartu::Hilang, $lama->alasan_nonaktif);
        $this->assertSame([JenisKartu::Rfid, '0000000222', $siswa->id, true], [$baru->jenis, $baru->kode, $baru->siswa_id, $baru->aktif()]);
        $this->assertSame(1, Activity::query()->where('event', 'kartu_diganti')->count());
    }

    public function test_replacing_a_qr_card_makes_a_new_code(): void
    {
        $lama = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);

        $baru = $this->service()->ganti($this->petugas, $lama, ['alasan' => 'rusak']);

        $this->assertSame(JenisKartu::Qr, $baru->jenis);
        $this->assertNotSame($lama->kode, $baru->kode);
    }

    public function test_a_failed_replacement_keeps_the_old_card_active(): void
    {
        $siswa = Siswa::factory()->create();
        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'rfid', 'kode' => '0000000222']);
        $lama = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0000000111']);

        try {
            $this->service()->ganti($this->petugas, $lama, ['alasan' => 'hilang', 'kode' => '0000000222']);
            $this->fail('A replacement with a taken code was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode'], array_keys($exception->errors()));
        }

        $this->assertTrue($lama->refresh()->aktif());
    }

    public function test_writing_cards_takes_no_lock_on_people_or_identities(): void
    {
        $siswa = Siswa::factory()->create();
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = strtolower($query->sql);
        });

        $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0000000111']);
        $this->service()->ganti($this->petugas, $kartu, ['alasan' => 'hilang', 'kode' => '0000000222']);

        foreach ($sql as $kalimat) {
            $this->assertStringNotContainsString('get_lock', $kalimat);
            $this->assertStringNotContainsString('kunci_identitas', $kalimat);

            if (str_contains($kalimat, 'for update') || str_contains($kalimat, 'lock in share mode')) {
                $this->assertMatchesRegularExpression('/^select \* from `kartu_presensi`/', $kalimat);
            }
        }
    }

    public function test_the_holder_search_gives_the_first_20_by_name(): void
    {
        Siswa::factory()->for(User::factory()->state(['name' => 'Zaenal Abidin']))->create();
        Ptk::factory()->for(User::factory()->state(['name' => 'Zaenal Arifin']))->create();

        foreach (range(1, 20) as $nomor) {
            Siswa::factory()->for(User::factory()->state(['name' => sprintf('Ani %02d', $nomor)]))->create();
            Ptk::factory()->for(User::factory()->state(['name' => sprintf('Ani %02d', $nomor)]))->create();
        }

        foreach ([KelompokPresensi::Siswa, KelompokPresensi::Ptk] as $kelompok) {
            $hasil = array_values($this->service()->cariPemegang($kelompok, 'a'));

            $this->assertCount(20, $hasil);
            $this->assertStringStartsWith('Ani 01', $hasil[0]);
            $this->assertStringStartsWith('Ani 20', $hasil[19]);
        }
    }

    public function test_the_log_shows_only_the_last_four_characters_of_a_qr_code(): void
    {
        $siswa = Siswa::factory()->create();
        $qr = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'qr']);
        $rfid = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'rfid', 'kode' => '0012345678']);
        $baru = $this->service()->ganti($this->petugas, $qr, ['alasan' => 'hilang']);
        $this->service()->nonaktifkan($this->petugas, $baru, ['alasan' => 'rusak']);

        $dibuat = Activity::query()->where('event', 'created')->where('subject_type', (new KartuPresensi)->getMorphClass())->orderBy('id')->get();
        $this->assertSame('****'.substr($qr->kode, -4), $dibuat[0]->attribute_changes['attributes']['kode']);
        $this->assertSame('0012345678', $dibuat[1]->attribute_changes['attributes']['kode']);
        $this->assertSame('****'.substr($baru->kode, -4), $dibuat[2]->attribute_changes['attributes']['kode']);

        $diganti = Activity::query()->where('event', 'kartu_diganti')->sole();
        $this->assertSame('****'.substr($baru->kode, -4), $diganti->attribute_changes['attributes']['kode_baru']);
        $this->assertSame('****'.substr($qr->kode, -4), $diganti->attribute_changes['old']['kode']);

        $semuaLog = Activity::query()->get()->toJson();
        $this->assertStringNotContainsString($qr->kode, $semuaLog);
        $this->assertStringNotContainsString($baru->kode, $semuaLog);
        $this->assertStringContainsString('Kartu QR ****'.substr($baru->kode, -4).' milik', (string) Activity::query()->where('event', 'kartu_dinonaktifkan')->sole()->getProperty('label'));
        $this->assertSame('Kartu RFID 0012345678 milik '.$rfid->labelPemegang(), $rfid->labelLog());
    }

    public function test_waktu_dibuat_dan_waktu_dinonaktifkan_tersimpan_dalam_zona_dan_bentuk_yang_sama(): void
    {
        $zonaAsal = config('app.timezone');
        $zonaPhpAsal = date_default_timezone_get();

        try {
            $this->travelTo(CarbonImmutable::parse('2026-12-01 23:30:00', 'UTC'));
            app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), ['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'zona_waktu' => 'Asia/Jayapura']);
            $this->assertSame('Asia/Jayapura', config('app.timezone'));

            $kartu = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => Siswa::factory()->create()->id, 'jenis' => 'qr']);
            $this->service()->nonaktifkan($this->petugas, $kartu, ['alasan' => 'hilang']);

            $mentah = DB::table('kartu_presensi')->where('id', $kartu->id)->first(['created_at', 'dinonaktifkan_pada']);
            $this->assertSame(['2026-12-02 08:30:00', '2026-12-02 08:30:00'], [$mentah->created_at, $mentah->dinonaktifkan_pada]);
        } finally {
            config(['app.timezone' => $zonaAsal]);
            date_default_timezone_set($zonaPhpAsal);
        }
    }

    private function service(): KartuPresensiService
    {
        return app(KartuPresensiService::class);
    }
}
