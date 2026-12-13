<?php

namespace Tests\Feature\Domains\Kesiswaan;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Events\KehadiranKelasBerubah;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\HariLiburService;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Listeners\HitungUlangPoinOtomatis;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use App\Domains\Kesiswaan\Services\PoinService;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\AturanPoinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Poin otomatis lewat Service presensi sungguhan (bukan memanggil
 * PoinOtomatisService::hitungUlang langsung): penutupan harian, scan,
 * koreksi gerbang, jurnal mengajar, penutupan jurnal, dan hari libur
 * memancarkan event yang didengar HitungUlangPoinOtomatis. Jadwal contoh
 * JadwalMengajarContoh: Senin 7 Desember 2026, presensi dan jurnal mulai
 * berlaku hari itu. Bobot: alpa 5, terlambat 2, bolos 5 per blok.
 */
class PoinOtomatisLintasModulTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $this->seed(AturanPoinSeeder::class);

        foreach (['mulai_berlaku', 'jurnal_mulai_berlaku', 'poin_mulai_berlaku'] as $kolom) {
            $pengaturan = app(PengaturanPresensi::class);
            $pengaturan->{$kolom} = '2026-12-07';
            $pengaturan->save();
        }
    }

    public function test_penutupan_harian_yang_mencatat_alpa_membentuk_poin_alpa(): void
    {
        $this->tutupPresensi('2026-12-07 18:00:00');

        $catatan = $this->aktif($this->andi, PemicuPoin::Alpa);
        $this->assertSame([5, '2026-12-07', $this->xa->id], [$catatan->poin, $catatan->tanggal->toDateString(), $catatan->rombel_id]);
        $this->assertSame(5, $this->ringkasan($this->andi)->total_pelanggaran);
        $this->assertNull($this->aktif($this->dodi, PemicuPoin::Alpa));
    }

    public function test_scan_masuk_terlambat_membentuk_poin_terlambat(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $this->andi->id]);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 07:27:00', 'Asia/Jakarta'));

        $hasil = app(PresensiGerbangService::class)->pindai($perangkat, '0012345678');

        $this->assertTrue($hasil->diterima);
        $catatan = $this->aktif($this->andi, PemicuPoin::Terlambat);
        $this->assertSame([2, $this->xa->id], [$catatan->poin, $catatan->rombel_id]);
        $this->assertSame(2, $this->ringkasan($this->andi)->total_pelanggaran);
    }

    public function test_koreksi_gerbang_alpa_menjadi_hadir_membatalkan_alpa_dan_membentuk_bolos_lewat_kehadiran_kelas(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        $this->isi($this->hafida, 1, [$this->citra->id => 'tidak_hadir']);
        $this->tutupPresensi('2026-12-07 18:00:00');
        $this->assertSame(5, $this->aktif($this->citra, PemicuPoin::Alpa)->poin);
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->assertNull($this->aktif($this->citra, PemicuPoin::Bolos));

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        $alpa = PresensiHarian::query()->where('siswa_id', $this->citra->id)->sole();
        app(PresensiGerbangService::class)->koreksi($this->operator, $alpa, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Lupa scan, ternyata masuk.']);

        $dibatalkan = CatatanPoin::query()->where('siswa_id', $this->citra->id)->where('pemicu', PemicuPoin::Alpa->value)->sole();
        $this->assertSame('koreksi presensi', $dibatalkan->alasan_batal);
        $bolos = $this->aktif($this->citra, PemicuPoin::Bolos);
        $this->assertSame([5, 1, $this->xa->id], [$bolos->poin, $bolos->jumlah_blok, $bolos->rombel_id]);
        $this->assertSame(5, $this->ringkasan($this->citra)->total_pelanggaran);
    }

    public function test_penutupan_jurnal_menetapkan_bolos_lalu_guru_mengubah_jadi_hadir_membatalkannya(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        PresensiHarian::factory()->create(['siswa_id' => $this->eka->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0]);
        $this->isi($this->hafida, 3, [$this->eka->id => 'tidak_hadir']);
        $this->assertNull($this->aktif($this->eka, PemicuPoin::Bolos));

        $this->tutupJurnal('2026-12-08 00:10:00');

        $bolos = $this->aktif($this->eka, PemicuPoin::Bolos);
        $this->assertSame([5, 1, $this->xb->id], [$bolos->poin, $bolos->jumlah_blok, $bolos->rombel_id]);

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        $this->bukaKunciJam(3);
        $this->isi($this->hafida, 3, [$this->eka->id => 'hadir'], '2026-12-07');

        $this->assertNull($this->aktif($this->eka, PemicuPoin::Bolos));
        $this->assertSame('koreksi presensi', CatatanPoin::query()->where('siswa_id', $this->eka->id)->sole()->alasan_batal);
        $this->assertSame(0, $this->ringkasan($this->eka)->total_pelanggaran);
    }

    public function test_guru_mengisi_jurnal_yang_sudah_ditutup_dengan_siswa_bolos_membentuk_poin_bolos(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        PresensiHarian::factory()->create(['siswa_id' => $this->eka->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '07:00:00', 'menit_terlambat' => 0]);
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->assertNull($this->aktif($this->eka, PemicuPoin::Bolos));

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        $this->bukaKunciJam(3);
        $this->isi($this->hafida, 3, [$this->eka->id => 'tidak_hadir'], '2026-12-07');

        $this->assertSame(5, $this->aktif($this->eka, PemicuPoin::Bolos)->poin);
    }

    public function test_hari_tertutup_yang_dijadikan_libur_menghapus_alpa_dan_menurunkan_total_dan_tahap(): void
    {
        AturanPoin::query()->where('kode', 'I.A.1')->update(['poin' => 22]);
        $aturan = AturanPoin::query()->where('kode', 'I.A.1')->sole();
        app(PoinService::class)->catatPelanggaran(User::factory()->create(), $this->andi, $aturan, '2026-12-02', null);
        $this->tutupPresensi('2026-12-07 18:00:00');
        $this->assertSame([27, TahapPoin::Tahap25], [$this->ringkasan($this->andi)->total_pelanggaran, $this->ringkasan($this->andi)->tahap]);
        $this->assertSame(StatusTindakLanjut::Menunggu, TindakLanjutPoin::query()->sole()->status);

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        $this->actingAs($this->operator);
        app(HariLiburService::class)->tambah(['nama' => 'Libur Mendadak', 'tanggal_mulai' => '2026-12-07', 'kelompok' => 'siswa']);

        $this->assertNull($this->aktif($this->andi, PemicuPoin::Alpa));
        $this->assertSame([22, null], [$this->ringkasan($this->andi)->total_pelanggaran, $this->ringkasan($this->andi)->tahap]);
        $this->assertSame(StatusTindakLanjut::Gugur, TindakLanjutPoin::query()->sole()->status);
    }

    public function test_transaksi_presensi_yang_dibatalkan_tidak_meninggalkan_poin(): void
    {
        $petugas = $this->petugasPresensi();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));

        try {
            DB::transaction(function () use ($petugas): void {
                app(PresensiGerbangService::class)->catatManual($petugas, ['kelompok' => 'siswa', 'orang_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'status' => 'hadir', 'jam_masuk' => '07:27', 'keterangan' => null]);
                $this->assertSame(1, PresensiHarian::query()->where('siswa_id', $this->andi->id)->count());

                throw new RuntimeException('batal');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, PresensiHarian::query()->where('siswa_id', $this->andi->id)->count());
        $this->assertSame(0, CatatanPoin::query()->count());
        $this->assertSame(0, RingkasanPoin::query()->count());
    }

    public function test_pendengar_yang_gagal_tidak_menggagalkan_presensi_dilaporkan_dan_melanjutkan_siswa_berikutnya(): void
    {
        Exceptions::fake();
        Log::spy();
        $hitungan = $this->ganti(gagalUntuk: $this->andi->id);
        $petugas = $this->petugasPresensi();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));

        $rekap = app(PresensiGerbangService::class)->catatManual($petugas, ['kelompok' => 'siswa', 'orang_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'status' => 'hadir', 'jam_masuk' => '07:27', 'keterangan' => null]);
        KehadiranKelasBerubah::dispatch('2026-12-07', [$this->andi->id, $this->budi->id]);

        $this->assertTrue($rekap->exists);
        $this->assertSame(1, PresensiHarian::query()->where('siswa_id', $this->andi->id)->count());
        $this->assertSame([[$this->andi->id, '2026-12-07'], [$this->andi->id, '2026-12-07'], [$this->budi->id, '2026-12-07']], $hitungan->panggilan);
        Exceptions::assertReported(RuntimeException::class);
        Exceptions::assertReportedCount(2);
        Log::shouldHaveReceived('error')
            ->with('Poin otomatis gagal dihitung ulang.', ['siswa_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'exception' => RuntimeException::class])
            ->twice();
        Log::shouldNotHaveReceived('error', ['Poin otomatis gagal dihitung ulang.', ['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-07', 'exception' => RuntimeException::class]]);
    }

    public function test_galat_membaca_siswa_dan_tanggal_dicatat_dengan_id_presensi_dan_kelas_galat(): void
    {
        Exceptions::fake();
        Log::spy();
        $gerbang = Mockery::mock(PresensiGerbang::class);
        $gerbang->shouldReceive('siswaDanTanggal')->once()->with(77)->andThrow(new RuntimeException('rahasia: nama siswa'));
        $pendengar = new HitungUlangPoinOtomatis(app(PoinOtomatisService::class), $gerbang, app(WaktuSekolah::class));

        $pendengar->saatPresensiTercatat(new PresensiTercatat(77, JenisKejadianPresensi::Manual));

        Log::shouldHaveReceived('error')
            ->with('Poin otomatis gagal dihitung ulang.', ['presensi_harian_id' => 77, 'exception' => RuntimeException::class])
            ->once();
        Exceptions::assertReportedCount(1);
    }

    public function test_presensi_ptk_tidak_memanggil_hitung_ulang(): void
    {
        $hitungan = $this->ganti();
        $petugas = $this->petugasPresensi();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));

        app(PresensiGerbangService::class)->catatManual($petugas, ['kelompok' => KelompokPresensi::Ptk->value, 'orang_id' => $this->hafida->id, 'tanggal' => '2026-12-07', 'status' => 'hadir', 'jam_masuk' => '07:00', 'keterangan' => null]);

        $this->assertSame(1, PresensiHarian::query()->whereNotNull('ptk_id')->count());
        $this->assertSame([], $hitungan->panggilan);

        app(PresensiGerbangService::class)->catatManual($petugas, ['kelompok' => 'siswa', 'orang_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'status' => 'hadir', 'jam_masuk' => '07:00', 'keterangan' => null]);

        $this->assertSame([[$this->andi->id, '2026-12-07']], $hitungan->panggilan);
    }

    public function test_skorsing_mundur_membatalkan_poin_alpa_dengan_alasan_hari_skorsing_dan_batal_mengembalikannya(): void
    {
        $this->tutupPresensi('2026-12-07 18:00:00');
        $this->assertSame(5, $this->aktif($this->andi, PemicuPoin::Alpa)->poin);
        $this->assertSame(5, $this->ringkasan($this->andi)->total_pelanggaran);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));

        $skorsing = $this->catatSkorsing($this->andi, '2026-12-07', '2026-12-07');

        $this->assertNull($this->aktif($this->andi, PemicuPoin::Alpa));
        $this->assertSame('hari skorsing', CatatanPoin::query()->where('siswa_id', $this->andi->id)->sole()->alasan_batal);
        $this->assertSame(0, $this->ringkasan($this->andi)->total_pelanggaran);

        app(SkorsingService::class)->batal($this->bk(), $skorsing, 'Salah catat');

        $this->assertSame(5, $this->aktif($this->andi, PemicuPoin::Alpa)->poin);
        $this->assertSame(5, $this->ringkasan($this->andi)->total_pelanggaran);
    }

    public function test_tap_kios_hadir_di_hari_skorsing_lalu_batal_tidak_menghasilkan_poin_bolos(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $this->andi->id]);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:50:00', 'Asia/Jakarta'));
        $skorsing = $this->catatSkorsing($this->andi, '2026-12-07', '2026-12-07');
        $this->assertTrue(app(PresensiGerbangService::class)->pindai($perangkat, '0012345678')->diterima);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        $this->isi($this->hafida, 1, [$this->andi->id => 'tidak_hadir', $this->budi->id => 'hadir', $this->citra->id => 'hadir']);
        $this->tutupPresensi('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->assertSame(['skorsing'], $this->statusKelas($this->andi));
        $this->assertSame(0, CatatanPoin::query()->where('siswa_id', $this->andi->id)->count());
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));

        app(SkorsingService::class)->batal($this->bk(), $skorsing, 'Salah catat');

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $this->assertNull($this->aktif($this->andi, PemicuPoin::Bolos));
        $this->assertSame(0, CatatanPoin::query()->where('siswa_id', $this->andi->id)->count());
    }

    public function test_batal_lalu_catat_ulang_lebih_pendek_mengembalikan_poin_hari_yang_tidak_lagi_diskors(): void
    {
        $this->tutupPresensi('2026-12-12 08:00:00');
        $this->assertSame(25, $this->ringkasan($this->andi)->total_pelanggaran);
        $panjang = $this->catatSkorsing($this->andi, '2026-12-07', '2026-12-11');
        $this->assertSame([], $this->tanggalPoinAlpa($this->andi));
        $this->assertSame(0, $this->ringkasan($this->andi)->total_pelanggaran);
        $this->assertSame(['hari skorsing'], CatatanPoin::query()->where('siswa_id', $this->andi->id)->pluck('alasan_batal')->unique()->values()->all());

        app(SkorsingService::class)->batal($this->bk(), $panjang, 'Terlalu panjang');
        $this->assertSame(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'], $this->tanggalPoinAlpa($this->andi));

        $this->catatSkorsing($this->andi, '2026-12-07', '2026-12-09');

        $this->assertSame(['2026-12-10', '2026-12-11'], $this->tanggalPoinAlpa($this->andi));
        $this->assertSame(10, $this->ringkasan($this->andi)->total_pelanggaran);
    }

    public function test_skorsing_untuk_tanggal_depan_lalu_hari_itu_tiba_dan_perintah_harian_tidak_menghasilkan_poin(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $this->andi->id]);
        $this->catatSkorsing($this->andi, '2026-12-14', '2026-12-14');
        $this->travelTo(CarbonImmutable::parse('2026-12-14 07:27:00', 'Asia/Jakarta'));
        $this->assertTrue(app(PresensiGerbangService::class)->pindai($perangkat, '0012345678')->diterima);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:20:00', 'Asia/Jakarta'));
        $this->isi($this->hafida, 1, [$this->andi->id => 'tidak_hadir', $this->budi->id => 'hadir', $this->citra->id => 'hadir'], '2026-12-14');
        $this->tutupPresensi('2026-12-14 18:00:00');
        $this->tutupJurnal('2026-12-15 00:10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 01:30:00', 'Asia/Jakarta'));

        $this->artisan('simas:hitung-ulang-poin', ['--dari' => '2026-12-14', '--sampai' => '2026-12-14'])->assertSuccessful();

        $this->assertSame(0, CatatanPoin::query()->where('siswa_id', $this->andi->id)->whereDate('tanggal', '2026-12-14')->whereNull('dibatalkan_pada')->count());
        $this->assertSame(['skorsing'], $this->statusKelas($this->andi));
        $this->assertSame(1, CatatanPoin::query()->where('siswa_id', $this->budi->id)->whereDate('tanggal', '2026-12-14')->whereNull('dibatalkan_pada')->count());
    }

    private function bk(): User
    {
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => LayananMapel::Bk->value]);

        return $this->sari->user;
    }

    private function catatSkorsing(Siswa $siswa, string $mulai, string $selesai): SkorsingSiswa
    {
        return app(SkorsingService::class)->catat($this->bk(), ['siswa_id' => $siswa->id, 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);
    }

    /**
     * Status kehadiran kelas siswa di semua pertemuan, urut tanggal.
     *
     * @return list<string>
     */
    private function statusKelas(Siswa $siswa): array
    {
        return KehadiranKelas::query()->where('siswa_id', $siswa->id)->orderBy('id')->get()->map(fn (KehadiranKelas $baris): string => $baris->status->value)->all();
    }

    /**
     * Tanggal catatan poin alpa aktif siswa itu, urut.
     *
     * @return list<string>
     */
    private function tanggalPoinAlpa(Siswa $siswa): array
    {
        return CatatanPoin::query()->where('siswa_id', $siswa->id)->where('pemicu', PemicuPoin::Alpa->value)->whereNull('dibatalkan_pada')->orderBy('tanggal')->get()
            ->map(fn (CatatanPoin $catatan): string => $catatan->tanggal->toDateString())->all();
    }

    private function tutupPresensi(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
        app(PenutupanPresensiService::class)->jalankan();
    }

    private function tutupJurnal(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
        app(PenutupanJurnalService::class)->jalankan();
    }

    private function aktif(Siswa $siswa, PemicuPoin $pemicu): ?CatatanPoin
    {
        return CatatanPoin::query()->where('siswa_id', $siswa->id)->where('pemicu', $pemicu->value)->whereNull('dibatalkan_pada')->first();
    }

    private function ringkasan(Siswa $siswa): RingkasanPoin
    {
        return RingkasanPoin::query()->where('siswa_id', $siswa->id)->sole();
    }

    private function petugasPresensi(): User
    {
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        return $petugas;
    }

    private function bukaKunciJam(int $jamKe): void
    {
        app(JurnalMengajarService::class)->bukaKunci($this->operator, PertemuanKelas::query()->where('jam_mulai_ke', $jamKe)->sole(), ['alasan' => 'Guru lupa mengisi']);
    }

    /**
     * Guru mengisi jurnal blok jam ke-$jamKe pada $tanggal, terlaksana.
     *
     * @param  array<int, string>  $kehadiran
     */
    private function isi(Ptk $guru, int $jamKe, array $kehadiran, string $tanggal = '2026-12-07'): PertemuanKelas
    {
        $blok = $this->blokPada($guru, $jamKe, $tanggal);

        return app(JurnalMengajarService::class)->isi($guru->user, [
            'tanggal' => $tanggal,
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => $kehadiran,
        ], $this->fotoContoh());
    }

    private function blokPada(Ptk $guru, int $jamKe, string $tanggal): BlokPertemuan
    {
        foreach (app(PertemuanGuru::class)->pada($guru, $tanggal)->blok as $blok) {
            if ($blok->jamMulaiKe === $jamKe) {
                return $blok;
            }
        }

        $this->fail("Tidak ada blok jam ke-{$jamKe} pada {$tanggal}.");
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }

    /**
     * Mengganti PoinOtomatisService di container dengan pencatat panggilan
     * hitungUlang; melempar RuntimeException untuk siswa $gagalUntuk.
     */
    private function ganti(?int $gagalUntuk = null): object
    {
        $pengganti = new class($gagalUntuk) extends PoinOtomatisService
        {
            /**
             * @var list<array{int, string}>
             */
            public array $panggilan = [];

            public function __construct(private ?int $gagalUntuk) {}

            public function hitungUlang(int $siswaId, string $tanggal, ?string $mulaiBerlaku = null): int
            {
                $this->panggilan[] = [$siswaId, $tanggal];

                if ($siswaId === $this->gagalUntuk) {
                    throw new RuntimeException('gagal hitung ulang');
                }

                return 0;
            }
        };
        $this->app->instance(PoinOtomatisService::class, $pengganti);

        return $pengganti;
    }
}
