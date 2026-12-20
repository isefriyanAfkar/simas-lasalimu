<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Enums\JenisSemester;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\PeminjamanService;
use App\Domains\Perpustakaan\Services\StokBuku;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * P-3 sampai P-10 dan P-12 (pinjam perorangan siswa dan PTK), P-5
 * (buku aktif), P-6 (satu judul per peminjam), P-7 (stok hanya peringatan),
 * P-8 (jatuh tempo siswa paling jauh sesuai batas), dan P-12 (jatuh tempo
 * PTK paling jauh akhir semester Genap tahun ajaran aktif). Hari ini dibekukan
 * pada 21 Desember 2026, di semester Ganjil tahun ajaran 2026/2027.
 */
class PeminjamanServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    private Rombel $rombel;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');

        $this->tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $this->tahunAjaran);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        $this->petugas = $this->jadikanPetugas();
    }

    public function test_petugas_mencatat_pinjaman_siswa_dengan_rombel_dan_jatuh_tempo_bawaan(): void
    {
        $siswa = $this->siswaDiRombel();
        $buku = Buku::factory()->total(10)->create();

        $hasil = $this->service()->pinjamSiswa($this->petugas, $siswa, $buku);

        $pinjaman = $hasil->pinjaman->refresh();
        $this->assertNull($hasil->peringatan);
        $this->assertSame(JenisPinjaman::SiswaPerorangan, $pinjaman->jenis);
        $this->assertSame($siswa->getKey(), $pinjaman->siswa_id);
        $this->assertNull($pinjaman->ptk_id);
        $this->assertSame($this->rombel->getKey(), $pinjaman->rombel_id);
        $this->assertSame($this->tahunAjaran->getKey(), $pinjaman->tahun_ajaran_id);
        $this->assertSame('2026-12-21', $pinjaman->tanggal_pinjam->toDateString());
        $this->assertSame('2026-12-28', $pinjaman->jatuh_tempo->toDateString());
        $this->assertSame(StatusPinjaman::Dipinjam, $pinjaman->status);
        $this->assertSame($this->petugas->getKey(), $pinjaman->dicatat_oleh);
        $this->assertSame(9, app(StokBuku::class)->tersedia($buku));
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::PinjamanDicatat->value)->count());
    }

    public function test_jatuh_tempo_boleh_diperpendek_sampai_hari_yang_sama(): void
    {
        $buku = Buku::factory()->create();

        $satu = $this->service()->pinjamSiswa($this->petugas, $this->siswaDiRombel(), $buku, '2026-12-23');
        $dua = $this->service()->pinjamSiswa($this->petugas, $this->siswaDiRombel(), $buku, '2026-12-21');

        $this->assertSame('2026-12-23', $satu->pinjaman->refresh()->jatuh_tempo->toDateString());
        $this->assertSame('2026-12-21', $dua->pinjaman->refresh()->jatuh_tempo->toDateString());
    }

    public function test_jatuh_tempo_melebihi_batas_atau_sebelum_hari_ini_atau_tidak_sah_ditolak(): void
    {
        $siswa = $this->siswaDiRombel();
        $buku = Buku::factory()->create();

        foreach (['2026-12-29', '2027-01-15', '2026-12-20', 'besok', '2026-13-40'] as $jatuhTempo) {
            $this->assertGalat('jatuh_tempo', fn () => $this->service()->pinjamSiswa($this->petugas, $siswa, $buku, $jatuhTempo), $jatuhTempo);
        }

        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_batas_hari_dibaca_dari_pengaturan_perpustakaan(): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->batas_pinjam_siswa_hari = 3;
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        $siswa = $this->siswaDiRombel();
        $buku = Buku::factory()->create();

        $this->assertGalat('jatuh_tempo', fn () => $this->service()->pinjamSiswa($this->petugas, $siswa, $buku, '2026-12-25'));
        $hasil = $this->service()->pinjamSiswa($this->petugas, $siswa, $buku);

        $this->assertSame('2026-12-24', $hasil->pinjaman->refresh()->jatuh_tempo->toDateString());
    }

    public function test_siswa_yang_tidak_aktif_atau_tanpa_penempatan_atau_akunnya_nonaktif_ditolak(): void
    {
        $buku = Buku::factory()->create();
        $lulus = $this->siswaDiRombel();
        $lulus->update(['status' => StatusSiswa::Lulus]);
        $tanpaPenempatan = Siswa::factory()->create();
        $akunMati = $this->siswaDiRombel();
        $akunMati->user->update(['status_aktif' => false]);
        $dirombelLain = Siswa::factory()->create();
        $dirombelLain->penempatanRombel()->create([
            'rombel_id' => Rombel::factory()->create()->getKey(),
            'tahun_ajaran_id' => Rombel::query()->latest('id')->firstOrFail()->tahun_ajaran_id,
        ]);

        foreach ([$lulus, $tanpaPenempatan, $akunMati, $dirombelLain] as $siswa) {
            $this->assertGalat('peminjam', fn () => $this->service()->pinjamSiswa($this->petugas, $siswa->refresh(), $buku));
        }

        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_buku_nonaktif_ditolak(): void
    {
        $buku = Buku::factory()->nonaktif()->create();

        $this->assertGalat('buku_id', fn () => $this->service()->pinjamSiswa($this->petugas, $this->siswaDiRombel(), $buku));
        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_peminjam_tidak_boleh_memegang_dua_pinjaman_terbuka_untuk_judul_yang_sama(): void
    {
        $siswa = $this->siswaDiRombel();
        $buku = Buku::factory()->create();
        $lain = Buku::factory()->create();

        $pertama = $this->service()->pinjamSiswa($this->petugas, $siswa, $buku)->pinjaman;

        $this->assertGalat('buku_id', fn () => $this->service()->pinjamSiswa($this->petugas, $siswa, $buku));
        $this->service()->pinjamSiswa($this->petugas, $siswa, $lain);
        $this->assertSame(2, Pinjaman::query()->count());

        $pertama->update(['status' => StatusPinjaman::Kembali, 'tanggal_kembali' => '2026-12-21']);
        $this->service()->pinjamSiswa($this->petugas, $siswa, $buku);

        $this->assertSame(3, Pinjaman::query()->count());
    }

    public function test_stok_tidak_cukup_hanya_peringatan_dan_pinjaman_tetap_tercatat(): void
    {
        $buku = Buku::factory()->total(1)->create(['judul' => 'Fisika Dasar']);

        $pertama = $this->service()->pinjamSiswa($this->petugas, $this->siswaDiRombel(), $buku);
        $kedua = $this->service()->pinjamSiswa($this->petugas, $this->siswaDiRombel(), $buku);

        $this->assertNull($pertama->peringatan);
        $this->assertStringContainsString('Fisika Dasar', (string) $kedua->peringatan);
        $this->assertStringContainsString('stok', mb_strtolower((string) $kedua->peringatan));
        $this->assertSame(2, Pinjaman::query()->count());
        $this->assertSame(-1, app(StokBuku::class)->tersedia($buku));
    }

    public function test_petugas_mencatat_pinjaman_ptk_dengan_jatuh_tempo_bawaan_akhir_semester_genap(): void
    {
        $ptk = Ptk::factory()->create();
        $buku = Buku::factory()->bukuGuru()->create();

        $pinjaman = $this->service()->pinjamPtk($this->petugas, $ptk, $buku)->pinjaman->refresh();

        $this->assertSame(JenisPinjaman::Ptk, $pinjaman->jenis);
        $this->assertSame($ptk->getKey(), $pinjaman->ptk_id);
        $this->assertNull($pinjaman->siswa_id);
        $this->assertNull($pinjaman->rombel_id);
        $this->assertSame($this->tahunAjaran->getKey(), $pinjaman->tahun_ajaran_id);
        $this->assertSame('2026-12-21', $pinjaman->tanggal_pinjam->toDateString());
        $this->assertSame('2027-06-26', $pinjaman->jatuh_tempo->toDateString());
    }

    public function test_jatuh_tempo_ptk_boleh_diperpendek_tetapi_tidak_melewati_akhir_semester_genap(): void
    {
        $ptk = Ptk::factory()->create();
        $buku = Buku::factory()->create();

        $this->assertGalat('jatuh_tempo', fn () => $this->service()->pinjamPtk($this->petugas, $ptk, $buku, '2027-06-27'));
        $this->assertGalat('jatuh_tempo', fn () => $this->service()->pinjamPtk($this->petugas, $ptk, $buku, '2026-12-20'));

        $pinjaman = $this->service()->pinjamPtk($this->petugas, $ptk, $buku, '2027-01-31')->pinjaman->refresh();

        $this->assertSame('2027-01-31', $pinjaman->jatuh_tempo->toDateString());
    }

    public function test_pinjaman_ptk_tanpa_semester_genap_ditolak_dengan_pesan_melengkapi_semester(): void
    {
        Semester::query()->where('tahun_ajaran_id', $this->tahunAjaran->getKey())->where('jenis', JenisSemester::Genap->value)->delete();

        try {
            $this->service()->pinjamPtk($this->petugas, Ptk::factory()->create(), Buku::factory()->create());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('semester Genap', implode(' ', $exception->errors()['jatuh_tempo'] ?? []));
        }

        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_ptk_tidak_aktif_atau_akunnya_nonaktif_ditolak(): void
    {
        $buku = Buku::factory()->create();
        $pensiun = Ptk::factory()->create(['status' => StatusPtk::Pensiun]);
        $akunMati = Ptk::factory()->create();
        $akunMati->user->update(['status_aktif' => false]);

        foreach ([$pensiun, $akunMati] as $ptk) {
            $this->assertGalat('peminjam', fn () => $this->service()->pinjamPtk($this->petugas, $ptk->refresh(), $buku));
        }

        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_ptk_boleh_memegang_judul_berbeda_tetapi_tidak_judul_yang_sama_dua_kali(): void
    {
        $ptk = Ptk::factory()->create();
        $buku = Buku::factory()->create();

        $this->service()->pinjamPtk($this->petugas, $ptk, $buku);

        $this->assertGalat('buku_id', fn () => $this->service()->pinjamPtk($this->petugas, $ptk, $buku));
    }

    public function test_bukan_petugas_ditolak_dan_tidak_ada_baris(): void
    {
        $buku = Buku::factory()->create();
        $guruBiasa = Ptk::factory()->create()->user;
        $operator = User::factory()->create()->assignRole('operator');

        foreach ([$guruBiasa, $operator] as $pelaku) {
            try {
                $this->service()->pinjamSiswa($pelaku, $this->siswaDiRombel(), $buku);
                $this->fail('Seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }

            try {
                $this->service()->pinjamPtk($pelaku, Ptk::factory()->create(), $buku);
                $this->fail('Seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_pinjam_dari_kartu_siswa_dan_ptk(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartuSiswa = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $ptk = Ptk::factory()->create();
        $kartuPtk = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->getKey()]);
        $buku = Buku::factory()->create();

        $pinjamanSiswa = $this->service()->pinjamDariKartu($this->petugas, $kartuSiswa->kode, $buku)->pinjaman;
        $pinjamanPtk = $this->service()->pinjamDariKartu($this->petugas, $kartuPtk->kode, $buku, '2027-02-01')->pinjaman->refresh();

        $this->assertSame($siswa->getKey(), $pinjamanSiswa->siswa_id);
        $this->assertSame($ptk->getKey(), $pinjamanPtk->ptk_id);
        $this->assertSame('2027-02-01', $pinjamanPtk->jatuh_tempo->toDateString());
    }

    public function test_pinjam_dari_kartu_yang_ditolak_pengenal_memberi_pesan_pengenal_di_kolom_kartu(): void
    {
        $buku = Buku::factory()->create();
        $nonaktif = KartuPresensi::factory()->nonaktif()->create();

        foreach (['0000000001' => 'Kartu tidak dikenal.', $nonaktif->kode => 'Kartu ini sudah dinonaktifkan.'] as $kode => $pesan) {
            try {
                $this->service()->pinjamDariKartu($this->petugas, (string) $kode, $buku);
                $this->fail('Seharusnya ditolak.');
            } catch (ValidationException $exception) {
                $this->assertSame([$pesan], $exception->errors()['kartu'] ?? null);
            }
        }

        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_cari_buku_aktif_hanya_yang_aktif_dengan_stok_di_label(): void
    {
        $cocok = Buku::factory()->total(5)->create(['judul' => 'Biologi Kelas XI', 'pengarang' => 'Tim']);
        Buku::factory()->create(['judul' => 'Biologi Nonaktif', 'aktif' => false]);
        Buku::factory()->create(['judul' => 'Kimia', 'pengarang' => 'Tim Biologi Laut']);
        Buku::factory()->create(['judul' => 'Sejarah']);
        Pinjaman::factory()->for($cocok)->create();

        $hasil = $this->service()->cariBukuAktif('biologi');

        $this->assertCount(2, $hasil);
        $this->assertArrayHasKey($cocok->getKey(), $hasil);
        $this->assertStringContainsString('Biologi Kelas XI', $hasil[$cocok->getKey()]);
        $this->assertStringContainsString('tersedia 4', $hasil[$cocok->getKey()]);
        $this->assertSame([], $this->service()->cariBukuAktif('   '));
    }

    private function service(): PeminjamanService
    {
        return app(PeminjamanService::class);
    }

    private function siswaDiRombel(): Siswa
    {
        $siswa = Siswa::factory()->create();
        $siswa->penempatanRombel()->create([
            'rombel_id' => $this->rombel->getKey(),
            'tahun_ajaran_id' => $this->tahunAjaran->getKey(),
        ]);

        return $siswa;
    }

    private function jadikanPetugas(): User
    {
        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);

        return $tendik->user;
    }

    private function assertGalat(string $kolom, callable $aksi, string $konteks = ''): void
    {
        try {
            $aksi();
            $this->fail("Seharusnya ditolak ({$konteks}).");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($kolom, $exception->errors(), $konteks);
        }
    }
}
