<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PenutupanJurnal;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\SkorsingPresensi;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Skorsing (SkorsingService::catat) yang berpapasan dengan penutupan gerbang,
 * penutupan jurnal, dan guru yang menyimpan jurnal, di dua sesi database
 * sungguhan (data di-commit, DatabaseTerkomit). Sesi pertama berhenti di
 * tengah transaksinya dan sesi kedua dijalankan di titik itu: sesi kedua
 * harus menunggu kunci (lock wait timeout, bukan deadlock) tanpa menyentuh
 * skorsing_siswa lebih dulu, lalu, sesudah sesi pertama commit, mengulang dan
 * melihat hasil sesi pertama. Setiap skenario dicoba untuk kedua urutan.
 *
 * Keterbatasan: satu proses PHP tidak bisa membuktikan ketiadaan siklus
 * tunggu secara langsung. Yang dibuktikan adalah urutan kunci (sesi kedua
 * berhenti di kunci penutupan atau semester, sebelum satu pun kunci
 * skorsing_siswa), yang membuat siklus tidak mungkin terbentuk.
 *
 * Jadwal contoh JadwalMengajarContoh, Senin 7 Desember 2026. BK adalah Sari;
 * Andi yang diskors. Penutupan gerbang dan jurnal berlaku sejak 7 Desember.
 */
class SkorsingBersamaanTest extends TestCase
{
    use DatabaseTerkomit {
        tearDown as tearDownTerkomit;
    }
    use JadwalMengajarContoh;

    private ?Jenjang $jenjangSemula;

    private string $koneksiUtama;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->koneksiUtama = DB::getDefaultConnection();
        $this->jenjangSemula = app(PengaturanSekolah::class)->jenjang;
        $this->siapkanJadwalMengajar();
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => LayananMapel::Bk->value]);
        $this->koneksiKedua();
    }

    /**
     * Tabel settings tidak dikosongkan di antara test (DatabaseTerkomit),
     * jadi pengaturannya dikembalikan.
     */
    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->koneksiUtama);
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = null;
        $pengaturan->jurnal_mulai_berlaku = null;
        $pengaturan->save();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->jenjang = $this->jenjangSemula;
        $sekolah->save();
        $catatan = app(CatatanKesehatan::class);
        $catatan->penutupan_jurnal_terakhir = null;
        $catatan->save();
        $this->app->forgetInstance(CatatanKesehatan::class);

        $this->tearDownTerkomit();
    }

    /**
     * Penutupan gerbang lebih dulu: skorsing di sesi lain menunggu baris
     * penutupan sebelum menyentuh skorsing_siswa. Sesudah penutupan commit
     * (Andi dibuatkan alpa), mengulang skorsing menghapus alpa itu.
     */
    public function test_catat_skorsing_menunggu_penutupan_gerbang_lalu_menghapus_alpa_yang_baru_dibuat(): void
    {
        $this->siapkanGerbang();
        $kueri = $this->rekamKueri();
        $galat = null;
        $this->pasangPengaitBacaSkorsing(function () use (&$galat): void {
            $galat = $this->tangkapGalat(fn () => $this->sebagaiSesiKedua(fn () => $this->catatAndi('2026-12-07', '2026-12-07')));
        });

        $hasil = array_values(array_filter(app(PenutupanPresensiService::class)->jalankan(), fn (array $hari): bool => $hari['kelompok'] === 'siswa'));

        $this->assertSame(4, $hasil[0]['alpa']);
        $this->assertTimeoutTanpaDeadlock($galat);
        $this->assertSame([], $this->kueriSkorsing($kueri()));
        $this->assertSame(0, SkorsingSiswa::query()->count());
        $this->assertSame('alpa', $this->gerbangAndi('2026-12-07'));

        $this->sebagaiSesiKedua(fn () => $this->catatAndi('2026-12-07', '2026-12-07'));

        $this->assertNull($this->gerbangAndi('2026-12-07'));
        $this->assertSame(3, PenutupanPresensi::query()->where('kelompok', 'siswa')->where('tanggal', '2026-12-07')->sole()->jumlah_alpa);
    }

    /**
     * Skorsing lebih dulu: penutupan gerbang di sesi lain menunggu (tidak
     * menutup hari itu) lalu, sesudah skorsing commit, membaca skorsingnya
     * dan tidak membuat alpa untuk Andi.
     */
    public function test_penutupan_gerbang_menunggu_skorsing_lalu_tidak_membuat_alpa_untuk_yang_diskors(): void
    {
        $this->siapkanGerbang();
        $galat = null;
        $this->sekaliSaja(SkorsingSiswa::class, function () use (&$galat): void {
            $galat = $this->tangkapGalat(fn () => $this->sebagaiSesiKedua(fn () => app(PenutupanPresensiService::class)->jalankan()));
        });

        $this->catatAndi('2026-12-07', '2026-12-07');

        $this->assertTimeoutTanpaDeadlock($galat);
        $this->assertSame(0, PenutupanPresensi::query()->where('kelompok', 'siswa')->count());

        $hasil = $this->sebagaiSesiKedua(fn () => app(PenutupanPresensiService::class)->jalankan());

        $siswa = array_values(array_filter($hasil, fn (array $hari): bool => $hari['kelompok'] === 'siswa'));
        $this->assertNull($this->gerbangAndi('2026-12-07'));
        $this->assertSame('alpa', $this->gerbangSiswa($this->citra, '2026-12-07'));
        $this->assertSame(3, $siswa[0]['alpa']);
    }

    /**
     * Penutupan jurnal lebih dulu (Andi tidak hadir, belum diskors): skorsing
     * di sesi lain menunggu baris penutupan; sesudah commit, mengulangnya
     * mengubah baris Andi, yang tadinya alpa atau bolos, menjadi skorsing.
     */
    public function test_catat_skorsing_menunggu_penutupan_jurnal_lalu_menjadikan_baris_alpa_skorsing(): void
    {
        $this->siapkanJurnalTertutup();
        $kueri = $this->rekamKueri();
        $galat = null;
        $this->pasangPengaitBacaSkorsing(function () use (&$galat): void {
            $galat = $this->tangkapGalat(fn () => $this->sebagaiSesiKedua(fn () => $this->catatAndi('2026-12-07', '2026-12-07')));
        });

        app(PenutupanJurnalService::class)->jalankan();

        $this->assertTimeoutTanpaDeadlock($galat);
        $this->assertSame([], $this->kueriSkorsing($kueri()));
        $this->assertSame(0, SkorsingSiswa::query()->count());
        $this->assertSame(['Andi alpa penutupan'], array_slice($this->kelas(), 0, 1));

        $this->sebagaiSesiKedua(fn () => $this->catatAndi('2026-12-07', '2026-12-07'));

        $this->assertSame(['Andi skorsing skorsing', 'Budi alpa penutupan'], $this->kelas());
    }

    /**
     * Skorsing lebih dulu: penutupan jurnal di sesi lain menunggu (tidak
     * menutup tanggal itu) lalu, sesudah skorsing commit, menetapkan Andi
     * sebagai skorsing, bukan alpa atau bolos.
     */
    public function test_penutupan_jurnal_menunggu_skorsing_lalu_menetapkan_skorsing_bukan_alpa(): void
    {
        $this->siapkanJurnalTertutup();
        $this->sekaliSaja(SkorsingSiswa::class, function (): void {
            $hasil = $this->sebagaiSesiKedua(fn () => app(PenutupanJurnalService::class)->jalankan());
            $this->assertSame([], $hasil);
            $this->assertSame(0, PenutupanJurnal::query()->count());
        });

        $this->catatAndi('2026-12-07', '2026-12-07');

        $this->assertSame(0, PenutupanJurnal::query()->count());

        $hasil = $this->sebagaiSesiKedua(fn () => app(PenutupanJurnalService::class)->jalankan());

        $this->assertSame([1], array_column($hasil, 'alpa'));
        $this->assertSame(['Andi skorsing skorsing', 'Budi alpa penutupan'], $this->kelas());
    }

    /**
     * Guru menyimpan jurnal hari ini lebih dulu (sesudah membaca skorsing,
     * sebelum menulis kehadiran): skorsing hari ini di sesi lain menunggu
     * kunci semester, bukan deadlock. Sesudah jurnal commit, mengulang
     * skorsing mengubah baris Andi menjadi skorsing.
     */
    public function test_catat_skorsing_hari_ini_menunggu_guru_yang_menyimpan_jurnal(): void
    {
        $kueri = $this->rekamKueri();
        $galat = null;
        $this->pasangPengaitBacaSkorsing(function () use (&$galat): void {
            $galat = $this->tangkapGalat(fn () => $this->sebagaiSesiKedua(fn () => $this->catatAndi('2026-12-07', '2026-12-07')));
        });

        $this->isi();

        $this->assertTimeoutTanpaDeadlock($galat);
        $this->assertSame([], $this->kueriSkorsing($kueri()));
        $this->assertSame(0, SkorsingSiswa::query()->count());
        $this->assertSame(['Andi hadir guru', 'Budi tidak_hadir guru'], $this->kelas());

        $this->sebagaiSesiKedua(fn () => $this->catatAndi('2026-12-07', '2026-12-07'));

        $this->assertSame(['Andi skorsing skorsing', 'Budi tidak_hadir guru'], $this->kelas());
    }

    /**
     * Skorsing hari ini lebih dulu: guru yang menyimpan jurnal di sesi lain
     * menunggu kunci semester (langkah pertama menulis jurnal), bukan
     * deadlock. Sesudah skorsing commit, jurnal tersimpan dengan Andi
     * berstatus skorsing walau guru mengirim hadir.
     */
    public function test_guru_menyimpan_jurnal_menunggu_skorsing_hari_ini_lalu_andi_berstatus_skorsing(): void
    {
        $galat = null;
        $this->sekaliSaja(SkorsingSiswa::class, function () use (&$galat): void {
            $galat = $this->tangkapGalat(fn () => $this->sebagaiSesiKedua(fn () => $this->isi()));
        });

        $this->catatAndi('2026-12-07', '2026-12-07');

        $this->assertTimeoutTanpaDeadlock($galat);
        $this->assertSame(0, PertemuanKelas::query()->count());

        $this->sebagaiSesiKedua(fn () => $this->isi());

        $this->assertSame(['Andi skorsing skorsing', 'Budi tidak_hadir guru'], $this->kelas());
    }

    private function siapkanGerbang(): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-07';
        $pengaturan->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'Asia/Jakarta'));
    }

    /**
     * Jurnal jam ke-1 Senin 7 Desember sudah diisi (Andi dan Budi tidak
     * hadir, tanpa catatan gerbang, jadi alpa kalau ditutup), lalu waktunya
     * 8 Desember 00.10.
     */
    private function siapkanJurnalTertutup(): void
    {
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->jurnal_mulai_berlaku = '2026-12-07';
        $pengaturan->save();
        $this->isi(['andi' => 'tidak_hadir', 'budi' => 'tidak_hadir']);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:10:00', 'Asia/Jakarta'));
    }

    /**
     * Pengait yang berjalan sekali, tepat sesudah penulis presensi (sesi
     * pertama) membaca skorsing dengan kunci bersama.
     *
     * @param  Closure(): void  $aksi
     */
    private function pasangPengaitBacaSkorsing(Closure $aksi): void
    {
        $jalan = false;
        $setelahBaca = function () use (&$jalan, $aksi): void {
            if ($jalan) {
                return;
            }

            $jalan = true;
            $aksi();
        };

        $this->app->extend(SkorsingPresensi::class, fn (SkorsingPresensi $asli): SkorsingPresensi => new class($asli, $setelahBaca) implements SkorsingPresensi
        {
            public function __construct(private SkorsingPresensi $asli, private Closure $setelahBaca) {}

            public function diskorsPada(int $siswaId, string $tanggal): bool
            {
                $hasil = $this->asli->diskorsPada($siswaId, $tanggal);
                ($this->setelahBaca)();

                return $hasil;
            }

            public function siswaDiskorsPada(string $tanggal, ?array $siswaId = null): array
            {
                $hasil = $this->asli->siswaDiskorsPada($tanggal, $siswaId);
                ($this->setelahBaca)();

                return $hasil;
            }

            public function rentang(?array $siswaId, string $dari, string $sampai): array
            {
                return $this->asli->rentang($siswaId, $dari, $sampai);
            }
        });
    }

    /**
     * Menjalankan $aksi sekali, tepat sesudah baris model $model dibuat.
     *
     * @param  class-string<SkorsingSiswa>  $model
     * @param  Closure(): void  $aksi
     */
    private function sekaliSaja(string $model, Closure $aksi): void
    {
        $sudah = false;
        $model::created(function () use (&$sudah, $aksi): void {
            if ($sudah) {
                return;
            }

            $sudah = true;
            $aksi();
        });
    }

    private function catatAndi(string $mulai, string $selesai): SkorsingSiswa
    {
        return app(SkorsingService::class)->catat($this->sari->user, ['siswa_id' => $this->andi->id, 'tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai]);
    }

    /**
     * Hafida mengisi jurnal jam ke-1 hari ini; Andi dikirim hadir kecuali
     * ditentukan lain, Budi tidak hadir.
     *
     * @param  array<string, string>  $kehadiran
     */
    private function isi(array $kehadiran = ['andi' => 'hadir', 'budi' => 'tidak_hadir']): PertemuanKelas
    {
        $siswa = ['andi' => $this->andi, 'budi' => $this->budi, 'citra' => $this->citra];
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

    /**
     * "Nama status asal" kehadiran jurnal jam ke-1 (Andi dan Budi), urut nama.
     *
     * @return list<string>
     */
    private function kelas(): array
    {
        return KehadiranKelas::query()->with('siswa.user')
            ->whereIn('siswa_id', [$this->andi->id, $this->budi->id])
            ->get()
            ->map(fn (KehadiranKelas $baris): string => $baris->siswa->user->name.' '.$baris->status->value.' '.($baris->asal_status->value ?? '-'))
            ->sort()->values()->all();
    }

    private function gerbangAndi(string $tanggal): ?string
    {
        return $this->gerbangSiswa($this->andi, $tanggal);
    }

    private function gerbangSiswa(Siswa $siswa, string $tanggal): ?string
    {
        return PresensiHarian::query()->where('siswa_id', $siswa->id)->where('tanggal', $tanggal)->first()?->status->value;
    }

    private function tangkapGalat(Closure $kerja): ?QueryException
    {
        try {
            $kerja();
        } catch (QueryException $galat) {
            return $galat;
        }

        return null;
    }

    private function assertTimeoutTanpaDeadlock(?QueryException $galat): void
    {
        $this->assertNotNull($galat, 'Sesi kedua seharusnya menunggu kunci sesi pertama.');
        $this->assertStringContainsString('Lock wait timeout exceeded', $galat->getMessage());
        $this->assertStringNotContainsString('Deadlock', $galat->getMessage());
    }

    /**
     * Menjalankan $kerja dengan koneksi kedua sebagai koneksi bawaan, jadi
     * model dan DB::transaction memakai sesi database yang lain.
     */
    private function sebagaiSesiKedua(callable $kerja): mixed
    {
        $semula = DB::getDefaultConnection();
        DB::setDefaultConnection(self::KONEKSI_KEDUA);

        try {
            return $kerja();
        } finally {
            DB::setDefaultConnection($semula);
        }
    }

    /**
     * Merekam SQL yang berhasil dijalankan koneksi kedua; hasilnya diambil
     * dengan memanggil fungsi yang dikembalikan.
     *
     * @return callable(): list<string>
     */
    private function rekamKueri(): callable
    {
        $kueri = [];
        DB::listen(function (QueryExecuted $query) use (&$kueri): void {
            if ($query->connectionName === self::KONEKSI_KEDUA) {
                $kueri[] = $query->sql;
            }
        });

        return function () use (&$kueri): array {
            return $kueri;
        };
    }

    /**
     * Kueri sesi kedua yang menyentuh skorsing_siswa.
     *
     * @param  list<string>  $kueri
     * @return list<string>
     */
    private function kueriSkorsing(array $kueri): array
    {
        return array_values(array_filter($kueri, fn (string $sql): bool => str_contains($sql, 'skorsing_siswa')));
    }
}
