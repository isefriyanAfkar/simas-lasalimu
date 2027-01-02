<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Events\KehadiranKelasBerubah;
use App\Domains\Attendance\Events\PresensiDihapus;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\HariLiburService;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Mencatat dan membatalkan skorsing (SkorsingService) menyesuaikan hari yang
 * sudah ditutup di gerbang dan di kelas. Jadwal contoh JadwalMengajarContoh
 * (Senin 7 Desember 2026 pukul 07.10, jam ke-1 Matematika X-A). Presensi
 * berlaku sejak 7 Desember; BK adalah Sari. Setiap siswa X-A masuk gerbang
 * 06.50 pada 7 Desember, kecuali yang diubah test; Fira sakit di gerbang.
 */
class SkorsingHariTertutupTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private User $bk;

    private Siswa $fira;

    /**
     * @var list<array{string, list<int>}>
     */
    private array $dihapus = [];

    /**
     * @var list<array{int, JenisKejadianPresensi}>
     */
    private array $tercatat = [];

    /**
     * @var list<array{string, list<int>}>
     */
    private array $kelasBerubah = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => LayananMapel::Bk->value]);
        $this->bk = $this->sari->user;
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-07';
        $pengaturan->jurnal_mulai_berlaku = '2026-12-07';
        $pengaturan->save();
        $this->fira = $this->siswaContoh('Fira', $this->xa);

        foreach ([$this->andi, $this->budi, $this->citra, $this->eka] as $siswa) {
            PresensiHarian::factory()->create(['siswa_id' => $siswa->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '06:50:00', 'rombel_id' => $siswa->is($this->eka) ? $this->xb->id : $this->xa->id]);
        }

        PresensiHarian::factory()->create(['siswa_id' => $this->fira->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Sakit, 'jam_masuk' => null, 'menit_terlambat' => null, 'rombel_id' => $this->xa->id]);

        Event::listen(PresensiDihapus::class, function (PresensiDihapus $event): void {
            $this->dihapus[] = [$event->tanggal, $event->siswaId];
        });
        Event::listen(PresensiTercatat::class, function (PresensiTercatat $event): void {
            $this->tercatat[] = [$event->presensiHarianId, $event->jenis];
        });
        Event::listen(KehadiranKelasBerubah::class, function (KehadiranKelasBerubah $event): void {
            $this->kelasBerubah[] = [$event->tanggal, $event->siswaId];
        });
    }

    public function test_catat_mundur_menghapus_alpa_otomatis_tanpa_scan_di_hari_tertutup(): void
    {
        PresensiHarian::query()->where('siswa_id', $this->citra->id)->delete();
        $this->tutupHari();
        $sebelum = $this->jumlahAlpa();
        $this->assertSame(['alpa otomatis', 'alpa otomatis'], [$this->gerbang($this->citra, '2026-12-07'), $this->gerbang($this->citra, '2026-12-08')]);
        $this->dihapus = [];

        $this->catat($this->citra, '2026-12-07', '2026-12-08');

        $this->assertSame([null, null], [$this->gerbang($this->citra, '2026-12-07'), $this->gerbang($this->citra, '2026-12-08')]);
        $this->assertSame(['alpa otomatis', 'alpa otomatis'], [$this->gerbang($this->budi, '2026-12-08'), $this->gerbang($this->andi, '2026-12-08')]);
        $this->assertSame([$sebelum['2026-12-07'] - 1, $sebelum['2026-12-08'] - 1], array_values($this->jumlahAlpa()));
        $this->assertSame([['2026-12-07', [$this->citra->id]], ['2026-12-08', [$this->citra->id]]], $this->dihapus);
        $log = Activity::query()->where('log_name', 'presensi')->where('event', 'alpa_otomatis_dihapus')->get();
        $this->assertSame(['2026-12-07', '2026-12-08'], $log->map(fn (Activity $baris): string => $baris->properties['tanggal'])->sort()->values()->all());
        $this->assertSame([$this->citra->id], $log->map(fn (Activity $baris): int => $baris->properties['siswa_id'])->unique()->values()->all());
    }

    public function test_alpa_yang_punya_scan_dan_alpa_manual_tidak_tersentuh(): void
    {
        PresensiHarian::query()->where('siswa_id', $this->citra->id)->delete();
        $this->tutupHari();
        $alpaCitra = PresensiHarian::query()->where('siswa_id', $this->citra->id)->where('tanggal', '2026-12-07')->sole();
        DB::table('scan_presensi')->insert(['jenis' => 'gerbang', 'dipindai_pada' => '2026-12-07 17:30:00', 'tanggal' => '2026-12-07', 'kode_dibaca' => '1', 'metode' => 'rfid', 'hasil' => 'ditolak', 'pesan' => 'Uji', 'siswa_id' => $this->citra->id, 'presensi_harian_id' => $alpaCitra->id, 'created_at' => '2026-12-07 17:30:00']);
        PresensiHarian::query()->where('siswa_id', $this->budi->id)->where('tanggal', '2026-12-07')->update(['status' => StatusPresensi::Alpa->value, 'sumber' => 'manual', 'jam_masuk' => null, 'menit_terlambat' => null]);
        $sebelum = $this->jumlahAlpa();
        $this->dihapus = [];

        $this->catat($this->citra, '2026-12-07', '2026-12-07');
        $this->catat($this->budi, '2026-12-07', '2026-12-07');

        $this->assertSame('alpa otomatis', $this->gerbang($this->citra, '2026-12-07'));
        $this->assertSame('alpa manual', $this->gerbang($this->budi, '2026-12-07'));
        $this->assertSame($sebelum, $this->jumlahAlpa());
        $this->assertSame([], $this->dihapus);
        $this->assertSame(0, Activity::query()->where('event', 'alpa_otomatis_dihapus')->count());
    }

    public function test_hari_libur_dan_tanggal_depan_tidak_disentuh(): void
    {
        app(HariLiburService::class)->tambah(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-08', 'kelompok' => 'siswa']);
        PresensiHarian::query()->where('siswa_id', $this->citra->id)->delete();
        $this->tutupHari();
        $this->assertFalse(PenutupanPresensi::query()->where('kelompok', 'siswa')->where('tanggal', '2026-12-08')->sole()->hari_sekolah);
        $this->dihapus = [];
        $this->tercatat = [];

        $this->catat($this->citra, '2026-12-07', '2026-12-11');

        $this->assertNull($this->gerbang($this->citra, '2026-12-07'));
        $this->assertSame([['2026-12-07', [$this->citra->id]]], $this->dihapus);
        $this->assertSame([], $this->tercatat);
        $this->assertSame(['2026-12-07', '2026-12-08'], PenutupanPresensi::query()->where('kelompok', 'siswa')->orderBy('tanggal')->get()->map(fn (PenutupanPresensi $hari): string => $hari->tanggal->toDateString())->all());
        $this->assertSame(0, PresensiHarian::query()->where('kelompok', 'siswa')->whereDate('tanggal', '>=', '2026-12-08')->count());

        app(SkorsingService::class)->batal($this->bk, SkorsingSiswa::query()->sole(), 'Salah catat');

        $this->assertSame('alpa otomatis', $this->gerbang($this->citra, '2026-12-07'));
        $this->assertSame(0, PresensiHarian::query()->where('kelompok', 'siswa')->whereDate('tanggal', '>=', '2026-12-08')->count());
    }

    public function test_catat_mundur_mengubah_kehadiran_kelas_menjadi_skorsing(): void
    {
        $this->siapkanKelasTertutup();
        $this->assertSame(['Andi hadir guru', 'Budi bolos penutupan', 'Citra alpa penutupan', 'Fira sakit penutupan'], $this->kelas('2026-12-07'));
        $this->kelasBerubah = [];

        $this->catat($this->andi, '2026-12-07', '2026-12-08');
        $this->catat($this->budi, '2026-12-07', '2026-12-08');
        $this->catat($this->citra, '2026-12-07', '2026-12-08');

        // Budi ditandai tidak hadir oleh guru padahal hadir di gerbang: pengamatan itu diingat.
        $this->assertSame(['Andi skorsing skorsing', 'Budi skorsing skorsing_absen', 'Citra skorsing skorsing', 'Fira sakit penutupan'], $this->kelas('2026-12-07'));
        $this->assertSame(['skorsing'], KehadiranKelas::query()->whereIn('siswa_id', [$this->andi->id, $this->budi->id, $this->citra->id])->pluck('penanda')->map(fn ($penanda): string => $penanda->value)->unique()->values()->all());
        $this->assertSame([['2026-12-07', [$this->andi->id]], ['2026-12-07', [$this->budi->id]], ['2026-12-07', [$this->citra->id]]], $this->kelasBerubah);
        $this->assertSame(3, Activity::query()->where('log_name', 'presensi')->where('event', 'kehadiran_kelas_disesuaikan_skorsing')->count());
    }

    public function test_batal_memulihkan_alpa_gerbang_dan_menetapkan_ulang_kehadiran_kelas(): void
    {
        $this->siapkanKelasTertutup();
        $sebelum = $this->jumlahAlpa();
        $skorsing = [];

        foreach ([$this->andi, $this->budi, $this->citra, $this->fira] as $siswa) {
            $skorsing[] = $this->catat($siswa, '2026-12-07', '2026-12-08');
        }

        $this->assertSame(['Andi skorsing skorsing', 'Budi skorsing skorsing_absen', 'Citra skorsing skorsing', 'Fira skorsing skorsing'], $this->kelas('2026-12-07'));
        $this->assertNull($this->gerbang($this->fira, '2026-12-08'));
        $this->tercatat = [];
        $this->kelasBerubah = [];

        foreach ($skorsing as $satu) {
            app(SkorsingService::class)->batal($this->bk, $satu, 'Salah catat');
        }

        $this->assertSame(
            ['Andi hadir pembatalan_skorsing', 'Budi bolos penutupan', 'Citra alpa pembatalan_skorsing', 'Fira sakit pembatalan_skorsing'],
            $this->kelas('2026-12-07'),
        );
        $this->assertSame(['hadir scan', 'hadir scan', 'alpa otomatis', 'sakit scan'], array_map(fn (Siswa $siswa): ?string => $this->gerbang($siswa, '2026-12-07'), [$this->andi, $this->budi, $this->citra, $this->fira]));
        $this->assertSame(['alpa otomatis', 'alpa otomatis', 'alpa otomatis', 'alpa otomatis'], array_map(fn (Siswa $siswa): ?string => $this->gerbang($siswa, '2026-12-08'), [$this->andi, $this->budi, $this->citra, $this->fira]));
        $this->assertSame($sebelum, $this->jumlahAlpa());
        $alpa = PresensiHarian::query()->where('tanggal', '2026-12-08')->where('sumber', 'otomatis')->whereIn('siswa_id', [$this->andi->id, $this->budi->id, $this->citra->id, $this->fira->id])->get();
        $this->assertSame([$this->xa->id], $alpa->pluck('rombel_id')->unique()->values()->all());
        $kejadianAlpa = array_filter($this->tercatat, fn (array $kejadian): bool => $kejadian[1] === JenisKejadianPresensi::Alpa);
        $idAlpa = [...PresensiHarian::query()->where('tanggal', '2026-12-08')->whereIn('siswa_id', [$this->andi->id, $this->budi->id, $this->citra->id, $this->fira->id])->pluck('id')->all(), PresensiHarian::query()->where('tanggal', '2026-12-07')->where('siswa_id', $this->citra->id)->value('id')];
        $this->assertEqualsCanonicalizing($idAlpa, array_column($kejadianAlpa, 0));
        $this->assertCount(4, array_filter($this->kelasBerubah, fn (array $kejadian): bool => $kejadian[0] === '2026-12-07'));
        $this->assertSame(5, Activity::query()->where('log_name', 'presensi')->where('event', 'alpa_otomatis_dipulihkan')->count());
    }

    public function test_siswa_berstatus_keluar_tetap_dipulihkan_alpanya_dengan_rombel_skorsing(): void
    {
        $this->tutupHari();
        $skorsing = $this->catat($this->fira, '2026-12-08', '2026-12-08');
        $this->fira->update(['status' => 'keluar']);
        $this->assertNull($this->gerbang($this->fira, '2026-12-08'));

        app(SkorsingService::class)->batal($this->bk, $skorsing, 'Salah catat');

        $this->assertSame('alpa otomatis', $this->gerbang($this->fira, '2026-12-08'));
        $this->assertSame($this->xa->id, PresensiHarian::query()->where('siswa_id', $this->fira->id)->where('tanggal', '2026-12-08')->value('rombel_id'));
    }

    public function test_siswa_yang_pindah_rombel_dipulihkan_alpanya_dengan_rombel_skorsing(): void
    {
        PresensiHarian::query()->where('siswa_id', $this->citra->id)->delete();
        $this->tutupHari();
        $skorsing = $this->catat($this->citra, '2026-12-07', '2026-12-08');
        $this->assertSame([], $this->alpaCitra());
        PenempatanRombel::query()->where('siswa_id', $this->citra->id)->update(['rombel_id' => $this->xb->id]);

        app(SkorsingService::class)->batal($this->bk, $skorsing, 'Salah catat');

        $this->assertSame(['2026-12-07', '2026-12-08'], $this->alpaCitra());
        $this->assertSame([$this->xa->id], PresensiHarian::query()->where('siswa_id', $this->citra->id)->pluck('rombel_id')->unique()->values()->all());
    }

    public function test_siswa_yang_baru_masuk_sesudah_hari_itu_tidak_dipulihkan_alpanya(): void
    {
        $this->tutupHari();
        $skorsing = $this->catat($this->fira, '2026-12-08', '2026-12-08');
        $this->fira->update(['tanggal_masuk' => '2026-12-10']);

        app(SkorsingService::class)->batal($this->bk, $skorsing, 'Salah catat');

        $this->assertNull($this->gerbang($this->fira, '2026-12-08'));
    }

    public function test_hari_yang_belum_ditutup_menjadi_hadir_atau_tidak_hadir_sesuai_gerbang(): void
    {
        PresensiHarian::query()->where('siswa_id', $this->citra->id)->delete();
        $this->isi(['andi' => 'hadir', 'budi' => 'tidak_hadir', 'citra' => 'tidak_hadir', 'fira' => 'tidak_hadir']);
        $this->catat($this->andi, '2026-12-07', '2026-12-07');
        $skorsingCitra = $this->catat($this->citra, '2026-12-07', '2026-12-07');
        $this->assertSame(['Andi skorsing skorsing', 'Budi tidak_hadir guru', 'Citra skorsing skorsing', 'Fira tidak_hadir guru'], $this->kelas('2026-12-07'));
        $this->assertSame(0, PenutupanPresensi::query()->count());

        app(SkorsingService::class)->batal($this->bk, SkorsingSiswa::query()->where('siswa_id', $this->andi->id)->sole(), 'Salah catat');
        app(SkorsingService::class)->batal($this->bk, $skorsingCitra, 'Salah catat');

        $this->assertSame(['Andi hadir pembatalan_skorsing', 'Budi tidak_hadir guru', 'Citra tidak_hadir pembatalan_skorsing', 'Fira tidak_hadir guru'], $this->kelas('2026-12-07'));
        $this->assertNull($this->gerbang($this->citra, '2026-12-07'));
        $this->assertSame(0, PenutupanPresensi::query()->count());

        $this->tutupHari();

        $this->assertSame(['Andi hadir pembatalan_skorsing', 'Budi bolos penutupan', 'Citra alpa pembatalan_skorsing', 'Fira sakit penutupan'], $this->kelas('2026-12-07'));
    }

    public function test_penyesuaian_gerbang_tidak_menyentuh_baris_pembatalan_skorsing_yang_hadir(): void
    {
        $this->siapkanKelasTertutup();
        $skorsing = $this->catat($this->andi, '2026-12-07', '2026-12-07');
        app(SkorsingService::class)->batal($this->bk, $skorsing, 'Salah catat');
        $this->assertSame('Andi hadir pembatalan_skorsing', $this->kelas('2026-12-07')[0]);

        app(PresensiGerbangService::class)->koreksi($this->operator, PresensiHarian::query()->where('siswa_id', $this->andi->id)->where('tanggal', '2026-12-07')->sole(), ['status' => 'sakit', 'keterangan' => 'Demam', 'alasan' => 'Surat datang kemudian.']);

        $this->assertSame('Andi hadir pembatalan_skorsing', $this->kelas('2026-12-07')[0]);
        $this->assertSame('sakit koreksi', $this->gerbang($this->andi, '2026-12-07'));
    }

    public function test_batal_satu_skorsing_berdampingan_tidak_memulihkan_hari_milik_yang_lain(): void
    {
        $this->siapkanKelasTertutup(duaSenin: true);
        $dihapusAwal = count($this->dihapus);
        $a = $this->catat($this->citra, '2026-12-07', '2026-12-10');
        $this->catat($this->citra, '2026-12-11', '2026-12-14');
        $this->assertSame(['Citra skorsing skorsing'], [$this->kelas('2026-12-07')[2]]);
        $this->assertSame(['Citra skorsing skorsing'], [$this->kelas('2026-12-14')[2]]);
        $this->assertSame([], $this->alpaCitra());
        $this->assertGreaterThan($dihapusAwal, count($this->dihapus));

        app(SkorsingService::class)->batal($this->bk, $a, 'Salah catat');

        $this->assertSame(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'], $this->alpaCitra());
        $this->assertSame('Citra alpa pembatalan_skorsing', $this->kelas('2026-12-07')[2]);
        $this->assertSame('Citra skorsing skorsing', $this->kelas('2026-12-14')[2]);
    }

    public function test_batal_lalu_catat_ulang_lebih_pendek_mengembalikan_hari_yang_tidak_lagi_diskors(): void
    {
        $this->siapkanKelasTertutup(duaSenin: true);
        $panjang = $this->catat($this->citra, '2026-12-07', '2026-12-14');
        $this->assertSame([], $this->alpaCitra());

        app(SkorsingService::class)->batal($this->bk, $panjang, 'Terlalu panjang');
        $this->assertSame(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-14'], $this->alpaCitra());

        $this->catat($this->citra, '2026-12-07', '2026-12-10');

        $this->assertSame(['2026-12-11', '2026-12-14'], $this->alpaCitra());
        $this->assertSame('Citra skorsing skorsing', $this->kelas('2026-12-07')[2]);
        $this->assertSame('Citra alpa pembatalan_skorsing', $this->kelas('2026-12-14')[2]);
    }

    /**
     * Tanggal-tanggal alpa otomatis gerbang Citra, urut.
     *
     * @return list<string>
     */
    private function alpaCitra(): array
    {
        return PresensiHarian::query()
            ->where('siswa_id', $this->citra->id)
            ->where('status', StatusPresensi::Alpa->value)
            ->orderBy('tanggal')
            ->get()
            ->map(fn (PresensiHarian $baris): string => $baris->tanggal->toDateString())
            ->all();
    }

    /**
     * Jurnal jam ke-1 Senin 7 Desember (dan Senin 14 Desember kalau
     * $duaSenin) sudah diisi Hafida lalu ditutup, bersama gerbangnya, pada
     * 9 atau 15 Desember. Andi hadir (guru), Budi tidak hadir (gerbang
     * hadir, jadi bolos), Citra tidak hadir tanpa catatan gerbang (alpa),
     * Fira tidak hadir tetapi sakit di gerbang.
     */
    private function siapkanKelasTertutup(bool $duaSenin = false): void
    {
        PresensiHarian::query()->where('siswa_id', $this->citra->id)->delete();
        $this->isi(['andi' => 'hadir', 'budi' => 'tidak_hadir', 'citra' => 'tidak_hadir', 'fira' => 'tidak_hadir']);

        if ($duaSenin) {
            $this->travelTo(CarbonImmutable::parse('2026-12-14 07:10:00', 'Asia/Jakarta'));
            $this->isi(['andi' => 'hadir', 'budi' => 'tidak_hadir', 'citra' => 'tidak_hadir', 'fira' => 'tidak_hadir']);
        }

        $this->tutupHari($duaSenin ? '2026-12-15 08:00:00' : '2026-12-09 08:00:00');
        $this->dihapus = [];
        $this->tercatat = [];
        $this->kelasBerubah = [];
    }

    private function tutupHari(string $waktu = '2026-12-09 08:00:00'): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
        app(PenutupanPresensiService::class)->jalankan();
        app(PenutupanJurnalService::class)->jalankan();
    }

    private function catat(Siswa $siswa, string $mulai, string $selesai): SkorsingSiswa
    {
        return app(SkorsingService::class)->catat($this->bk, ['siswa_id' => $siswa->id, 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);
    }

    /**
     * Status dan sumber catatan gerbang siswa pada tanggal itu, atau null.
     */
    private function gerbang(Siswa $siswa, string $tanggal): ?string
    {
        $catatan = PresensiHarian::query()->where('siswa_id', $siswa->id)->where('tanggal', $tanggal)->first();

        return $catatan === null ? null : $catatan->status->value.' '.$catatan->sumber->value;
    }

    /**
     * Jumlah alpa penutupan gerbang siswa per tanggal.
     *
     * @return array<string, int>
     */
    private function jumlahAlpa(): array
    {
        return PenutupanPresensi::query()->where('kelompok', 'siswa')->where('hari_sekolah', true)->orderBy('tanggal')->get()
            ->mapWithKeys(fn (PenutupanPresensi $hari): array => [$hari->tanggal->toDateString() => $hari->jumlah_alpa])
            ->all();
    }

    /**
     * "Nama status asal" setiap kehadiran jurnal jam ke-1 pada tanggal itu, urut nama.
     *
     * @return list<string>
     */
    private function kelas(string $tanggal): array
    {
        return KehadiranKelas::query()->with('siswa.user')
            ->whereIn('pertemuan_kelas_id', PertemuanKelas::query()->where('tanggal', $tanggal)->where('jam_mulai_ke', 1)->select('id'))
            ->get()
            ->map(fn (KehadiranKelas $baris): string => $baris->siswa->user->name.' '.$baris->status->value.' '.($baris->asal_status->value ?? '-'))
            ->sort()->values()->all();
    }

    /**
     * Hafida mengisi jurnal jam ke-1 hari ini.
     *
     * @param  array<string, string>  $kehadiran  nama kecil => status
     */
    private function isi(array $kehadiran): PertemuanKelas
    {
        $siswa = ['andi' => $this->andi, 'budi' => $this->budi, 'citra' => $this->citra, 'fira' => $this->fira];
        $blok = $this->blokContoh($this->hafida, 1);
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return app(JurnalMengajarService::class)->isi($this->hafida->user, [
            'tanggal' => $blok->tanggal,
            'blok' => $blok->kunci(),
            'versi' => $blok->jurnal?->updated_at?->format('Y-m-d H:i:s'),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => collect($kehadiran)->mapWithKeys(fn (string $status, string $nama): array => [$siswa[$nama]->id => $status])->all(),
        ], UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean()));
    }
}
