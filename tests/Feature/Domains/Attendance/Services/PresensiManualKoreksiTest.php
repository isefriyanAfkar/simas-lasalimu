<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Today is Wednesday 2026-12-02 on the school's clock; attendance counts
 * from 2026-11-30 (a Monday).
 */
class PresensiManualKoreksiTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    private Siswa $budi;

    private Rombel $xa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 10:00:00', 'Asia/Makassar'));
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-11-30';
        $pengaturan->save();
        $this->petugas = Ptk::factory()->create()->user;
        $this->petugas->assignRole(Peran::PetugasPresensi->value);
        $tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        Semester::factory()->for($tahunAjaran)->create(['tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->xa = Rombel::factory()->for($tahunAjaran)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
        $this->budi = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso']))->create();
        PenempatanRombel::factory()->for($this->budi)->for($this->xa)->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_petugas_records_a_late_arrival_by_hand(): void
    {
        $rekap = $this->service()->catatManual($this->petugas, $this->dataManual(['status' => 'hadir', 'jam_masuk' => '07:27', 'keterangan' => 'Kartu tertinggal']));

        $this->assertSame(
            [KelompokPresensi::Siswa, $this->budi->id, '2026-12-01', StatusPresensi::Hadir, '07:27:00', 12, SumberPresensi::Manual, 'Kartu tertinggal', $this->xa->id, $this->petugas->id],
            [$rekap->kelompok, $rekap->siswa_id, $rekap->tanggal->toDateString(), $rekap->status, $rekap->jam_masuk, $rekap->menit_terlambat, $rekap->sumber, $rekap->keterangan, $rekap->rombel_id, $rekap->dicatat_oleh],
        );
        $log = Activity::query()->where('event', 'presensi_manual')->sole();
        $this->assertTrue($log->causer->is($this->petugas));
        $this->assertTrue($log->subject->is($rekap));
        $this->assertSame(['status' => 'hadir', 'jam_masuk' => '07:27:00', 'keterangan' => 'Kartu tertinggal'], $log->attribute_changes['attributes']);
    }

    public function test_jam_masuk_hari_ini_tidak_boleh_sesudah_jam_saat_dicatat(): void
    {
        $this->assertGalat('jam_masuk', 'Jam masuk hari ini paling lambat 10:00, jam saat dicatat.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-12-02', 'jam_masuk' => '10:01'])));

        $rekap = $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-12-02', 'jam_masuk' => '10:00']));
        $this->assertSame('10:00:00', $rekap->jam_masuk);
    }

    public function test_jam_masuk_tanggal_lalu_boleh_sesudah_jam_saat_dicatat(): void
    {
        $this->assertSame('15:00:00', $this->service()->catatManual($this->petugas, $this->dataManual(['jam_masuk' => '15:00']))->jam_masuk);
    }

    public function test_koreksi_ke_atau_tetap_hadir_menolak_jam_masuk_kosong(): void
    {
        $alpa = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null, 'sumber' => SumberPresensi::Otomatis]);
        $this->assertGalat('jam_masuk', 'Jam masuk wajib diisi kalau hadir.', fn () => $this->service()->koreksi($this->petugas, $alpa, ['status' => 'hadir', 'alasan' => 'Kartu tertinggal']));
        $this->assertSame(StatusPresensi::Alpa, $alpa->refresh()->status);

        $hadir = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-11-30', 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0]);
        $this->assertGalat('jam_masuk', 'Jam masuk wajib diisi kalau hadir.', fn () => $this->service()->koreksi($this->petugas, $hadir, ['status' => 'hadir', 'jam_masuk' => null, 'alasan' => 'Salah jam']));
        $this->assertSame('07:00:00', $hadir->refresh()->jam_masuk);
    }

    public function test_koreksi_hari_ini_menolak_jam_masuk_sesudah_jam_saat_dicatat(): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-02', 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0]);

        $this->assertGalat('jam_masuk', 'Jam masuk hari ini paling lambat 10:00, jam saat dicatat.', fn () => $this->service()->koreksi($this->petugas, $rekap, ['status' => 'hadir', 'jam_masuk' => '10:30', 'alasan' => 'Salah jam']));
        $this->assertSame('07:00:00', $rekap->refresh()->jam_masuk);
    }

    public function test_sick_and_permission_need_no_time(): void
    {
        $rekap = $this->service()->catatManual($this->petugas, $this->dataManual(['status' => 'sakit', 'jam_masuk' => '07:00']));

        $this->assertSame([StatusPresensi::Sakit, null, null], [$rekap->status, $rekap->jam_masuk, $rekap->menit_terlambat]);
    }

    public function test_staff_are_recorded_by_hand_too(): void
    {
        $ptk = Ptk::factory()->create();

        $rekap = $this->service()->catatManual($this->petugas, ['kelompok' => 'ptk', 'orang_id' => $ptk->id, 'tanggal' => '2026-12-02', 'status' => 'izin']);

        $this->assertSame([KelompokPresensi::Ptk, $ptk->id, null, StatusPresensi::Izin], [$rekap->kelompok, $rekap->ptk_id, $rekap->rombel_id, $rekap->status]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function manualTidakSah(): array
    {
        return [
            'besok' => [['tanggal' => '2026-12-03'], 'tanggal', 'Tanggal tidak boleh sesudah hari ini.'],
            'sebelum presensi berlaku' => [['tanggal' => '2026-11-27'], 'tanggal', 'Presensi baru berlaku mulai 2026-11-30.'],
            'hari sabtu' => [['tanggal' => '2026-11-28'], 'tanggal', 'Presensi baru berlaku mulai 2026-11-30.'],
            'alpa tidak dicatat tangan' => [['status' => 'alpa'], 'status', 'Status yang dipilih tidak valid.'],
            'bolos tidak dicatat tangan' => [['status' => 'bolos'], 'status', 'Status yang dipilih tidak valid.'],
            'hadir tanpa jam' => [['status' => 'hadir', 'jam_masuk' => null], 'jam_masuk', 'Jam masuk wajib diisi kalau hadir.'],
            'jam tak terbaca' => [['status' => 'hadir', 'jam_masuk' => '7.27'], 'jam_masuk', 'Jam masuk harus berformat JJ:MM, misalnya 07:15.'],
            'orang tidak ada' => [['orang_id' => 999999], 'orang_id', 'Siswa tidak ditemukan.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $ubahan
     */
    #[DataProvider('manualTidakSah')]
    public function test_invalid_manual_entries_are_refused(array $ubahan, string $field, string $pesan): void
    {
        try {
            $this->service()->catatManual($this->petugas, $this->dataManual($ubahan));
            $this->fail('An invalid manual entry was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [$pesan]], $exception->errors());
        }

        $this->assertSame(0, PresensiHarian::query()->count());
    }

    public function test_a_holiday_and_a_day_without_school_take_no_manual_entry(): void
    {
        HariLibur::factory()->create(['nama' => 'Hari Guru', 'tanggal_mulai' => '2026-12-01', 'tanggal_selesai' => '2026-12-01']);

        $this->assertGalat('tanggal', 'Tanggal itu libur: Hari Guru.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual()));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 10:00:00', 'Asia/Makassar'));
        $this->assertGalat('tanggal', 'Tanggal itu bukan hari sekolah.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-12-05'])));
    }

    public function test_a_person_already_recorded_on_that_date_needs_a_correction_instead(): void
    {
        $this->service()->catatManual($this->petugas, $this->dataManual(['status' => 'sakit']));

        $this->assertGalat('orang_id', 'Budi Santoso sudah tercatat Sakit pada 2026-12-01. Gunakan Koreksi.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['status' => 'izin'])));
    }

    public function test_a_student_who_is_not_active_or_has_no_rombel_takes_no_manual_entry(): void
    {
        $this->budi->update(['status' => StatusSiswa::Keluar]);
        $this->assertGalat('orang_id', 'Budi Santoso tidak aktif (Keluar).', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-12-02'])));

        $this->budi->update(['status' => StatusSiswa::Aktif]);
        PenempatanRombel::query()->delete();
        $this->assertGalat('orang_id', 'Budi Santoso belum punya rombel di tahun ajaran aktif.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual()));
    }

    /**
     * Awal Juli 2026 tahun ajaran 2026/2027 sudah aktif, tetapi 26 Juni 2026
     * (Jumat) masih termasuk 2025/2026: rombelnya diambil dari sana.
     */
    public function test_presensi_manual_26_juni_dicatat_awal_juli_memakai_rombel_tahun_ajaran_lama(): void
    {
        $xb = $this->tahunAjaranLamaDenganBudi();

        $rekap = $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-06-26', 'status' => 'sakit']));

        $this->assertSame($xb->id, $rekap->rombel_id);
    }

    public function test_presensi_manual_ditolak_kalau_siswa_tidak_punya_rombel_di_tahun_ajaran_tanggal_itu(): void
    {
        $this->tahunAjaranLamaDenganBudi();
        PenempatanRombel::query()->where('rombel_id', '!=', $this->xa->id)->delete();

        $this->assertGalat('orang_id', 'Budi Santoso belum punya rombel di tahun ajaran 2025/2026.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-06-26', 'status' => 'sakit'])));
    }

    public function test_presensi_manual_ditolak_kalau_tanggal_tidak_masuk_tahun_ajaran_mana_pun(): void
    {
        $this->tahunAjaranLamaDenganBudi();
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-07-06', 'kelompok' => KelompokPresensi::Siswa]);

        $this->assertGalat('tanggal', 'Tanggal 2026-07-06 tidak termasuk tahun ajaran mana pun.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-07-06', 'status' => 'sakit'])));
    }

    /**
     * Siswa kelas XII yang lulus 1 Juli 2026: surat sakit tertanggal 26 Juni
     * masih bisa dicatat dengan rombel tahun ajaran lamanya.
     */
    public function test_siswa_lulus_boleh_dicatat_untuk_tanggal_lampau_sebelum_lulus(): void
    {
        $xb = $this->tahunAjaranLamaDenganBudi();
        $this->budi->update(['status' => StatusSiswa::Lulus, 'tanggal_keluar' => '2026-07-01']);

        $rekap = $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-06-26', 'status' => 'sakit']));

        $this->assertSame([StatusPresensi::Sakit, $xb->id], [$rekap->status, $rekap->rombel_id]);
    }

    /**
     * Siswa yang keluar 1 Maret 2027: 1 Maret masih boleh, 15 Mei (Sabtu,
     * hari sekolah di sini) ditolak dengan menyebut tanggal keluarnya, dan
     * hari ini ditolak karena tidak aktif.
     */
    public function test_siswa_keluar_ditolak_untuk_tanggal_sesudah_tanggal_keluarnya(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-05-20 10:00:00', 'Asia/Makassar'));
        WaktuPresensi::query()->where('hari', Hari::Sabtu->value)->update(['hari_sekolah' => true, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '12:00:00', 'batas_pulang' => '14:00:00']);
        $this->budi->update(['status' => StatusSiswa::Keluar, 'tanggal_keluar' => '2027-03-01']);

        $this->assertGalat('tanggal', 'Budi Santoso berstatus Keluar sejak 2027-03-01; presensi sesudah tanggal itu tidak bisa dicatat.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2027-05-15', 'status' => 'sakit'])));
        $this->assertGalat('orang_id', 'Budi Santoso tidak aktif (Keluar).', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2027-05-20', 'status' => 'sakit'])));

        $rekap = $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2027-03-01', 'status' => 'izin']));
        $this->assertSame($this->xa->id, $rekap->rombel_id);
    }

    /**
     * Data lama: siswa Lulus tanpa tanggal keluar. Untuk tanggal lampau
     * pesannya meminta tanggal keluar diisi dulu; untuk hari ini tetap
     * ditolak sebagai tidak aktif.
     */
    public function test_siswa_lulus_tanpa_tanggal_keluar_diminta_melengkapi_tanggal_keluar(): void
    {
        $this->tahunAjaranLamaDenganBudi();
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-07-09', 'kelompok' => KelompokPresensi::Siswa, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '14:00:00', 'batas_pulang' => '17:00:00']);
        $this->budi->update(['status' => StatusSiswa::Lulus, 'tanggal_keluar' => null]);

        $this->assertGalat('orang_id', 'Budi Santoso berstatus Lulus tanpa tanggal keluar; isi tanggal keluar di data siswa dulu.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-06-26', 'status' => 'sakit'])));
        $this->assertGalat('orang_id', 'Budi Santoso tidak aktif (Lulus).', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['tanggal' => '2026-07-09', 'status' => 'sakit'])));
    }

    public function test_attendance_without_a_start_date_takes_no_manual_entry(): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = null;
        $pengaturan->save();

        $this->assertGalat('tanggal', 'Presensi belum dimulai. Tetapkan tanggal mulai berlaku di Pengaturan Presensi.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual()));
    }

    public function test_a_correction_changes_the_status_with_a_reason_and_logs_old_and_new(): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null, 'sumber' => SumberPresensi::Otomatis]);

        $this->service()->koreksi($this->petugas, $rekap, ['status' => 'sakit', 'alasan' => '  Surat dokter   menyusul ']);

        $rekap->refresh();
        $this->assertSame([StatusPresensi::Sakit, SumberPresensi::Koreksi, $this->petugas->id], [$rekap->status, $rekap->sumber, $rekap->diubah_oleh]);
        $log = Activity::query()->where('event', 'presensi_dikoreksi')->sole();
        $this->assertTrue($log->causer->is($this->petugas));
        $this->assertSame(['status' => 'sakit'], $log->attribute_changes['attributes']);
        $this->assertSame(['status' => 'alpa'], $log->attribute_changes['old']);
        $this->assertSame('Surat dokter menyusul', $log->getProperty('alasan'));
    }

    public function test_dispensasi_siswa_dan_dinas_luar_ptk_dicatat_manual_tanpa_jam_dengan_keterangan(): void
    {
        $ptk = Ptk::factory()->create();

        $siswa = $this->service()->catatManual($this->petugas, $this->dataManual(['status' => 'dispensasi', 'keterangan' => 'Lomba debat, surat 12/SMA/2026']));
        $guru = $this->service()->catatManual($this->petugas, ['kelompok' => 'ptk', 'orang_id' => $ptk->id, 'tanggal' => '2026-12-02', 'status' => 'dinas_luar', 'jam_masuk' => '07:00', 'keterangan' => 'Pendamping lomba']);

        $this->assertSame([StatusPresensi::Dispensasi, null, null, 'Lomba debat, surat 12/SMA/2026'], [$siswa->status, $siswa->jam_masuk, $siswa->menit_terlambat, $siswa->keterangan]);
        $this->assertSame([StatusPresensi::DinasLuar, null, null, 'Pendamping lomba'], [$guru->status, $guru->jam_masuk, $guru->menit_terlambat, $guru->keterangan]);
    }

    public function test_dinas_luar_hanya_untuk_ptk_dan_dispensasi_hanya_untuk_siswa(): void
    {
        $ptk = Ptk::factory()->create();

        $this->assertGalat('status', 'Dinas Luar (DL) hanya untuk guru dan staf.', fn () => $this->service()->catatManual($this->petugas, $this->dataManual(['status' => 'dinas_luar'])));
        $this->assertGalat('status', 'Dispensasi hanya untuk siswa.', fn () => $this->service()->catatManual($this->petugas, ['kelompok' => 'ptk', 'orang_id' => $ptk->id, 'tanggal' => '2026-12-02', 'status' => 'dispensasi']));

        $siswa = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);
        $guru = PresensiHarian::factory()->create(['kelompok' => KelompokPresensi::Ptk, 'siswa_id' => null, 'ptk_id' => $ptk->id, 'rombel_id' => null, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);

        $this->assertGalat('status', 'Dinas Luar (DL) hanya untuk guru dan staf.', fn () => $this->service()->koreksi($this->petugas, $siswa, ['status' => 'dinas_luar', 'alasan' => 'Surat tugas']));
        $this->assertGalat('status', 'Dispensasi hanya untuk siswa.', fn () => $this->service()->koreksi($this->petugas, $guru, ['status' => 'dispensasi', 'alasan' => 'Surat tugas']));
        $this->assertSame([StatusPresensi::Alpa, StatusPresensi::Alpa], [$siswa->refresh()->status, $guru->refresh()->status]);
    }

    public function test_koreksi_memperbarui_keterangan_dan_mencatatnya_di_log(): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => StatusPresensi::Dispensasi, 'jam_masuk' => null, 'menit_terlambat' => null, 'keterangan' => 'Lomba']);

        $this->service()->koreksi($this->petugas, $rekap, ['status' => 'dispensasi', 'keterangan' => '  Lomba debat,   surat 12/SMA/2026 ', 'alasan' => 'Nomor surat menyusul']);

        $this->assertSame('Lomba debat, surat 12/SMA/2026', $rekap->refresh()->keterangan);
        $log = Activity::query()->where('event', 'presensi_dikoreksi')->sole();
        $this->assertSame(['keterangan' => 'Lomba debat, surat 12/SMA/2026'], $log->attribute_changes['attributes']);
        $this->assertSame(['keterangan' => 'Lomba'], $log->attribute_changes['old']);

        $this->service()->koreksi($this->petugas, $rekap, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Batal berangkat']);
        $this->assertSame('Lomba debat, surat 12/SMA/2026', $rekap->refresh()->keterangan);

        $this->service()->koreksi($this->petugas, $rekap, ['status' => 'hadir', 'keterangan' => '', 'alasan' => 'Keterangan tidak berlaku']);
        $this->assertNull($rekap->refresh()->keterangan);
    }

    public function test_a_correction_keeps_the_seconds_of_a_time_given_back_unchanged(): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'jam_masuk' => '07:16:42', 'jam_pulang' => '14:05:09', 'menit_terlambat' => 1]);

        $this->service()->koreksi($this->petugas, $rekap, ['status' => 'bolos', 'jam_masuk' => '07:16', 'jam_pulang' => '14:05', 'alasan' => 'Pergi saat istirahat']);

        $rekap->refresh();
        $this->assertSame([StatusPresensi::Bolos, '07:16:42', '14:05:09', 1], [$rekap->status, $rekap->jam_masuk, $rekap->jam_pulang, $rekap->menit_terlambat]);
        $this->assertSame(['status' => 'bolos'], Activity::query()->where('event', 'presensi_dikoreksi')->sole()->attribute_changes['attributes']);
    }

    /**
     * The arrival limit of that date changed after the record was made
     * (here by an exception); a correction that keeps the arrival time keeps
     * the minutes late counted at the time.
     */
    public function test_a_correction_that_keeps_the_arrival_time_keeps_the_minutes_late(): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'jam_masuk' => '07:20:00', 'menit_terlambat' => 5]);
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-01', 'kelompok' => KelompokPresensi::Siswa, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:00:00', 'mulai_pulang' => '14:00:00', 'batas_pulang' => '17:00:00']);

        $this->service()->koreksi($this->petugas, $rekap, ['status' => 'bolos', 'jam_masuk' => '07:20', 'alasan' => 'Pergi saat istirahat']);

        $this->assertSame([StatusPresensi::Bolos, 5], [$rekap->refresh()->status, $rekap->menit_terlambat]);
        $this->assertSame(['status' => 'bolos'], Activity::query()->where('event', 'presensi_dikoreksi')->sole()->attribute_changes['attributes']);
    }

    public function test_a_correction_to_bolos_or_new_times_recounts_the_minutes_late(): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0]);

        $this->service()->koreksi($this->petugas, $rekap, ['status' => 'bolos', 'jam_masuk' => '07:20', 'jam_pulang' => '09:00', 'alasan' => 'Pergi saat istirahat']);

        $rekap->refresh();
        $this->assertSame([StatusPresensi::Bolos, '07:20:00', '09:00:00', 5], [$rekap->status, $rekap->jam_masuk, $rekap->jam_pulang, $rekap->menit_terlambat]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function koreksiTidakSah(): array
    {
        return [
            'tanpa alasan' => [['status' => 'sakit', 'alasan' => '   '], 'alasan'],
            'status tak dikenal' => [['status' => 'cuti', 'alasan' => 'x'], 'status'],
            'pulang sebelum masuk' => [['status' => 'hadir', 'jam_masuk' => '08:00', 'jam_pulang' => '07:59', 'alasan' => 'x'], 'jam_pulang'],
            'tidak ada yang berubah' => [['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'x'], 'status'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('koreksiTidakSah')]
    public function test_invalid_corrections_are_refused(array $data, string $field): void
    {
        $rekap = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0]);

        try {
            $this->service()->koreksi($this->petugas, $rekap, $data);
            $this->fail('An invalid correction was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field], array_keys($exception->errors()));
        }

        $this->assertSame([StatusPresensi::Hadir, SumberPresensi::Scan], [$rekap->refresh()->status, $rekap->sumber]);
    }

    public function test_manual_entries_and_corrections_are_announced(): void
    {
        $kejadian = [];
        Event::listen(PresensiTercatat::class, function (PresensiTercatat $event) use (&$kejadian): void {
            $kejadian[] = $event->jenis;
        });

        $rekap = $this->service()->catatManual($this->petugas, $this->dataManual(['status' => 'izin']));
        $this->service()->koreksi($this->petugas, $rekap, ['status' => 'sakit', 'alasan' => 'Salah pilih']);

        $this->assertSame([JenisKejadianPresensi::Manual, JenisKejadianPresensi::Koreksi], $kejadian);
    }

    /**
     * @param  array<string, mixed>  $ubahan
     * @return array<string, mixed>
     */
    private function dataManual(array $ubahan = []): array
    {
        return [...['kelompok' => 'siswa', 'orang_id' => $this->budi->id, 'tanggal' => '2026-12-01', 'status' => 'hadir', 'jam_masuk' => '07:00', 'keterangan' => null], ...$ubahan];
    }

    private function assertGalat(string $field, string $pesan, callable $operasi): void
    {
        try {
            $operasi();
            $this->fail('The entry was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [$pesan]], $exception->errors());
        }
    }

    /**
     * Hari ini Kamis 2026-07-09; presensi berlaku sejak 2026-06-01. Budi
     * ada di X-B tahun ajaran 2025/2026 (selesai 2026-06-27) dan di X-A
     * tahun ajaran aktif 2026/2027 (mulai 2026-07-13).
     */
    private function tahunAjaranLamaDenganBudi(): Rombel
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-09 10:00:00', 'Asia/Makassar'));
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-06-01';
        $pengaturan->save();
        $lama = TahunAjaran::factory()->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27', 'status_aktif' => false]);
        Semester::factory()->for($lama)->create(['tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        $xb = Rombel::factory()->for($lama)->create(['tingkat' => Tingkat::X, 'penanda' => 'B']);
        PenempatanRombel::factory()->for($this->budi)->for($xb)->create();

        return $xb;
    }

    private function service(): PresensiGerbangService
    {
        return app(PresensiGerbangService::class);
    }
}
