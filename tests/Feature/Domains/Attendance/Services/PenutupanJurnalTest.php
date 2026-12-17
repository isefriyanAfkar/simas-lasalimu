<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\PenutupanJurnal;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\KesehatanServer;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Penutupan jurnal (PenutupanJurnalService, simas:tutup-jurnal) dengan
 * jadwal contoh JadwalMengajarContoh: Senin 7 Desember 2026 ditutup sesudah
 * harinya lewat. Jurnal mulai berlaku 7 Desember 2026. Selasa tidak punya
 * roster.
 */
class PenutupanJurnalTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Singleton settings perlu di-reset tiap test supaya rollback
        // LazilyRefreshDatabase tidak meninggalkan nilai lama di memori.
        $this->app->forgetInstance(CatatanKesehatan::class);

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $this->jurnalMulaiBerlaku('2026-12-07');
    }

    public function test_blok_terjadwal_tanpa_jurnal_menjadi_tidak_terisi_sesudah_harinya_lewat(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 3));
        $penggantian = app(JurnalMengajarService::class)->tunjukPengganti($this->operator, [
            'tanggal' => '2026-12-07',
            'ptk_asal_id' => $this->sari->id,
            'blok' => $this->blokContoh($this->sari, 5)->kunci(),
            'ptk_pengganti_id' => $this->hafida->id,
            'alasan' => 'dinas',
        ]);

        $hasil = $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([['tanggal' => '2026-12-07', 'ada_pelajaran' => true, 'tidak_terisi' => 4, 'alpa' => 0, 'bolos' => 0]], $hasil);
        $this->assertSame([
            [1, 2, '07:00:00', '08:30:00', $this->xa->id, null, $this->mtk->id, 'terjadwal', $this->darto->id, $this->penugasan($this->darto, $this->xa->id, $this->mtk->id), null, null, null, null],
            [4, 4, '09:15:00', '10:00:00', $this->xa->id, null, $this->mapel('P5'), 'terjadwal', $this->darto->id, $this->penugasan($this->darto, $this->xa->id, $this->mapel('P5')), null, null, null, null],
            [5, 5, '10:15:00', '11:00:00', $this->xb->id, null, $this->mapel('BK'), 'terjadwal', $this->hafida->id, null, $penggantian->id, null, null, null],
            [6, 6, '11:00:00', '11:45:00', null, $this->pjok->id, $this->pjok->mata_pelajaran_id, 'terjadwal', $this->sari->id, null, null, null, null, null],
        ], PertemuanKelas::query()->where('status', 'tidak_terisi')->orderBy('jam_mulai_ke')->get()->map(fn (PertemuanKelas $jurnal): array => [
            $jurnal->jam_mulai_ke, $jurnal->jam_selesai_ke, $jurnal->mulai, $jurnal->selesai, $jurnal->rombel_id, $jurnal->kelompok_mapel_pilihan_id, $jurnal->mata_pelajaran_id,
            $jurnal->jenis->value, $jurnal->ptk_id, $jurnal->penugasan_mengajar_id, $jurnal->penggantian_guru_id, $jurnal->alasan, $jurnal->diisi_oleh, $jurnal->materi,
        ])->all());
        $this->assertSame(['terlaksana'], PertemuanKelas::query()->where('jam_mulai_ke', 3)->pluck('status')->map->value->all());
        $this->assertSame($this->ganjil->id, PertemuanKelas::query()->where('status', 'tidak_terisi')->value('semester_id'));

        $penutupan = PenutupanJurnal::query()->sole();
        $this->assertSame(['2026-12-07', true, 4, 0, 0, '2026-12-08 00:10:00'], [$penutupan->tanggal->toDateString(), $penutupan->ada_pelajaran, $penutupan->jumlah_tidak_terisi, $penutupan->jumlah_alpa, $penutupan->jumlah_bolos, $penutupan->ditutup_pada->format('Y-m-d H:i:s')]);
    }

    /**
     * Siswa dipulangkan lebih awal lewat pengecualian waktu (mulai pulang
     * 10.15): blok yang mulai pukul 10.15 atau sesudahnya menjadi tidak
     * terlaksana karena pulang lebih awal, tanpa kehadiran, dan tidak
     * dihitung tidak terisi. Blok sebelumnya tetap tidak terisi.
     */
    public function test_blok_sesudah_jam_pulang_lebih_awal_menjadi_tidak_terlaksana_bukan_tidak_terisi(): void
    {
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-07', 'kelompok' => KelompokPresensi::Siswa, 'mulai_masuk' => '06:00:00', 'batas_masuk' => '07:15:00', 'mulai_pulang' => '10:15:00', 'batas_pulang' => '12:00:00']);

        $hasil = $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([['tanggal' => '2026-12-07', 'ada_pelajaran' => true, 'tidak_terisi' => 3, 'alpa' => 0, 'bolos' => 0]], $hasil);
        $this->assertSame([[1, 'tidak_terisi', null], [3, 'tidak_terisi', null], [4, 'tidak_terisi', null], [5, 'tidak_terlaksana', 'pulang_lebih_awal'], [6, 'tidak_terlaksana', 'pulang_lebih_awal']], PertemuanKelas::query()->orderBy('jam_mulai_ke')->get()->map(fn (PertemuanKelas $jurnal): array => [
            $jurnal->jam_mulai_ke, $jurnal->status->value, $jurnal->alasan?->value,
        ])->all());
        $this->assertSame(0, KehadiranKelas::query()->count());
        $this->assertSame(3, PenutupanJurnal::query()->sole()->jumlah_tidak_terisi);
    }

    /**
     * Jumat 11 Desember tanpa pengecualian waktu: Mulai pulang siswa 11.00
     * di jadwal mingguan tidak membuat blok 11.00–11.45 yang kosong menjadi
     * pulang lebih awal; blok itu tetap tidak terisi.
     */
    public function test_hari_biasa_tanpa_pengecualian_tetap_tidak_terisi_walau_mulai_pulang_mingguan_lebih_awal(): void
    {
        EntriRoster::factory()->create(['versi_roster_id' => VersiRoster::query()->value('id'), 'hari' => Hari::Jumat, 'jam_ke' => 6, 'penugasan_mengajar_id' => null, 'kelompok_mapel_pilihan_id' => $this->pjok->id]);
        WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Jumat->value)->update(['mulai_pulang' => '11:00:00']);

        $this->tutup('2026-12-12 00:10:00');

        $jumat = PertemuanKelas::query()->where('tanggal', '2026-12-11')->sole();
        $this->assertSame([6, 'tidak_terisi', null], [$jumat->jam_mulai_ke, $jumat->status->value, $jumat->alasan?->value]);
        $this->assertSame(1, PenutupanJurnal::query()->where('tanggal', '2026-12-11')->sole()->jumlah_tidak_terisi);
    }

    public function test_tanggal_ditutup_sesudah_harinya_lewat_dan_mulai_tanggal_berlaku(): void
    {
        $this->assertSame([], $this->tutup('2026-12-07 23:55:00'));

        $this->jurnalMulaiBerlaku(null);
        $this->assertSame([], $this->tutup('2026-12-08 00:10:00'));

        $this->jurnalMulaiBerlaku('2026-12-08');
        $this->assertSame([['tanggal' => '2026-12-08', 'ada_pelajaran' => false, 'tidak_terisi' => 0, 'alpa' => 0, 'bolos' => 0]], $this->tutup('2026-12-09 00:10:00'));
        $this->assertSame(0, PertemuanKelas::query()->count());

        $this->jurnalMulaiBerlaku('2026-12-07');
        $this->assertSame(['2026-12-07', '2026-12-09', '2026-12-10'], array_column($this->tutup('2026-12-11 06:00:00'), 'tanggal'));
    }

    public function test_tanggal_yang_terlewat_ditutup_urut_dari_yang_terlama(): void
    {
        $hasil = $this->tutup('2026-12-10 06:00:00');

        $this->assertSame(['2026-12-07', '2026-12-08', '2026-12-09'], array_column($hasil, 'tanggal'));
        $this->assertSame([true, false, false], array_column($hasil, 'ada_pelajaran'));
    }

    public function test_galat_di_satu_tanggal_dicatat_di_log_dan_tanggal_lain_tetap_ditutup(): void
    {
        $asli = app(PertemuanGuru::class);
        $this->instance(PertemuanGuru::class, Mockery::mock(PertemuanGuru::class)->makePartial()
            ->shouldReceive('blokTerjadwal')
            ->andReturnUsing(fn (string $tanggal): array => $tanggal === '2026-12-08' ? throw new RuntimeException('Galat uji.') : $asli->blokTerjadwal($tanggal))
            ->getMock());
        Log::spy();

        $this->assertSame(['2026-12-07', '2026-12-09'], array_column($this->tutup('2026-12-10 06:00:00'), 'tanggal'));

        $this->assertSame(['2026-12-07', '2026-12-09'], PenutupanJurnal::query()->orderBy('tanggal')->get()->map(fn (PenutupanJurnal $baris): string => $baris->tanggal->toDateString())->all());
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $pesan, array $konteks): bool => $pesan === 'Penutupan jurnal tanggal 2026-12-08 gagal.'
            && $konteks['exception'] instanceof RuntimeException && $konteks['exception']->getMessage() === 'Galat uji.');
        $this->assertSame('belum pernah tercatat', $this->barisPenutupanDiKesehatanServer());
        $this->app->forgetInstance(CatatanKesehatan::class);
        $this->assertSame('jurnal', app(CatatanKesehatan::class)->penutupan_gagal_jenis);
        $this->assertSame('RuntimeException: Galat uji.', app(CatatanKesehatan::class)->penutupan_gagal_pesan);
        $this->assertSame('2026-12-10 06:00:00', app(KesehatanServer::class)->penutupanGagalTerbuka()['pada']->format('Y-m-d H:i:s'));

        $this->instance(PertemuanGuru::class, $asli);
        $this->assertSame(['2026-12-08'], array_column($this->tutup('2026-12-10 06:15:00'), 'tanggal'));
        $this->assertSame('10/12/2026 06.15', $this->barisPenutupanDiKesehatanServer());
        $this->assertNull(app(KesehatanServer::class)->penutupanGagalTerbuka());
    }

    public function test_dijalankan_dua_kali_tetap_satu_baris(): void
    {
        $this->tutup('2026-12-08 00:10:00');
        $this->assertSame([], $this->tutup('2026-12-08 00:25:00'));

        $this->assertSame(5, PertemuanKelas::query()->where('status', 'tidak_terisi')->count());
        $this->assertSame(1, PenutupanJurnal::query()->count());
    }

    public function test_hari_libur_tidak_dihitung(): void
    {
        HariLibur::factory()->create(['tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07']);

        $this->assertSame([['tanggal' => '2026-12-07', 'ada_pelajaran' => false, 'tidak_terisi' => 0, 'alpa' => 0, 'bolos' => 0]], $this->tutup('2026-12-08 00:10:00'));
        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_jam_yang_ditukar_tidak_dihitung(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:50:00', 'Asia/Jakarta'));
        app(JurnalMengajarService::class)->tukar($this->hafida->user, [
            'tanggal' => '2026-12-07',
            'sasaran' => 'r'.$this->xb->id.'-m'.$this->mtk->id,
            'jam_mulai_ke' => 6,
            'jam_selesai_ke' => 6,
            'asli_tanggal' => '2026-12-07',
            'asli_blok' => $this->blokContoh($this->hafida, 3)->kunci(),
            'materi' => 'Persamaan kuadrat',
        ], $this->fotoContoh());

        $this->tutup('2026-12-08 00:10:00');

        $this->assertSame(
            ['1 tidak_terisi', '3 ditukar', '4 tidak_terisi', '5 tidak_terisi', '6 terlaksana', '6 tidak_terisi'],
            PertemuanKelas::query()->orderBy('jam_mulai_ke')->orderBy('status')->get()->map(fn (PertemuanKelas $jurnal): string => $jurnal->jam_mulai_ke.' '.$jurnal->status->value)->all(),
        );
    }

    public function test_tidak_hadir_menjadi_bolos_kalau_masuk_gerbang_sebelum_blok_berakhir_dan_alpa_kalau_tidak(): void
    {
        $this->gerbang($this->andi, '08:29:00');
        $this->gerbang($this->budi, '08:30:00');
        $this->gerbang($this->eka, null);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir', $this->budi->id => 'tidak_hadir', $this->citra->id => 'tidak_hadir']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 3), [$this->eka->id => 'tidak_hadir']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 11:00:00', 'Asia/Jakarta'));
        $this->isi($this->sari, $this->blokContoh($this->sari, 6), [$this->andi->id => 'sakit', $this->eka->id => 'hadir']);

        $hasil = $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([[2, 2]], array_map(fn (array $hari): array => [$hari['alpa'], $hari['bolos']], $hasil));
        $this->assertSame([
            'Citra jam 1 alpa', 'Andi jam 1 bolos', 'Budi jam 1 alpa', 'Eka jam 3 bolos', 'Andi jam 6 sakit', 'Eka jam 6 hadir',
        ], KehadiranKelas::query()->with(['siswa.user', 'pertemuan'])->orderBy('id')->get()->map(fn (KehadiranKelas $baris): string => $baris->siswa->user->name.' jam '.$baris->pertemuan->jam_mulai_ke.' '.$baris->status->value)->all());
        $penutupan = PenutupanJurnal::query()->sole();
        $this->assertSame([2, 2], [$penutupan->jumlah_alpa, $penutupan->jumlah_bolos]);
    }

    /**
     * Senin ini tidak punya jadwal gerbang siswa: "tidak hadir" menjadi alpa
     * tanpa pemeriksaan bolos, juga kalau ada catatan masuk gerbang.
     */
    public function test_hari_tanpa_jadwal_gerbang_siswa_tidak_hadir_menjadi_alpa_tanpa_pemeriksaan_bolos(): void
    {
        $this->gerbang($this->andi, '06:50:00');
        WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Senin->value)->update(['hari_sekolah' => false, 'mulai_masuk' => null, 'batas_masuk' => null, 'mulai_pulang' => null, 'batas_pulang' => null]);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir']);

        $hasil = $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([[1, 0]], array_map(fn (array $hari): array => [$hari['alpa'], $hari['bolos']], $hasil));
        $this->assertSame(['Andi alpa penutupan'], array_values(array_filter($this->kehadiranJam(1), fn (string $baris): bool => str_starts_with($baris, 'Andi'))));
    }

    public function test_tidak_hadir_yang_sakit_atau_izin_di_gerbang_menjadi_sakit_atau_izin_dari_penutupan(): void
    {
        $this->gerbangStatus($this->andi, StatusPresensi::Sakit);
        $this->gerbangStatus($this->budi, StatusPresensi::Izin);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir', $this->budi->id => 'tidak_hadir', $this->citra->id => 'tidak_hadir']);

        $hasil = $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([[1, 0]], array_map(fn (array $hari): array => [$hari['alpa'], $hari['bolos']], $hasil));
        $this->assertSame(['Andi sakit penutupan', 'Budi izin penutupan', 'Citra alpa penutupan'], $this->kehadiranJam(1));
    }

    public function test_tidak_hadir_yang_dispensasi_di_gerbang_menjadi_dispensasi_dari_penutupan(): void
    {
        $this->gerbangStatus($this->andi, StatusPresensi::Dispensasi);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir', $this->citra->id => 'tidak_hadir']);

        $hasil = $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([[1, 0]], array_map(fn (array $hari): array => [$hari['alpa'], $hari['bolos']], $hasil));
        $this->assertSame(['Andi dispensasi penutupan', 'Budi hadir guru', 'Citra alpa penutupan'], $this->kehadiranJam(1));
    }

    public function test_gerbang_yang_menjadi_dispensasi_sesudah_penutupan_hanya_mengubah_alpa_dari_penutupan(): void
    {
        $this->gerbang($this->andi, '07:30:00');
        $andi = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();
        $budi = $this->gerbangStatus($this->budi, StatusPresensi::Alpa);
        $citra = $this->gerbangStatus($this->citra, StatusPresensi::Alpa);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir', $this->budi->id => 'izin', $this->citra->id => 'tidak_hadir']);
        $this->tutup('2026-12-08 00:10:00');

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        foreach ([$andi, $budi, $citra] as $rekap) {
            app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'dispensasi', 'keterangan' => 'Lomba debat', 'alasan' => 'Surat tugas datang.']);
        }

        $this->assertSame(['Andi bolos penutupan', 'Budi izin guru', 'Citra dispensasi penutupan'], $this->kehadiranJam(1));
        $this->assertSame(
            [['Citra', 'alpa', 'dispensasi']],
            Activity::query()->where('event', 'kehadiran_kelas_disesuaikan')->orderBy('id')->get()->map(fn (Activity $log): array => [
                $log->properties['siswa'], $log->attribute_changes['old']['status'], $log->attribute_changes['attributes']['status'],
            ])->all(),
        );
    }

    /**
     * Blok jam ke-1 berakhir 08.30. Andi salah dicatat dispensasi, Budi
     * sakit, Citra izin tetapi gurunya mengisi hadir.
     */
    public function test_koreksi_gerbang_keluar_dari_sakit_izin_atau_dispensasi_menghitung_ulang_kehadiran_kelas(): void
    {
        $andi = $this->gerbangStatus($this->andi, StatusPresensi::Dispensasi);
        $budi = $this->gerbangStatus($this->budi, StatusPresensi::Sakit);
        $citra = $this->gerbangStatus($this->citra, StatusPresensi::Izin);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir', $this->budi->id => 'tidak_hadir', $this->citra->id => 'hadir']);
        $this->tutup('2026-12-08 00:10:00');
        $this->assertSame(['Andi dispensasi penutupan', 'Budi sakit penutupan', 'Citra hadir guru'], $this->kehadiranJam(1));

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $andi, ['status' => 'alpa', 'alasan' => 'Salah catat, tidak ikut lomba.']);
        app(PresensiGerbangService::class)->koreksi($this->operator->fresh(), $budi, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Ternyata masuk.']);
        app(PresensiGerbangService::class)->koreksi($this->operator->fresh(), $citra, ['status' => 'alpa', 'alasan' => 'Surat izin palsu.']);

        $this->assertSame(['Andi alpa penutupan', 'Budi bolos penutupan', 'Citra hadir guru'], $this->kehadiranJam(1));
        $this->assertSame(
            [['Andi', 'dispensasi', 'alpa'], ['Budi', 'sakit', 'bolos']],
            Activity::query()->where('event', 'kehadiran_kelas_disesuaikan')->orderBy('id')->get()->map(fn (Activity $log): array => [
                $log->properties['siswa'], $log->attribute_changes['old']['status'], $log->attribute_changes['attributes']['status'],
            ])->all(),
        );
        $this->assertSame([$this->operator->id], Activity::query()->where('event', 'kehadiran_kelas_disesuaikan')->distinct()->pluck('causer_id')->all());
    }

    /**
     * Blok jam ke-1 berakhir 08.30. Citra lupa scan lalu dikoreksi hadir
     * pukul 07.00 (bolos), kemudian jam masuknya dikoreksi ke 09.00 (alpa).
     */
    public function test_koreksi_gerbang_hadir_alpa_atau_jam_masuk_menghitung_ulang_kehadiran_kelas(): void
    {
        $citra = $this->gerbangStatus($this->citra, StatusPresensi::Alpa);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->citra->id => 'tidak_hadir', $this->budi->id => 'hadir']);
        $this->tutup('2026-12-08 00:10:00');
        $this->assertSame(['Andi hadir guru', 'Budi hadir guru', 'Citra alpa penutupan'], $this->kehadiranJam(1));

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $citra, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Lupa scan, ternyata masuk.']);

        $this->assertSame(['Andi hadir guru', 'Budi hadir guru', 'Citra bolos penutupan'], $this->kehadiranJam(1));

        app(PresensiGerbangService::class)->koreksi($this->operator->fresh(), $citra->fresh(), ['status' => 'hadir', 'jam_masuk' => '09:00', 'alasan' => 'Jam masuk salah ketik.']);

        $this->assertSame(['Andi hadir guru', 'Budi hadir guru', 'Citra alpa penutupan'], $this->kehadiranJam(1));
        $this->assertSame(
            [['Citra', 'alpa', 'bolos'], ['Citra', 'bolos', 'alpa']],
            Activity::query()->where('event', 'kehadiran_kelas_disesuaikan')->orderBy('id')->get()->map(fn (Activity $log): array => [
                $log->properties['siswa'], $log->attribute_changes['old']['status'], $log->attribute_changes['attributes']['status'],
            ])->all(),
        );
        $this->assertSame([$this->operator->id], Activity::query()->where('event', 'kehadiran_kelas_disesuaikan')->distinct()->pluck('causer_id')->all());
    }

    public function test_status_yang_dipilih_guru_tercatat_berasal_dari_guru(): void
    {
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'sakit', $this->budi->id => 'dispensasi']);

        $this->assertSame(['Andi sakit guru', 'Budi dispensasi guru', 'Citra hadir guru'], $this->kehadiranJam(1));
    }

    public function test_jurnal_yang_dibuka_lagi_hanya_mengubah_asal_status_yang_diubah_guru(): void
    {
        $this->gerbangStatus($this->andi, StatusPresensi::Sakit);
        $this->gerbangStatus($this->budi, StatusPresensi::Izin);
        $blok = $this->blokContoh($this->hafida, 1);
        $this->isi($this->hafida, $blok, [$this->andi->id => 'tidak_hadir', $this->budi->id => 'tidak_hadir']);
        $this->tutup('2026-12-08 00:10:00');
        $jurnal = PertemuanKelas::query()->where('jam_mulai_ke', 1)->sole();
        app(JurnalMengajarService::class)->bukaKunci($this->operator, $jurnal, ['alasan' => 'Guru salah isi.']);

        app(JurnalMengajarService::class)->isi($this->hafida->user, [
            'tanggal' => '2026-12-07',
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($jurnal->refresh()),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => [$this->andi->id => 'sakit', $this->budi->id => 'hadir'],
        ], null);

        $this->assertSame(['Andi sakit penutupan', 'Budi hadir guru', 'Citra hadir guru'], $this->kehadiranJam(1));
    }

    public function test_gerbang_yang_dikoreksi_menjadi_sakit_atau_izin_sesudah_penutupan_mengubah_alpa_dari_penutupan(): void
    {
        $this->gerbang($this->andi, '07:30:00');
        $citra = $this->gerbangStatus($this->citra, StatusPresensi::Alpa);
        $andi = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();
        $budi = $this->gerbangStatus($this->budi, StatusPresensi::Alpa);
        $eka = $this->gerbangStatus($this->eka, StatusPresensi::Alpa);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir', $this->budi->id => 'dispensasi', $this->citra->id => 'tidak_hadir']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 3), [$this->eka->id => 'tidak_hadir']);
        $this->tutup('2026-12-08 00:10:00');
        KehadiranKelas::query()->where('siswa_id', $this->citra->id)->update(['asal_status' => null]);

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        foreach ([[$citra, 'sakit'], [$eka, 'izin'], [$andi, 'sakit'], [$budi, 'izin']] as [$rekap, $status]) {
            app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => $status, 'alasan' => 'Surat dokter datang.']);
        }

        $this->assertSame(['Andi bolos penutupan', 'Budi dispensasi guru', 'Citra sakit penutupan'], $this->kehadiranJam(1));
        $this->assertSame(['Eka izin penutupan'], $this->kehadiranJam(3));
        $this->assertSame(
            [['Citra', 'X-A · Matematika · Jam ke-1–2', 'alpa', 'sakit'], ['Eka', 'X-B · Matematika · Jam ke-3', 'alpa', 'izin']],
            Activity::query()->where('event', 'kehadiran_kelas_disesuaikan')->orderBy('id')->get()->map(fn (Activity $log): array => [
                $log->properties['siswa'], $log->properties['pertemuan'], $log->attribute_changes['old']['status'], $log->attribute_changes['attributes']['status'],
            ])->all(),
        );
        $this->assertSame($this->operator->id, Activity::query()->where('event', 'kehadiran_kelas_disesuaikan')->value('causer_id'));
    }

    public function test_presensi_manual_sakit_sesudah_penutupan_mengubah_alpa_dari_penutupan(): void
    {
        $this->mulaiPresensi('2026-11-30');
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->citra->id => 'tidak_hadir']);
        $this->tutup('2026-12-08 00:10:00');

        app(PresensiGerbangService::class)->catatManual($this->operator, ['kelompok' => 'siswa', 'orang_id' => $this->citra->id, 'tanggal' => '2026-12-07', 'status' => 'sakit']);

        $this->assertSame(['Andi hadir guru', 'Budi hadir guru', 'Citra sakit penutupan'], $this->kehadiranJam(1));
    }

    public function test_gerbang_tidak_mengubah_kehadiran_kelas_sesudah_semesternya_berakhir(): void
    {
        $citra = $this->gerbangStatus($this->citra, StatusPresensi::Alpa);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->citra->id => 'tidak_hadir']);
        $this->tutup('2026-12-08 00:10:00');

        $this->travelTo(CarbonImmutable::parse('2027-01-04 09:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $citra, ['status' => 'sakit', 'alasan' => 'Surat dokter datang.']);

        $this->assertSame(['Andi hadir guru', 'Budi hadir guru', 'Citra alpa penutupan'], $this->kehadiranJam(1));
        $this->assertSame(0, Activity::query()->where('event', 'kehadiran_kelas_disesuaikan')->count());
    }

    public function test_perintah_menutup_dan_dijadwalkan_setiap_15_menit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 23:00:00', 'Asia/Jakarta'));
        $this->artisan('simas:tutup-jurnal')
            ->expectsOutputToContain('Tidak ada tanggal jurnal yang perlu ditutup.')
            ->assertSuccessful();

        $this->travelTo(CarbonImmutable::parse('2026-12-09 00:10:00', 'Asia/Jakarta'));
        $this->artisan('simas:tutup-jurnal')
            ->expectsOutputToContain('2026-12-07: 5 jam tidak terisi, 0 alpa, 0 bolos.')
            ->expectsOutputToContain('2026-12-08: tidak ada pelajaran.')
            ->assertSuccessful();

        $tutup = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'simas:tutup-jurnal'));
        $this->assertNotNull($tutup);
        $this->assertSame('*/15 * * * *', $tutup->expression);
        $this->assertTrue($tutup->withoutOverlapping);
        $this->assertSame(10, $tutup->expiresAt);
    }

    /**
     * @return list<array{tanggal: string, ada_pelajaran: bool, tidak_terisi: int, alpa: int, bolos: int}>
     */
    private function tutup(string $waktu): array
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));

        return app(PenutupanJurnalService::class)->jalankan();
    }

    /**
     * Nilai baris "Penutupan jurnal terakhir berhasil" di Kesehatan Server.
     */
    private function barisPenutupanDiKesehatanServer(): string
    {
        foreach (app(KesehatanServer::class)->periksa() as $baris) {
            if ($baris['nama'] === 'Penutupan jurnal terakhir berhasil') {
                return $baris['nilai'];
            }
        }

        $this->fail('Baris penutupan jurnal tidak ada di Kesehatan Server.');
    }

    private function jurnalMulaiBerlaku(?string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->jurnal_mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    /**
     * Catatan gerbang Senin: hadir dengan jam masuk itu (null untuk catatan
     * lama tanpa jam masuk).
     */
    private function gerbang(Siswa $siswa, ?string $jamMasuk): void
    {
        PresensiHarian::factory()->create(['siswa_id' => $siswa->id, 'tanggal' => '2026-12-07', 'jam_masuk' => $jamMasuk]);
    }

    /**
     * Catatan gerbang Senin dengan status tanpa jam masuk (sakit, izin,
     * alpa).
     */
    private function gerbangStatus(Siswa $siswa, StatusPresensi $status): PresensiHarian
    {
        return PresensiHarian::factory()->create(['siswa_id' => $siswa->id, 'tanggal' => '2026-12-07', 'status' => $status, 'jam_masuk' => null, 'menit_terlambat' => null]);
    }

    private function mulaiPresensi(string $tanggal): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = $tanggal;
        $pengaturan->save();
    }

    /**
     * "Nama status asal" setiap kehadiran di jurnal yang dimulai jam ke-$jamKe,
     * urut nama.
     *
     * @return list<string>
     */
    private function kehadiranJam(int $jamKe): array
    {
        return KehadiranKelas::query()->with('siswa.user')
            ->whereIn('pertemuan_kelas_id', PertemuanKelas::query()->where('jam_mulai_ke', $jamKe)->select('id'))
            ->get()
            ->map(fn (KehadiranKelas $baris): string => $baris->siswa->user->name.' '.$baris->status->value.' '.($baris->asal_status->value ?? '-'))
            ->sort()->values()->all();
    }

    /**
     * @param  array<int, string>  $kehadiran
     */
    private function isi(Ptk $guru, BlokPertemuan $blok, array $kehadiran = []): PertemuanKelas
    {
        return app(JurnalMengajarService::class)->isi($guru->user, [
            'tanggal' => $blok->tanggal,
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => $kehadiran,
        ], $this->fotoContoh());
    }

    private function penugasan(Ptk $guru, int $rombelId, int $mapelId): int
    {
        return (int) PenugasanMengajar::query()->where('ptk_id', $guru->id)->where('rombel_id', $rombelId)->where('mata_pelajaran_id', $mapelId)->value('id');
    }

    private function mapel(string $kode): int
    {
        return (int) MataPelajaran::query()->where('kode', $kode)->value('id');
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
