<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Attendance\Enums\HasilScan;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\MetodeScan;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\HariWajibPresensiPtk;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\ScanPresensi;
use App\Domains\Attendance\Services\HasilPindai;
use App\Domains\Attendance\Services\PengenalKartu;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * 2026-12-01 is a Tuesday; the default times are 06:00 (arrival opens),
 * 07:15 (late after), 14:00 (leaving opens) and 17:00 (day closes), on the
 * school's clock (WITA).
 */
class PresensiGerbangServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $perangkat;

    private Siswa $budi;

    private Rombel $xa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->mulaiBerlaku('2026-11-30');
        $this->perangkat = User::factory()->create();
        $this->perangkat->assignRole(Peran::PerangkatPresensi->value);
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso']))->create();
        PenempatanRombel::factory()->for($this->budi)->for($this->xa)->create();
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $this->budi->id]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function jamMasuk(): array
    {
        return [
            'tepat di mulai masuk' => ['06:00:00', 0, 'Tepat waktu'],
            'detik terakhir menit batas' => ['07:15:59', 0, 'Tepat waktu'],
            'satu menit lewat batas' => ['07:16:00', 1, 'Terlambat 1 menit'],
            'dua belas menit lewat' => ['07:27:30', 12, 'Terlambat 12 menit'],
        ];
    }

    #[DataProvider('jamMasuk')]
    public function test_the_first_scan_of_the_arrival_window_is_the_arrival_with_its_minutes_late(string $jam, int $menit, string $status): void
    {
        $hasil = $this->pindai("2026-12-01 {$jam}");

        $this->assertTrue($hasil->diterima);
        $this->assertSame(HasilScan::Masuk, $hasil->hasil);
        $this->assertSame($status, $hasil->status);
        $this->assertSame('Budi Santoso', $hasil->nama);
        $this->assertSame('X-A', $hasil->keterangan);
        $rekap = PresensiHarian::query()->sole();
        $this->assertSame(
            [KelompokPresensi::Siswa, $this->budi->id, '2026-12-01', StatusPresensi::Hadir, $jam, null, $menit, SumberPresensi::Scan, $this->xa->id, $this->perangkat->id],
            [$rekap->kelompok, $rekap->siswa_id, $rekap->tanggal->toDateString(), $rekap->status, $rekap->jam_masuk, $rekap->jam_pulang, $rekap->menit_terlambat, $rekap->sumber, $rekap->rombel_id, $rekap->dicatat_oleh],
        );
    }

    public function test_a_scan_before_arrival_opens_is_refused_with_the_opening_time(): void
    {
        $hasil = $this->pindai('2026-12-01 05:59:59');

        $this->assertDitolak('Presensi masuk dibuka pukul 06.00.', $hasil);
    }

    public function test_a_second_arrival_scan_changes_nothing_but_is_kept(): void
    {
        $this->pindai('2026-12-01 07:10:00');

        $hasil = $this->pindai('2026-12-01 07:30:00');

        $this->assertTrue($hasil->diterima);
        $this->assertSame(HasilScan::Ganda, $hasil->hasil);
        $this->assertSame('Sudah tercatat masuk pukul 07.10.', $hasil->status);
        $this->assertSame(['07:10:00', 0], [PresensiHarian::query()->sole()->jam_masuk, PresensiHarian::query()->sole()->menit_terlambat]);
        $this->assertSame([HasilScan::Masuk, HasilScan::Ganda], ScanPresensi::query()->orderBy('id')->get()->pluck('hasil')->all());
    }

    public function test_leaving_is_recorded_once_and_later_scans_change_nothing(): void
    {
        $this->pindai('2026-12-01 07:00:00');

        $pulang = $this->pindai('2026-12-01 14:05:00');
        $lagi = $this->pindai('2026-12-01 14:10:00');

        $this->assertSame([HasilScan::Pulang, 'Pulang 14.05'], [$pulang->hasil, $pulang->status]);
        $this->assertSame([HasilScan::Ganda, 'Sudah tercatat pulang pukul 14.05.'], [$lagi->hasil, $lagi->status]);
        $this->assertSame(['07:00:00', '14:05:00'], [PresensiHarian::query()->sole()->jam_masuk, PresensiHarian::query()->sole()->jam_pulang]);
        $this->assertSame(3, ScanPresensi::query()->count());
    }

    public function test_leaving_opens_on_the_minute_of_mulai_pulang(): void
    {
        $this->pindai('2026-12-01 07:00:00');

        $this->assertSame(HasilScan::Ganda, $this->pindai('2026-12-01 13:59:59')->hasil);
        $this->assertSame(HasilScan::Pulang, $this->pindai('2026-12-01 14:00:00')->hasil);
    }

    public function test_an_active_card_wins_over_a_deactivated_card_with_the_same_code(): void
    {
        KartuPresensi::query()->update(['dinonaktifkan_pada' => '2026-11-30 10:00:00', 'alasan_nonaktif' => 'hilang']);
        $ani = Siswa::factory()->for(User::factory()->state(['name' => 'Ani']))->create();
        PenempatanRombel::factory()->for($ani)->for($this->xa)->create();
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $ani->id]);

        $hasil = $this->pindai('2026-12-01 07:00:00');

        $this->assertSame(['Ani', HasilScan::Masuk], [$hasil->nama, $hasil->hasil]);
    }

    public function test_leaving_without_an_arrival_scan_is_present_with_a_note(): void
    {
        $hasil = $this->pindai('2026-12-01 14:05:00');

        $this->assertSame(HasilScan::Pulang, $hasil->hasil);
        $rekap = PresensiHarian::query()->sole();
        $this->assertSame([StatusPresensi::Hadir, null, '14:05:00', null, 'Tidak scan masuk.'], [$rekap->status, $rekap->jam_masuk, $rekap->jam_pulang, $rekap->menit_terlambat, $rekap->keterangan]);
    }

    public function test_the_day_closes_at_the_end_of_the_leaving_limit_minute(): void
    {
        $this->assertTrue($this->pindai('2026-12-01 17:00:59')->diterima);

        $this->assertDitolak('Presensi hari ini sudah ditutup pukul 17.00.', $this->pindai('2026-12-01 17:01:00'));
    }

    public function test_a_holiday_and_a_day_without_school_are_refused(): void
    {
        HariLibur::factory()->create(['nama' => 'Libur Natal', 'tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01']);

        $this->assertDitolak('Hari ini libur: Libur Natal.', $this->pindai('2026-12-01 07:00:00'));
        $this->assertDitolak('Hari ini bukan hari sekolah.', $this->pindai('2026-12-05 07:00:00'));
        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_an_unknown_card_is_refused_and_kept_without_a_person(): void
    {
        $hasil = $this->pindai('2026-12-01 07:00:00', '99999');

        $this->assertDitolak('Kartu tidak dikenal.', $hasil);
        $scan = ScanPresensi::query()->sole();
        $this->assertSame(['99999', null, null, null, MetodeScan::TidakDikenal, HasilScan::Ditolak, $this->perangkat->id], [$scan->kode_dibaca, $scan->kode_normal, $scan->kartu_presensi_id, $scan->siswa_id, $scan->metode, $scan->hasil, $scan->perangkat_user_id]);
    }

    public function test_a_deactivated_card_is_refused_with_its_reason(): void
    {
        KartuPresensi::query()->update(['dinonaktifkan_pada' => '2026-11-30 10:00:00', 'alasan_nonaktif' => 'hilang']);

        $this->assertDitolak('Kartu ini sudah dinonaktifkan (Hilang). Hubungi petugas presensi.', $this->pindai('2026-12-01 07:00:00'));
        $this->assertSame($this->budi->id, ScanPresensi::query()->sole()->siswa_id);
    }

    public function test_a_student_or_staff_member_who_is_not_active_is_refused(): void
    {
        $this->budi->update(['status' => StatusSiswa::Lulus]);
        $ptk = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['status' => StatusPtk::Mutasi]);
        KartuPresensi::factory()->create(['kode' => '0987654321', 'siswa_id' => null, 'ptk_id' => $ptk->id]);

        $this->assertDitolak('Budi Santoso tidak aktif (Lulus).', $this->pindai('2026-12-01 07:00:00'));
        $this->assertDitolak('Hafida tidak aktif (Mutasi).', $this->pindai('2026-12-01 07:00:00', '0987654321'));
    }

    public function test_a_student_without_a_rombel_in_the_active_school_year_is_refused(): void
    {
        PenempatanRombel::query()->delete();

        $this->assertDitolak('Budi Santoso belum punya rombel di tahun ajaran aktif.', $this->pindai('2026-12-01 07:00:00'));
    }

    public function test_someone_already_recorded_as_sick_is_refused(): void
    {
        PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Sakit, 'jam_masuk' => null, 'menit_terlambat' => null, 'sumber' => SumberPresensi::Manual]);

        $this->assertDitolak('Sudah tercatat Sakit hari ini. Hubungi petugas presensi.', $this->pindai('2026-12-01 07:00:00'));
        $this->assertSame(StatusPresensi::Sakit, PresensiHarian::query()->sole()->status);
    }

    public function test_staff_follow_their_own_times_and_any_school_day_counts_for_them(): void
    {
        $ptk = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        KartuPresensi::factory()->create(['kode' => '0987654321', 'siswa_id' => null, 'ptk_id' => $ptk->id, 'jenis' => JenisKartu::Rfid]);
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-01', 'kelompok' => KelompokPresensi::Ptk, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '06:30:00', 'mulai_pulang' => '12:00:00', 'batas_pulang' => '13:00:00']);
        HariWajibPresensiPtk::query()->create(['ptk_id' => $ptk->id, 'senin' => true, 'selasa' => false, 'rabu' => true, 'kamis' => true, 'jumat' => true, 'sabtu' => false, 'minggu' => false]);

        $hasil = $this->pindai('2026-12-01 06:40:00', '0987654321');

        $this->assertSame([HasilScan::Masuk, 'Terlambat 10 menit', 'Guru/Staf'], [$hasil->hasil, $hasil->status, $hasil->keterangan]);
        $rekap = PresensiHarian::query()->sole();
        $this->assertSame([KelompokPresensi::Ptk, $ptk->id, null, null], [$rekap->kelompok, $rekap->ptk_id, $rekap->siswa_id, $rekap->rombel_id]);
    }

    public function test_kartu_dikenali_dari_bacaan_sepuluh_angka_dengan_nol_di_depan(): void
    {
        $kartu = KartuPresensi::factory()->create(['kode' => '0087654321', 'siswa_id' => Siswa::factory()->create()->id]);

        $dikenali = app(PengenalKartu::class)->kenali('0087654321');

        $this->assertSame([$kartu->id, '0087654321', MetodeScan::Rfid], [$dikenali->kartu?->id, $dikenali->kodeNormal, $dikenali->metode]);
    }

    public function test_bacaan_berakhiran_enter_dikenali_lewat_pengenal_dan_lewat_scan(): void
    {
        $kartu = KartuPresensi::factory()->create(['kode' => '0087654321', 'siswa_id' => Siswa::factory()->create()->id]);

        $dikenali = app(PengenalKartu::class)->kenali("0087654321\r\n");
        $this->pindai('2026-12-01 07:00:00', "0087654321\r\n");

        $this->assertSame([$kartu->id, '0087654321'], [$dikenali->kartu?->id, $dikenali->kodeNormal]);
        $this->assertSame($kartu->id, ScanPresensi::query()->sole()->kartu_presensi_id);
    }

    public function test_bacaan_heksadesimal_ditolak_sebagai_kartu_tak_dikenal_walau_kartu_lama_berkode_sama(): void
    {
        KartuPresensi::factory()->create(['kode' => 'BC614F', 'siswa_id' => Siswa::factory()->create()->id]);

        $hasil = $this->pindai('2026-12-01 07:00:00', '00BC614F');

        $this->assertDitolak('Kartu tidak dikenal.', $hasil);
        $scan = ScanPresensi::query()->sole();
        $this->assertSame(['00BC614F', null, null, MetodeScan::TidakDikenal], [$scan->kode_dibaca, $scan->kode_normal, $scan->kartu_presensi_id, $scan->metode]);
    }

    public function test_bacaan_sepuluh_angka_yang_belum_terdaftar_tersimpan_apa_adanya_sebagai_tak_dikenal(): void
    {
        $this->assertDitolak('Kartu tidak dikenal.', $this->pindai('2026-12-01 07:00:00', '0000099999'));

        $scan = ScanPresensi::query()->sole();
        $this->assertSame(['0000099999', '0000099999', null, MetodeScan::TidakDikenal], [$scan->kode_dibaca, $scan->kode_normal, $scan->kartu_presensi_id, $scan->metode]);
    }

    public function test_a_qr_card_is_recognised(): void
    {
        $kartu = KartuPresensi::factory()->create(['jenis' => JenisKartu::Qr, 'kode' => '0123456789ABCDEFGHJKMNPQRS', 'siswa_id' => $this->budi->id]);

        $this->pindai('2026-12-01 07:00:00', '0123456789abcdefghjkmnpqrs');

        $scan = ScanPresensi::query()->sole();
        $this->assertSame([$kartu->id, MetodeScan::Qr, HasilScan::Masuk], [$scan->kartu_presensi_id, $scan->metode, $scan->hasil]);
    }

    public function test_a_raw_scan_can_never_be_changed_or_deleted(): void
    {
        $this->pindai('2026-12-01 07:00:00');
        $scan = ScanPresensi::query()->sole();

        foreach ([fn () => $scan->update(['pesan' => 'diubah']), fn () => $scan->delete()] as $operasi) {
            try {
                $operasi();
                $this->fail('A raw scan was changed.');
            } catch (LogicException) {
            }
        }

        $this->assertSame(1, ScanPresensi::query()->count());
    }

    public function test_arrival_and_leaving_are_announced_after_the_commit_and_nothing_else_is(): void
    {
        $kejadian = [];
        Event::listen(PresensiTercatat::class, function (PresensiTercatat $event) use (&$kejadian): void {
            $kejadian[] = [$event->presensiHarianId, $event->jenis];
        });

        $this->pindai('2026-12-01 05:00:00');
        $this->pindai('2026-12-01 07:00:00');
        $this->pindai('2026-12-01 07:05:00');
        $this->pindai('2026-12-01 14:05:00');

        $id = PresensiHarian::query()->sole()->id;
        $this->assertSame([[$id, JenisKejadianPresensi::Masuk], [$id, JenisKejadianPresensi::Pulang]], $kejadian);
    }

    public function test_no_announcement_when_the_surrounding_transaction_is_rolled_back(): void
    {
        $kejadian = 0;
        Event::listen(PresensiTercatat::class, function () use (&$kejadian): void {
            $kejadian++;
        });

        try {
            DB::transaction(function (): void {
                $this->pindai('2026-12-01 07:00:00');

                throw new RuntimeException('batal');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $kejadian);
    }

    public function test_a_scan_locks_only_the_daily_record_and_never_people_or_identities(): void
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = strtolower($query->sql);
        });

        $this->pindai('2026-12-01 07:00:00');
        $this->pindai('2026-12-01 14:05:00');

        $berkunci = array_values(array_filter($sql, fn (string $kalimat): bool => str_contains($kalimat, 'for update') || str_contains($kalimat, 'lock in share mode')));
        $this->assertCount(2, $berkunci);

        foreach ($berkunci as $kalimat) {
            $this->assertMatchesRegularExpression('/^select \* from `presensi_harian`/', $kalimat);
        }

        foreach ($sql as $kalimat) {
            $this->assertStringNotContainsString('get_lock', $kalimat);
            $this->assertStringNotContainsString('kunci_identitas', $kalimat);
        }
    }

    public function test_a_rombel_named_by_daily_records_cannot_be_deleted(): void
    {
        $this->pindai('2026-12-01 07:00:00');
        PenempatanRombel::query()->delete();

        try {
            app(RombelService::class)->delete($this->xa);
            $this->fail('A rombel named by daily records was deleted.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Rombel X-A sudah dipakai oleh 1 catatan presensi dan tidak bisa dihapus.', $exception->getMessage());
        }

        $this->assertTrue(Rombel::query()->whereKey($this->xa->id)->exists());
    }

    public function test_no_scan_is_recorded_before_attendance_starts(): void
    {
        $this->mulaiBerlaku('2026-12-02');
        $this->assertDitolak('Presensi gerbang baru berlaku mulai 2026-12-02.', $this->pindai('2026-12-01 07:00:00'));

        $this->mulaiBerlaku(null);
        $this->assertDitolak('Presensi gerbang belum dimulai. Hubungi operator.', $this->pindai('2026-12-01 07:00:00'));

        $this->assertSame(0, PresensiHarian::query()->count());
        $this->mulaiBerlaku('2026-12-01');
        $this->assertSame(HasilScan::Masuk, $this->pindai('2026-12-01 07:00:00')->hasil);
    }

    private function mulaiBerlaku(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    private function assertDitolak(string $pesan, HasilPindai $hasil): void
    {
        $this->assertFalse($hasil->diterima);
        $this->assertSame(HasilScan::Ditolak, $hasil->hasil);
        $this->assertSame($pesan, $hasil->pesan);
        $this->assertSame(HasilScan::Ditolak, ScanPresensi::query()->latest('id')->firstOrFail()->hasil);
        $this->assertSame($pesan, ScanPresensi::query()->latest('id')->firstOrFail()->pesan);
    }

    private function pindai(string $waktu, string $kode = '0012345678'): HasilPindai
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($waktu, 'Asia/Makassar'));

        return app(PresensiGerbangService::class)->pindai($this->perangkat, $kode);
    }
}
