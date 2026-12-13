<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Events\TahapPoinTercapai;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * PoinOtomatisService::hitungUlang: catatan poin otomatis (alpa dan terlambat)
 * dari presensi gerbang. Hari ini 26 November 2026, semester ganjil
 * 13 Juli sampai 31 Desember 2026. Bobot: alpa II.B.1 = 5, terlambat
 * II.A.1 = 2. Presensi dibuat dengan factory (sumber tidak berpengaruh).
 */
class PoinOtomatisServiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private const string HARI = '2026-11-24';

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();

        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->poin_mulai_berlaku = '2026-07-13';
        $pengaturan->save();
    }

    public function test_alpa_membuat_satu_catatan_otomatis_dengan_data_saat_kejadian(): void
    {
        $this->presensiAlpa();

        $this->hitung();

        $catatan = CatatanPoin::query()->sole();
        $this->assertSame(
            [JenisPoin::Pelanggaran, SumberPoin::Otomatis, PemicuPoin::Alpa, 'II.B.1', 5, false, '2026-11-24', $this->siswa->id, $this->tahunAjaran->id, $this->semester->id, $this->rombel->id, null, null],
            [$catatan->jenis, $catatan->sumber, $catatan->pemicu, $catatan->aturan->kode, $catatan->poin, $catatan->rahasia, $catatan->tanggal->toDateString(), $catatan->siswa_id, $catatan->tahun_ajaran_id, $catatan->semester_id, $catatan->rombel_id, $catatan->dicatat_oleh, $catatan->dibatalkan_pada],
        );
        $ringkasan = RingkasanPoin::query()->sole();
        $this->assertSame([5, 0, null], [$ringkasan->total_pelanggaran, $ringkasan->total_prestasi, $ringkasan->tahap]);
    }

    public function test_alpa_yang_melewati_ambang_membuat_tindak_lanjut_tahap(): void
    {
        $this->aturan('I.A.1')->update(['poin' => 22]);
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->presensiAlpa();

        $this->hitung();

        $ringkasan = RingkasanPoin::query()->sole();
        $this->assertSame([27, TahapPoin::Tahap25], [$ringkasan->total_pelanggaran, $ringkasan->tahap]);
        $tugas = TindakLanjutPoin::query()->sole();
        $this->assertSame([TahapPoin::Tahap25, StatusTindakLanjut::Menunggu, 27], [$tugas->tahap, $tugas->status, $tugas->total_saat_tercapai]);
    }

    /**
     * @return array<string, array{SumberPresensi}>
     */
    public static function sumberPresensi(): array
    {
        return ['scan' => [SumberPresensi::Scan], 'manual' => [SumberPresensi::Manual], 'koreksi' => [SumberPresensi::Koreksi]];
    }

    #[DataProvider('sumberPresensi')]
    public function test_terlambat_dari_sumber_apa_pun_membuat_satu_catatan_dua_poin(SumberPresensi $sumber): void
    {
        $this->presensiHadir(12, $sumber);

        $this->hitung();

        $catatan = CatatanPoin::query()->sole();
        $this->assertSame(
            [SumberPoin::Otomatis, PemicuPoin::Terlambat, 'II.A.1', 2, $this->rombel->id],
            [$catatan->sumber, $catatan->pemicu, $catatan->aturan->kode, $catatan->poin, $catatan->rombel_id],
        );
        $this->assertSame(2, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_hadir_tepat_waktu_atau_tanpa_presensi_tidak_membuat_apa_apa(): void
    {
        $this->presensiHadir(0, SumberPresensi::Scan);
        $lain = $this->siswaBaru();
        $jumlahLog = Activity::query()->count();

        $this->hitung();
        app(PoinOtomatisService::class)->hitungUlang($lain->id, self::HARI);

        $this->assertSame(0, CatatanPoin::query()->count());
        $this->assertSame(0, RingkasanPoin::query()->count());
        $this->assertSame($jumlahLog, Activity::query()->count());
    }

    public function test_hitung_ulang_berulang_tanpa_perubahan_data_tidak_mengubah_apa_pun(): void
    {
        $this->presensiAlpa();
        $this->hitung();
        $catatan = CatatanPoin::query()->sole()->getAttributes();
        $jumlahLog = Activity::query()->count();
        $ringkasan = RingkasanPoin::query()->sole()->getAttributes();

        $this->hitung();
        $this->hitung();

        $this->assertSame($catatan, CatatanPoin::query()->sole()->getAttributes());
        $this->assertSame($ringkasan, RingkasanPoin::query()->sole()->getAttributes());
        $this->assertSame($jumlahLog, Activity::query()->count());
    }

    public function test_bobot_aturan_yang_berubah_tidak_mengubah_catatan_lama(): void
    {
        $this->presensiAlpa();
        $this->hitung();

        $this->aturan('II.B.1')->update(['poin' => 9]);
        $this->hitung();

        $this->assertSame([5], CatatanPoin::query()->pluck('poin')->all());
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_koreksi_alpa_jadi_hadir_membatalkan_catatan_dan_menggugurkan_tahap(): void
    {
        $this->aturan('I.A.1')->update(['poin' => 22]);
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $presensi = $this->presensiAlpa();
        $this->hitung();
        $this->assertSame(StatusTindakLanjut::Menunggu, TindakLanjutPoin::query()->sole()->status);

        $presensi->update(['status' => StatusPresensi::Hadir, 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0, 'sumber' => SumberPresensi::Koreksi]);
        $this->hitung();

        $otomatis = CatatanPoin::query()->where('sumber', SumberPoin::Otomatis->value)->sole();
        $this->assertTrue($otomatis->dibatalkan());
        $this->assertSame(['koreksi presensi', null], [$otomatis->alasan_batal, $otomatis->dibatalkan_oleh]);
        $this->assertSame(22, RingkasanPoin::query()->sole()->total_pelanggaran);
        $tugas = TindakLanjutPoin::query()->sole();
        $this->assertSame([StatusTindakLanjut::Gugur, 'Total poin turun di bawah ambang'], [$tugas->status, $tugas->alasan_gugur]);
        $log = Activity::query()->where('event', 'poin_otomatis_dibatalkan')->sole();
        $this->assertNull($log->causer_id);
        $this->assertSame('koreksi presensi', $log->properties['alasan_batal']);
    }

    public function test_presensi_alpa_yang_dihapus_membatalkan_catatan(): void
    {
        $presensi = $this->presensiAlpa();
        $this->hitung();

        $presensi->delete();
        $this->hitung();

        $catatan = CatatanPoin::query()->sole();
        $this->assertSame('koreksi presensi', $catatan->alasan_batal);
        $this->assertSame(0, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_terlambat_yang_dikoreksi_jadi_nol_membatalkan_catatan(): void
    {
        $presensi = $this->presensiHadir(12, SumberPresensi::Scan);
        $this->hitung();

        $presensi->update(['menit_terlambat' => 0, 'sumber' => SumberPresensi::Koreksi]);
        $this->hitung();

        $catatan = CatatanPoin::query()->sole();
        $this->assertTrue($catatan->dibatalkan());
        $this->assertSame(0, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_alpa_dikoreksi_lalu_dikoreksi_lagi_jadi_alpa_membuat_catatan_baru(): void
    {
        $presensi = $this->presensiAlpa();
        $this->hitung();
        $presensi->update(['status' => StatusPresensi::Hadir, 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0]);
        $this->hitung();

        $presensi->update(['status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);
        $this->hitung();

        $this->assertSame([true, false], CatatanPoin::query()->orderBy('id')->get()->map(fn (CatatanPoin $baris): bool => $baris->dibatalkan())->all());
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_catatan_tetap_memakai_rombel_saat_kejadian_walau_siswa_pindah(): void
    {
        $this->presensiAlpa();
        $rombelBaru = Rombel::factory()->for($this->tahunAjaran)->create();
        PenempatanRombel::query()->where('siswa_id', $this->siswa->id)->update(['rombel_id' => $rombelBaru->id]);

        $this->hitung();

        $this->assertSame($this->rombel->id, CatatanPoin::query()->sole()->rombel_id);
    }

    public function test_tanggal_masa_depan_dan_di_luar_semester_tidak_diproses(): void
    {
        $this->presensiAlpa('2026-11-27');
        $this->presensiAlpa('2026-06-01');

        app(PoinOtomatisService::class)->hitungUlang($this->siswa->id, '2026-11-27');
        app(PoinOtomatisService::class)->hitungUlang($this->siswa->id, '2026-06-01');

        $this->assertSame(0, CatatanPoin::query()->count());
        $this->assertSame(0, RingkasanPoin::query()->count());
    }

    public function test_aturan_berpemicu_yang_nonaktif_tidak_membuat_catatan_baru(): void
    {
        $this->aturan('II.B.1')->update(['dinonaktifkan_pada' => now()]);
        $this->presensiAlpa();

        $this->hitung();

        $this->assertSame(0, CatatanPoin::query()->count());
    }

    public function test_log_catatan_otomatis_tanpa_pelaku(): void
    {
        $this->presensiAlpa();

        $this->hitung();

        $log = Activity::query()->where('event', 'poin_otomatis_dicatat')->sole();
        $this->assertNull($log->causer_id);
        $this->assertTrue($log->subject->is($this->siswa));
        $this->assertSame(['II.B.1', 5, 'alpa', false], [$log->properties['kode'], $log->properties['poin'], $log->properties['pemicu'], $log->properties['rahasia']]);
    }

    public function test_tindak_lanjut_hanya_memancarkan_event_sekali_untuk_hitung_ulang_berulang(): void
    {
        $this->aturan('I.A.1')->update(['poin' => 22]);
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->presensiAlpa();
        Event::fake();

        $this->hitung();
        $this->hitung();

        Event::assertDispatchedTimes(TahapPoinTercapai::class, 1);
    }

    public function test_catatan_otomatis_tetap_tidak_bisa_dibatalkan_lewat_poin_service(): void
    {
        $this->presensiAlpa();
        $this->hitung();
        $catatan = CatatanPoin::query()->sole();

        try {
            $this->service()->batal($this->akunGuruBk(), $catatan, 'Salah');
            $this->fail('Pembatalan catatan otomatis seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertStringContainsString('Catatan otomatis tidak bisa dibatalkan di sini', $galat->errors()['alasan'][0]);
        }

        $this->assertFalse($catatan->refresh()->dibatalkan());
    }

    public function test_semester_pada_mencari_semester_yang_memuat_tanggal(): void
    {
        $periode = app(PeriodeAkademik::class);

        $this->assertTrue($periode->semesterPada('2026-07-13')?->is($this->semester) ?? false);
        $this->assertTrue($periode->semesterPada('2026-12-31')?->is($this->semester) ?? false);
        $this->assertNull($periode->semesterPada('2026-07-12'));
        $this->assertNull($periode->semesterPada('2027-01-01'));
    }

    public function test_bolos_satu_blok_lima_poin_dan_dua_blok_tetap_lima_karena_batas_harian(): void
    {
        $this->bolos(1);
        $this->hitung();
        $catatan = $this->catatanBolos();
        $this->assertSame(
            [SumberPoin::Otomatis, PemicuPoin::Bolos, 'II.B.4', 5, 1, 'Bolos 1 blok', $this->rombel->id],
            [$catatan->sumber, $catatan->pemicu, $catatan->aturan->kode, $catatan->poin, $catatan->jumlah_blok, $catatan->keterangan, $catatan->rombel_id],
        );

        $this->bolos(2);
        $this->hitung();

        $baru = CatatanPoin::query()->whereNull('dibatalkan_pada')->sole();
        $this->assertSame([5, 2], [$baru->poin, $baru->jumlah_blok]);
        $this->assertSame(5, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function blokDanPoinBobotDua(): array
    {
        return ['1 blok' => [1, 2], '2 blok' => [2, 4], '3 blok' => [3, 5]];
    }

    #[DataProvider('blokDanPoinBobotDua')]
    public function test_poin_bolos_adalah_bobot_kali_blok_dibatasi_lima(int $blok, int $poin): void
    {
        $this->aturan('II.B.4')->update(['poin' => 2]);
        $this->bolos($blok);

        $this->hitung();

        $this->assertSame($poin, $this->catatanBolos()->poin);
    }

    public function test_bolos_hitung_ulang_berulang_idempoten(): void
    {
        $this->bolos(2);
        $this->hitung();
        $catatan = CatatanPoin::query()->sole()->getAttributes();
        $jumlahLog = Activity::query()->count();

        $this->hitung();

        $this->assertSame($catatan, CatatanPoin::query()->sole()->getAttributes());
        $this->assertSame($jumlahLog, Activity::query()->count());
    }

    public function test_bobot_aturan_bolos_berubah_tanpa_perubahan_blok_membiarkan_baris_lama(): void
    {
        $this->bolos(1);
        $this->hitung();

        $this->aturan('II.B.4')->update(['poin' => 2]);
        $this->hitung();

        $this->assertSame([5], CatatanPoin::query()->pluck('poin')->all());
    }

    public function test_jumlah_blok_berubah_membatalkan_catatan_lama_dan_membuat_baru_dengan_bobot_sekarang(): void
    {
        $this->bolos(1);
        $this->hitung();
        $this->aturan('II.B.4')->update(['poin' => 2]);

        $this->bolos(2);
        $this->hitung();

        $semua = CatatanPoin::query()->orderBy('id')->get();
        $this->assertCount(2, $semua);
        $this->assertSame(['koreksi presensi', null], [$semua[0]->alasan_batal, $semua[0]->dibatalkan_oleh]);
        $this->assertSame([4, 2, null], [$semua[1]->poin, $semua[1]->jumlah_blok, $semua[1]->dibatalkan_pada]);
        $this->assertSame(4, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_bolos_yang_hilang_membatalkan_catatan(): void
    {
        $this->bolos(2);
        $this->hitung();

        KehadiranKelas::query()->update(['status' => 'hadir']);
        $this->hitung();

        $catatan = CatatanPoin::query()->sole();
        $this->assertSame('koreksi presensi', $catatan->alasan_batal);
        $this->assertSame(0, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_rombel_catatan_bolos_dari_kehadiran_kelas_bukan_rombel_sekarang(): void
    {
        $this->bolos(1);
        $rombelBaru = Rombel::factory()->for($this->tahunAjaran)->create();
        PenempatanRombel::query()->where('siswa_id', $this->siswa->id)->update(['rombel_id' => $rombelBaru->id]);

        $this->hitung();

        $this->assertSame($this->rombel->id, $this->catatanBolos()->rombel_id);
    }

    public function test_bolos_dan_terlambat_pada_hari_yang_sama_berdampingan(): void
    {
        $this->presensiHadir(10, SumberPresensi::Scan);
        $this->bolos(3);

        $this->hitung();

        $this->assertEqualsCanonicalizing([PemicuPoin::Bolos, PemicuPoin::Terlambat], CatatanPoin::query()->get()->map(fn (CatatanPoin $baris): ?PemicuPoin => $baris->pemicu)->all());
        $this->assertSame(7, RingkasanPoin::query()->sole()->total_pelanggaran);
    }

    public function test_alpa_tanpa_rombel_di_presensi_memakai_rombel_kehadiran_kelas_hari_itu(): void
    {
        $rombelR = Rombel::factory()->for($this->tahunAjaran)->create();
        $this->presensiTanpaRombel(StatusPresensi::Alpa, null);
        $pertemuan = PertemuanKelas::factory()->create(['semester_id' => $this->semester->id, 'tanggal' => self::HARI, 'rombel_id' => $rombelR->id]);
        KehadiranKelas::query()->create(['pertemuan_kelas_id' => $pertemuan->id, 'siswa_id' => $this->siswa->id, 'rombel_id' => $rombelR->id, 'status' => 'hadir']);

        $this->hitung();

        $this->assertSame($rombelR->id, CatatanPoin::query()->sole()->rombel_id);
    }

    public function test_terlambat_tanpa_rombel_di_presensi_memakai_penempatan_tahun_ajaran_tanggal_itu(): void
    {
        $this->presensiTanpaRombel(StatusPresensi::Hadir, 12);

        $this->hitung();

        $catatan = CatatanPoin::query()->sole();
        $this->assertSame([PemicuPoin::Terlambat, $this->rombel->id], [$catatan->pemicu, $catatan->rombel_id]);
    }

    public function test_alpa_tanpa_rombel_memakai_penempatan_tahun_ajaran_tanggal_itu_walau_siswa_sudah_pindah_tahun(): void
    {
        $this->presensiTanpaRombel(StatusPresensi::Alpa, null);
        $tahunBerikut = TahunAjaran::factory()->create(['nama' => '2027/2028', 'tanggal_mulai' => '2027-07-12', 'tanggal_selesai' => '2028-06-24', 'status_aktif' => false]);
        $rombelBerikut = Rombel::factory()->for($tahunBerikut)->create();
        PenempatanRombel::factory()->for($this->siswa)->for($rombelBerikut)->create();

        $this->hitung();

        $this->assertSame($this->rombel->id, CatatanPoin::query()->sole()->rombel_id);
    }

    public function test_tanpa_sumber_rombel_apa_pun_catatan_dilewati_dan_peringatan_ditulis(): void
    {
        $this->presensiTanpaRombel(StatusPresensi::Alpa, null);
        PenempatanRombel::query()->where('siswa_id', $this->siswa->id)->delete();
        Log::spy();

        $this->hitung();

        $this->assertSame(0, CatatanPoin::query()->count());
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_siswa_tanpa_baris_presensi_gerbang_tidak_mendapat_poin_alpa(): void
    {
        $this->hitung();

        $this->assertSame(0, CatatanPoin::query()->count());
        $this->assertSame(0, RingkasanPoin::query()->count());
    }

    private function presensiTanpaRombel(StatusPresensi $status, ?int $menit): PresensiHarian
    {
        return PresensiHarian::factory()->create([
            'siswa_id' => $this->siswa->id,
            'tanggal' => self::HARI,
            'status' => $status,
            'jam_masuk' => $status === StatusPresensi::Alpa ? null : '07:27:00',
            'menit_terlambat' => $menit,
            'sumber' => SumberPresensi::Manual,
            'rombel_id' => null,
        ]);
    }

    private function catatanBolos(): CatatanPoin
    {
        return CatatanPoin::query()->where('pemicu', PemicuPoin::Bolos->value)->whereNull('dibatalkan_pada')->sole();
    }

    /**
     * Membuat kehadiran kelas siswa contoh pada HARI sehingga tepat $blok
     * pertemuan berstatus bolos (pertemuan yang sudah ada dipakai ulang).
     */
    private function bolos(int $blok): void
    {
        foreach (range(1, $blok) as $jam) {
            $pertemuan = PertemuanKelas::query()->where('tanggal', self::HARI)->where('jam_mulai_ke', $jam)->where('rombel_id', $this->rombel->id)->first()
                ?? PertemuanKelas::factory()->create(['semester_id' => $this->semester->id, 'tanggal' => self::HARI, 'jam_mulai_ke' => $jam, 'jam_selesai_ke' => $jam, 'rombel_id' => $this->rombel->id]);
            KehadiranKelas::query()->updateOrCreate(
                ['pertemuan_kelas_id' => $pertemuan->id, 'siswa_id' => $this->siswa->id],
                ['rombel_id' => $this->rombel->id, 'status' => 'bolos'],
            );
        }
    }

    private function hitung(): void
    {
        app(PoinOtomatisService::class)->hitungUlang($this->siswa->id, self::HARI);
    }

    private function presensiAlpa(string $tanggal = self::HARI): PresensiHarian
    {
        return PresensiHarian::factory()->create([
            'siswa_id' => $this->siswa->id,
            'tanggal' => $tanggal,
            'status' => StatusPresensi::Alpa,
            'jam_masuk' => null,
            'menit_terlambat' => null,
            'sumber' => SumberPresensi::Otomatis,
            'rombel_id' => $this->rombel->id,
        ]);
    }

    private function presensiHadir(int $menitTerlambat, SumberPresensi $sumber): PresensiHarian
    {
        return PresensiHarian::factory()->create([
            'siswa_id' => $this->siswa->id,
            'tanggal' => self::HARI,
            'status' => StatusPresensi::Hadir,
            'jam_masuk' => '07:27:00',
            'menit_terlambat' => $menitTerlambat,
            'sumber' => $sumber,
            'rombel_id' => $this->rombel->id,
        ]);
    }
}
