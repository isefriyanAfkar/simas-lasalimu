<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\AsalAlasanJurnal;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Sinkron satu arah: presensi harian PTK → alasan jurnal tidak terisi.
 * Jadwal contoh JadwalMengajarContoh; penutupan Senin 7 Desember 2026.
 */
class SinkronAlasanJurnalTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->forgetInstance(CatatanKesehatan::class);
        $this->siapkanJadwalMengajar();
        $this->jurnalMulaiBerlaku('2026-12-07');
    }

    /**
     * Penutupan: PTK sakit → semua blok tidak terisi PTK itu mendapat
     * alasan Sakit, asal_alasan = PresensiPtk.
     */
    public function test_penutupan_ptk_sakit_mengisi_alasan_sakit_otomatis(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Sakit);
        $this->tutup('2026-12-08 00:10:00');

        $blokHafida = PertemuanKelas::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->get();

        $this->assertNotEmpty($blokHafida);

        foreach ($blokHafida as $blok) {
            $this->assertSame(AlasanTidakTerlaksana::Sakit, $blok->alasan);
            $this->assertSame(AsalAlasanJurnal::PresensiPtk, $blok->asal_alasan);
            $this->assertNull($blok->keterangan_alasan);
        }

        // Blok PTK lain tidak terpengaruh.
        $blokLain = PertemuanKelas::query()
            ->where('ptk_id', '!=', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->get();

        foreach ($blokLain as $blok) {
            $this->assertNull($blok->alasan);
        }
    }

    /**
     * Penutupan: PTK izin dengan keterangan → alasan Lainnya, keterangan disalin,
     * asal_alasan = PresensiPtk.
     */
    public function test_penutupan_ptk_izin_mengisi_alasan_lainnya_dengan_keterangan(): void
    {
        $this->presensiHarian($this->darto, StatusPresensi::Izin, 'izin keluarga');
        $this->tutup('2026-12-08 00:10:00');

        $blokDarto = PertemuanKelas::query()
            ->where('ptk_id', $this->darto->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->get();

        $this->assertNotEmpty($blokDarto);

        foreach ($blokDarto as $blok) {
            $this->assertSame(AlasanTidakTerlaksana::Lainnya, $blok->alasan);
            $this->assertSame('izin keluarga', $blok->keterangan_alasan);
            $this->assertSame(AsalAlasanJurnal::PresensiPtk, $blok->asal_alasan);
        }
    }

    /**
     * Penutupan: PTK tanpa catatan presensi → blok tidak terisi tidak disentuh.
     */
    public function test_penutupan_ptk_tanpa_presensi_tidak_mengisi_alasan(): void
    {
        $this->tutup('2026-12-08 00:10:00');

        $blok = PertemuanKelas::query()
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->get();

        foreach ($blok as $satu) {
            $this->assertNull($satu->alasan);
        }
    }

    /**
     * Penutupan: PTK hadir → blok tidak terisi tidak disentuh.
     */
    public function test_penutupan_ptk_hadir_tidak_mengisi_alasan(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Hadir);
        $this->tutup('2026-12-08 00:10:00');

        $blokHafida = PertemuanKelas::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->get();

        foreach ($blokHafida as $blok) {
            $this->assertNull($blok->alasan);
        }
    }

    /**
     * Presensi manual PTK sakit setelah penutupan → alasan otomatis disetel.
     */
    public function test_presensi_manual_ptk_sakit_setelah_penutupan_mengisi_alasan(): void
    {
        // Penutupan tanpa presensi → tidak_terisi tanpa alasan.
        $this->tutup('2026-12-08 00:10:00');

        $this->assertNull(PertemuanKelas::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->value('alasan'));

        // Catat manual PTK sakit (mulai_berlaku harus diisi agar validasi lolos).
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
        $this->mulaiPresensi('2026-12-07');
        app(PresensiGerbangService::class)->catatManual($this->operator, [
            'kelompok' => KelompokPresensi::Ptk->value,
            'orang_id' => $this->hafida->id,
            'tanggal' => '2026-12-07',
            'status' => StatusPresensi::Sakit->value,
        ]);

        $blok = PertemuanKelas::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->first();

        $this->assertSame(AlasanTidakTerlaksana::Sakit, $blok->alasan);
        $this->assertSame(AsalAlasanJurnal::PresensiPtk, $blok->asal_alasan);
    }

    /**
     * Koreksi presensi PTK ke izin → alasan otomatis diperbarui ke Lainnya.
     */
    public function test_koreksi_presensi_ptk_ke_izin_memperbarui_alasan_otomatis(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Sakit);
        $this->tutup('2026-12-08 00:10:00');

        $rekap = PresensiHarian::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('tanggal', '2026-12-07')
            ->sole();

        // Koreksi tanpa kunci keterangan: keterangan catatan tetap (kosong).
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, [
            'status' => StatusPresensi::Izin->value,
            'alasan' => 'ada keperluan keluarga',
        ]);

        $blok = PertemuanKelas::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->first();

        $this->assertSame(AlasanTidakTerlaksana::Lainnya, $blok->alasan);
        $this->assertNull($blok->keterangan_alasan);
        $this->assertSame(AsalAlasanJurnal::PresensiPtk, $blok->asal_alasan);
    }

    /**
     * Koreksi presensi PTK ke hadir → alasan otomatis dihapus.
     */
    public function test_penutupan_ptk_dinas_luar_mengisi_alasan_dinas_dengan_keterangan(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::DinasLuar, 'Pendamping lomba debat, surat 12/SMA/2026');

        $this->tutup('2026-12-08 00:10:00');

        $blok = PertemuanKelas::query()->where('ptk_id', $this->hafida->id)->where('status', StatusPertemuan::TidakTerisi->value)->get();
        $this->assertNotEmpty($blok);
        foreach ($blok as $satu) {
            $this->assertSame([AlasanTidakTerlaksana::Dinas, 'Pendamping lomba debat, surat 12/SMA/2026', AsalAlasanJurnal::PresensiPtk], [$satu->alasan, $satu->keterangan_alasan, $satu->asal_alasan]);
        }
    }

    public function test_koreksi_ke_dinas_luar_lalu_keterangan_saja_memperbarui_alasan_otomatis(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Sakit);
        $this->tutup('2026-12-08 00:10:00');
        $rekap = PresensiHarian::query()->where('ptk_id', $this->hafida->id)->where('tanggal', '2026-12-07')->sole();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));

        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => StatusPresensi::DinasLuar->value, 'keterangan' => 'Pendamping lomba', 'alasan' => 'Surat tugas datang']);
        $blok = PertemuanKelas::query()->where('ptk_id', $this->hafida->id)->where('status', StatusPertemuan::TidakTerisi->value)->first();
        $this->assertSame([AlasanTidakTerlaksana::Dinas, 'Pendamping lomba'], [$blok->alasan, $blok->keterangan_alasan]);

        app(PresensiGerbangService::class)->koreksi($this->operator->fresh(), $rekap->fresh(), ['status' => StatusPresensi::DinasLuar->value, 'keterangan' => 'Pendamping lomba, surat 12/SMA/2026', 'alasan' => 'Nomor surat menyusul']);
        $blok->refresh();
        $this->assertSame([AlasanTidakTerlaksana::Dinas, 'Pendamping lomba, surat 12/SMA/2026', AsalAlasanJurnal::PresensiPtk], [$blok->alasan, $blok->keterangan_alasan, $blok->asal_alasan]);
    }

    public function test_koreksi_presensi_ptk_ke_hadir_menghapus_alasan_otomatis(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Sakit);
        $this->tutup('2026-12-08 00:10:00');

        $rekap = PresensiHarian::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('tanggal', '2026-12-07')
            ->sole();

        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, [
            'status' => StatusPresensi::Hadir->value,
            'jam_masuk' => '07:10',
            'alasan' => 'koreksi kesalahan input',
        ]);

        $blok = PertemuanKelas::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->first();

        $this->assertNull($blok->alasan);
        $this->assertNull($blok->keterangan_alasan);
        $this->assertNull($blok->asal_alasan);
    }

    /**
     * Alasan yang diketik manual (via isiAlasan) tidak ditimpa sinkron berikutnya.
     * Skenario: alasan otomatis Sakit → operator ubah ke Rapat → presensi
     * dikoreksi ke Izin → alasan tetap Rapat, asal_alasan tetap null.
     */
    public function test_alasan_manual_tidak_ditimpa_sinkron_berikutnya(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Sakit);
        $this->tutup('2026-12-08 00:10:00');

        $blok = PertemuanKelas::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->first();

        $this->assertSame(AsalAlasanJurnal::PresensiPtk, $blok->asal_alasan);

        // Operator mengisi alasan manual: Rapat.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
        app(JurnalMengajarService::class)->isiAlasan($this->operator->fresh(), $blok, [
            'alasan' => AlasanTidakTerlaksana::Rapat->value,
        ]);

        $blok->refresh();
        $this->assertSame(AlasanTidakTerlaksana::Rapat, $blok->alasan);
        $this->assertNull($blok->asal_alasan, 'isiAlasan harus mengosongkan asal_alasan.');

        // Presensi dikoreksi ke Izin → sinkron berjalan, tapi tidak menimpa manual.
        $rekap = PresensiHarian::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('tanggal', '2026-12-07')
            ->sole();

        app(PresensiGerbangService::class)->koreksi($this->operator->fresh(), $rekap, [
            'status' => StatusPresensi::Izin->value,
            'alasan' => 'koreksi',
        ]);

        $blok->refresh();
        $this->assertSame(AlasanTidakTerlaksana::Rapat, $blok->alasan, 'Alasan manual tidak boleh ditimpa.');
        $this->assertNull($blok->asal_alasan);
    }

    /**
     * Alasan otomatis tidak disetel jika semester tanggal itu sudah berakhir.
     */
    public function test_alasan_otomatis_tidak_disetel_jika_semester_sudah_berakhir(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Sakit);
        $this->tutup('2026-12-08 00:10:00');

        // Akhiri semester sekarang.
        Semester::query()->where('id', $this->ganjil->id)->update(['tanggal_selesai' => '2026-12-07']);

        $blok = PertemuanKelas::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->first();

        // Reset alasan agar kita bisa membuktikan sinkron tidak bekerja.
        $blok->update(['alasan' => null, 'asal_alasan' => null]);

        // Koreksi presensi ke izin → sinkron tidak boleh mengisi alasan.
        $rekap = PresensiHarian::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('tanggal', '2026-12-07')
            ->sole();

        $this->travelTo(CarbonImmutable::parse('2026-12-09 08:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, [
            'status' => StatusPresensi::Izin->value,
            'alasan' => 'koreksi',
        ]);

        $blok->refresh();
        $this->assertNull($blok->alasan);
        $this->assertNull($blok->asal_alasan);
    }

    /**
     * Penyetelan alasan otomatis dicatat di log aktivitas.
     */
    public function test_penyetelan_alasan_otomatis_dicatat_log(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Sakit);
        $this->tutup('2026-12-08 00:10:00');

        $log = Activity::query()
            ->where('log_name', 'presensi')
            ->where('event', 'alasan_jurnal_otomatis_disetel')
            ->get();

        $this->assertNotEmpty($log);
    }

    /**
     * Penghapusan alasan otomatis dicatat di log aktivitas.
     */
    public function test_penghapusan_alasan_otomatis_dicatat_log(): void
    {
        $this->presensiHarian($this->hafida, StatusPresensi::Sakit);
        $this->tutup('2026-12-08 00:10:00');

        $rekap = PresensiHarian::query()
            ->where('ptk_id', $this->hafida->id)
            ->where('tanggal', '2026-12-07')
            ->sole();

        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, [
            'status' => StatusPresensi::Hadir->value,
            'jam_masuk' => '07:10',
            'alasan' => 'koreksi',
        ]);

        $log = Activity::query()
            ->where('log_name', 'presensi')
            ->where('event', 'alasan_jurnal_otomatis_dihapus')
            ->get();

        $this->assertNotEmpty($log);
    }

    private function tutup(string $waktu): array
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));

        return app(PenutupanJurnalService::class)->jalankan();
    }

    private function jurnalMulaiBerlaku(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->jurnal_mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    private function mulaiPresensi(string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    private function presensiHarian(Ptk $ptk, StatusPresensi $status, ?string $keterangan = null): PresensiHarian
    {
        return PresensiHarian::factory()->create([
            'ptk_id' => $ptk->id,
            'siswa_id' => null,
            'tanggal' => '2026-12-07',
            'status' => $status,
            'kelompok' => KelompokPresensi::Ptk->value,
            'keterangan' => $keterangan,
            'jam_masuk' => null,
            'menit_terlambat' => null,
        ]);
    }
}
