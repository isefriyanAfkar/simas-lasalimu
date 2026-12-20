<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\PeminjamanService;
use App\Domains\Perpustakaan\Services\PengembalianService;
use App\Domains\Perpustakaan\Services\StokBuku;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * P-11 (pinjam massal per rombel) dan P-14 (kembali massal dengan
 * pengecualian). Satu eksemplar per siswa; siswa yang sudah memegang judul
 * itu dilewati; rombel dan tahun ajaran tersimpan di setiap baris sehingga
 * tidak ikut berubah saat siswa dipindah. Hari ini dibekukan pada 21
 * Desember 2026, di semester Ganjil tahun ajaran 2026/2027 (Genap
 * berakhir 26 Juni 2027).
 */
class PinjamMassalTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    private Rombel $rombel;

    private User $petugas;

    /**
     * @var Collection<int, Siswa>
     */
    private Collection $anggota;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');

        $this->tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $this->tahunAjaran);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        $this->anggota = $this->isiRombel($this->rombel, 4);

        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $this->petugas = $tendik->user;
    }

    public function test_pinjam_massal_membuat_satu_kelompok_dan_satu_pinjaman_per_siswa_terpilih(): void
    {
        $buku = Buku::factory()->paketSiswa()->total(10)->create();
        $terpilih = $this->anggota->take(3)->map(fn (Siswa $siswa): int => (int) $siswa->getKey())->values()->all();

        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $terpilih, null, 'Jam pelajaran 1-2');

        $this->assertSame(3, $hasil->jumlahDipinjam);
        $this->assertSame([], $hasil->dilewati);
        $this->assertNull($hasil->peringatan);

        $kelompok = $hasil->kelompok->refresh();
        $this->assertSame($buku->getKey(), $kelompok->buku_id);
        $this->assertSame($this->rombel->getKey(), $kelompok->rombel_id);
        $this->assertSame($this->tahunAjaran->getKey(), $kelompok->tahun_ajaran_id);
        $this->assertSame('2026-12-21', $kelompok->tanggal_pinjam->toDateString());
        $this->assertSame('2026-12-21', $kelompok->jatuh_tempo->toDateString());
        $this->assertSame('Jam pelajaran 1-2', $kelompok->keterangan);
        $this->assertSame($this->petugas->getKey(), $kelompok->dicatat_oleh);

        $baris = Pinjaman::query()->where('kelompok_pinjaman_id', $kelompok->getKey())->orderBy('siswa_id')->get();
        $this->assertCount(3, $baris);
        $this->assertSame($terpilih, $baris->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all());

        foreach ($baris as $pinjaman) {
            $this->assertSame(JenisPinjaman::SiswaMassal, $pinjaman->jenis);
            $this->assertSame(StatusPinjaman::Dipinjam, $pinjaman->status);
            $this->assertSame($this->rombel->getKey(), $pinjaman->rombel_id);
            $this->assertSame($this->tahunAjaran->getKey(), $pinjaman->tahun_ajaran_id);
            $this->assertSame('2026-12-21', $pinjaman->jatuh_tempo->toDateString());
            $this->assertNull($pinjaman->ptk_id);
        }

        $this->assertSame(7, app(StokBuku::class)->tersedia($buku));
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::PinjamanMassalDicatat->value)->count());
    }

    public function test_jatuh_tempo_massal_boleh_sampai_akhir_semester_genap_dan_tidak_lebih(): void
    {
        $buku = Buku::factory()->create();
        $id = $this->idAnggota(2);

        $this->assertGalat('jatuh_tempo', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $id, '2027-06-27'));
        $this->assertGalat('jatuh_tempo', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $id, '2026-12-20'));
        $this->assertGalat('jatuh_tempo', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $id, 'lusa'));
        $this->assertSame(0, KelompokPinjaman::query()->count());

        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $id, '2027-06-26');

        $this->assertSame('2027-06-26', $hasil->kelompok->refresh()->jatuh_tempo->toDateString());
    }

    public function test_jatuh_tempo_massal_bersama_tanpa_semester_genap_ditolak_hanya_bila_diisi(): void
    {
        Semester::query()->where('tahun_ajaran_id', $this->tahunAjaran->getKey())->where('jenis', 'genap')->delete();
        $buku = Buku::factory()->create();

        $this->assertGalat('jatuh_tempo', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(2), '2027-01-10'));

        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(2));

        $this->assertSame(2, $hasil->jumlahDipinjam);
    }

    public function test_siswa_yang_sudah_memegang_judul_itu_dilewati_dan_disebut(): void
    {
        $buku = Buku::factory()->create();
        $pemegang = $this->anggota->first();
        $this->pinjam()->pinjamSiswa($this->petugas, $pemegang, $buku);

        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(3));

        $this->assertSame(2, $hasil->jumlahDipinjam);
        $this->assertSame([$pemegang->user->name], $hasil->dilewati);
        $this->assertSame(3, Pinjaman::query()->count());
    }

    public function test_siswa_dengan_akun_nonaktif_dilewati_dengan_nama_dan_alasan_yang_sama_dengan_perorangan(): void
    {
        $buku = Buku::factory()->create();
        $nonaktif = $this->anggota->first();
        $nonaktif->user->update(['status_aktif' => false]);
        $alasanPerorangan = $this->alasanPerorangan($nonaktif, $buku);

        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(3));

        $this->assertSame(2, $hasil->jumlahDipinjam);
        $this->assertSame([['nama' => $nonaktif->user->name, 'alasan' => $alasanPerorangan]], $hasil->ditolak);
        $this->assertSame('Siswa tidak berstatus aktif.', $alasanPerorangan);
        $this->assertSame(0, Pinjaman::query()->where('siswa_id', $nonaktif->getKey())->count());
        $this->assertSame(1, KelompokPinjaman::query()->count());
    }

    public function test_siswa_yang_sudah_lulus_tetapi_masih_terpilih_dilewati_bukan_menggagalkan_kelompok(): void
    {
        $buku = Buku::factory()->create();
        $lulus = $this->anggota->first();
        $lulus->update(['status' => StatusSiswa::Lulus, 'tanggal_keluar' => '2026-12-20', 'keterangan_keluar' => 'Lulus']);

        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(3));

        $this->assertSame(2, $hasil->jumlahDipinjam);
        $this->assertSame([['nama' => $lulus->user->name, 'alasan' => 'Siswa tidak berstatus aktif.']], $hasil->ditolak);
        $this->assertSame(0, Pinjaman::query()->where('siswa_id', $lulus->getKey())->count());
    }

    public function test_semua_terpilih_ditolak_menyebut_nama_dan_alasan_tanpa_kelompok_kosong(): void
    {
        $buku = Buku::factory()->create();
        $nonaktif = $this->anggota->first();
        $nonaktif->user->update(['status_aktif' => false]);

        try {
            $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, [(int) $nonaktif->getKey()]);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString("{$nonaktif->user->name} (Siswa tidak berstatus aktif.)", $exception->errors()['siswa'][0] ?? '');
        }

        $this->assertSame(0, KelompokPinjaman::query()->count());
    }

    public function test_siswa_aktif_yang_bukan_anggota_rombel_tetap_menggagalkan_permintaan(): void
    {
        $buku = Buku::factory()->create();
        $lain = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->getKey(), 'penanda' => 'B']);
        $orangLain = $this->isiRombel($lain, 1)->first();

        $this->assertGalat('siswa', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, [(int) $this->anggota->first()->getKey(), (int) $orangLain->getKey()]));
        $this->assertSame(0, KelompokPinjaman::query()->count());
    }

    public function test_semua_terpilih_sudah_memegang_ditolak_tanpa_kelompok_kosong(): void
    {
        $buku = Buku::factory()->create();
        $this->pinjam()->pinjamSiswa($this->petugas, $this->anggota->first(), $buku);

        $this->assertGalat('siswa', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, [(int) $this->anggota->first()->getKey()]));
        $this->assertSame(0, KelompokPinjaman::query()->count());
    }

    public function test_klik_ganda_untuk_rombel_dan_buku_yang_masih_dipinjam_ditolak(): void
    {
        $buku = Buku::factory()->create();
        $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(2));

        $this->assertGalat('rombel_id', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, [(int) $this->anggota->last()->getKey()]));
        $this->assertSame(1, KelompokPinjaman::query()->count());
    }

    public function test_judul_berbeda_untuk_rombel_yang_sama_diterima_selagi_judul_pertama_belum_kembali(): void
    {
        $judulA = Buku::factory()->create();
        $judulB = Buku::factory()->create();
        $idSiswa = $this->idAnggota(2);

        $this->pinjam()->pinjamMassal($this->petugas, $judulA, $this->rombel, $idSiswa);
        $this->pinjam()->pinjamMassal($this->petugas, $judulB, $this->rombel, $idSiswa);

        $this->assertSame(2, KelompokPinjaman::query()->count());

        foreach ($idSiswa as $id) {
            $this->assertSame(2, Pinjaman::query()->where('siswa_id', $id)->where('status', StatusPinjaman::Dipinjam->value)->count());
            $this->assertTrue(Pinjaman::query()->where('siswa_id', $id)->where('buku_id', $judulA->getKey())->exists());
            $this->assertTrue(Pinjaman::query()->where('siswa_id', $id)->where('buku_id', $judulB->getKey())->exists());
        }
    }

    public function test_setelah_kelompok_dikembalikan_semua_rombel_boleh_meminjam_judul_itu_lagi(): void
    {
        $buku = Buku::factory()->create();
        $pertama = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(2));
        $this->kembali()->kembalikanKelompok($this->petugas, $pertama->kelompok);

        $kedua = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(2));

        $this->assertSame(2, $kedua->jumlahDipinjam);
        $this->assertSame(2, KelompokPinjaman::query()->count());
    }

    public function test_siswa_yang_bukan_anggota_aktif_rombel_ditolak(): void
    {
        $buku = Buku::factory()->create();
        $keluar = $this->anggota->last();
        $keluar->update(['status' => StatusSiswa::Keluar]);
        $orangLuar = Siswa::factory()->create();

        $this->assertGalat('siswa', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, [(int) $keluar->getKey()]));
        $this->assertGalat('siswa', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, [(int) $orangLuar->getKey()]));
        $this->assertGalat('siswa', fn () => $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, []));
        $this->assertSame(0, Pinjaman::query()->count());
    }

    public function test_rombel_di_luar_tahun_ajaran_aktif_dan_buku_nonaktif_ditolak(): void
    {
        $rombelLain = Rombel::factory()->create();
        $siswaLain = $this->isiRombel($rombelLain, 1)->first();

        $this->assertGalat('rombel_id', fn () => $this->pinjam()->pinjamMassal($this->petugas, Buku::factory()->create(), $rombelLain, [(int) $siswaLain->getKey()]));
        $this->assertGalat('buku_id', fn () => $this->pinjam()->pinjamMassal($this->petugas, Buku::factory()->nonaktif()->create(), $this->rombel, $this->idAnggota(1)));
        $this->assertSame(0, KelompokPinjaman::query()->count());
    }

    public function test_stok_tidak_cukup_hanya_peringatan(): void
    {
        $buku = Buku::factory()->total(2)->create(['judul' => 'Kimia Paket']);

        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(4));

        $this->assertSame(4, $hasil->jumlahDipinjam);
        $this->assertStringContainsString('Kimia Paket', (string) $hasil->peringatan);
        $this->assertSame(-2, app(StokBuku::class)->tersedia($buku));
    }

    public function test_bukan_petugas_ditolak(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->pinjam()->pinjamMassal(Ptk::factory()->create()->user, Buku::factory()->create(), $this->rombel, $this->idAnggota(1));
    }

    public function test_pilihan_rombel_dan_siswa_untuk_layar(): void
    {
        $this->assertSame([$this->rombel->getKey() => $this->rombel->nama], $this->pinjam()->pilihanRombel());

        $pilihan = $this->pinjam()->pilihanSiswaRombel($this->rombel);

        $this->assertCount(4, $pilihan);
        $this->assertSame($this->anggota->first()->user->name, $pilihan[(int) $this->anggota->first()->getKey()]);

        $this->anggota->last()->update(['status' => StatusSiswa::Keluar]);
        $this->assertCount(3, $this->pinjam()->pilihanSiswaRombel($this->rombel));
    }

    public function test_kembali_massal_mengembalikan_semua_kecuali_pengecualian(): void
    {
        $buku = Buku::factory()->total(10)->create();
        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(4));
        $tertinggal = (int) $this->anggota->get(1)->getKey();

        $jumlah = $this->kembali()->kembalikanKelompok($this->petugas, $hasil->kelompok, [$tertinggal]);

        $this->assertSame(3, $jumlah);
        $baris = Pinjaman::query()->where('kelompok_pinjaman_id', $hasil->kelompok->getKey())->get()->keyBy('siswa_id');

        foreach ($baris as $siswaId => $pinjaman) {
            if ($siswaId === $tertinggal) {
                $this->assertSame(StatusPinjaman::Dipinjam, $pinjaman->status);
                $this->assertNull($pinjaman->tanggal_kembali);

                continue;
            }

            $this->assertSame(StatusPinjaman::Kembali, $pinjaman->status);
            $this->assertSame('2026-12-21', $pinjaman->tanggal_kembali->toDateString());
            $this->assertSame(KondisiKembali::Baik, $pinjaman->kondisi_kembali);
            $this->assertSame($this->petugas->getKey(), $pinjaman->ditutup_oleh);
        }

        $this->assertSame(9, app(StokBuku::class)->tersedia($buku));
        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::PinjamanMassalDikembalikan->value)->count());
        $this->assertSame([$tertinggal => $this->anggota->get(1)->user->name], $this->kembali()->siswaMasihMeminjam($hasil->kelompok));
    }

    public function test_kembali_massal_tidak_menyentuh_yang_sudah_kembali_atau_hilang(): void
    {
        $buku = Buku::factory()->create();
        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(3));
        $baris = Pinjaman::query()->where('kelompok_pinjaman_id', $hasil->kelompok->getKey())->orderBy('id')->get();
        $baris[0]->update(['status' => StatusPinjaman::Kembali, 'tanggal_kembali' => '2026-12-20', 'kondisi_kembali' => KondisiKembali::Rusak]);
        $baris[1]->update(['status' => StatusPinjaman::Hilang, 'dinyatakan_hilang_pada' => '2026-12-20 10:00:00', 'revisi_total_saat_hilang' => 0]);

        $jumlah = $this->kembali()->kembalikanKelompok($this->petugas, $hasil->kelompok);

        $this->assertSame(1, $jumlah);
        $this->assertSame('2026-12-20', $baris[0]->refresh()->tanggal_kembali->toDateString());
        $this->assertSame(KondisiKembali::Rusak, $baris[0]->kondisi_kembali);
        $this->assertSame(StatusPinjaman::Hilang, $baris[1]->refresh()->status);
        $this->assertNull($baris[1]->tanggal_kembali);
        $this->assertSame(StatusPinjaman::Kembali, $baris[2]->refresh()->status);
    }

    public function test_kembali_massal_menolak_pengecualian_di_luar_kelompok_dan_kelompok_yang_sudah_selesai(): void
    {
        $buku = Buku::factory()->create();
        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(2));
        $orangLuar = Siswa::factory()->create();

        $this->assertGalat('pengecualian', fn () => $this->kembali()->kembalikanKelompok($this->petugas, $hasil->kelompok, [(int) $orangLuar->getKey()]));
        $this->assertSame(2, Pinjaman::query()->where('status', StatusPinjaman::Dipinjam->value)->count());

        $this->kembali()->kembalikanKelompok($this->petugas, $hasil->kelompok);
        $this->assertGalat('kelompok', fn () => $this->kembali()->kembalikanKelompok($this->petugas, $hasil->kelompok));
    }

    public function test_kembali_massal_bukan_petugas_ditolak(): void
    {
        $hasil = $this->pinjam()->pinjamMassal($this->petugas, Buku::factory()->create(), $this->rombel, $this->idAnggota(2));

        $this->expectException(AuthorizationException::class);

        $this->kembali()->kembalikanKelompok(Ptk::factory()->create()->user, $hasil->kelompok);
    }

    public function test_rombel_tersimpan_tidak_berubah_saat_siswa_dipindah_dan_kembali_massal_tetap_berjalan(): void
    {
        $buku = Buku::factory()->create();
        $hasil = $this->pinjam()->pinjamMassal($this->petugas, $buku, $this->rombel, $this->idAnggota(2));
        $dipindah = $this->anggota->first();
        $rombelBaru = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        PenempatanRombel::query()->where('siswa_id', $dipindah->getKey())->update(['rombel_id' => $rombelBaru->getKey()]);

        $pinjaman = Pinjaman::query()->where('siswa_id', $dipindah->getKey())->firstOrFail();
        $this->assertSame($this->rombel->getKey(), $pinjaman->rombel_id);

        $jumlah = $this->kembali()->kembalikanKelompok($this->petugas, $hasil->kelompok);

        $this->assertSame(2, $jumlah);
        $this->assertSame($this->rombel->getKey(), $pinjaman->refresh()->rombel_id);
        $this->assertSame(StatusPinjaman::Kembali, $pinjaman->status);
    }

    private function pinjam(): PeminjamanService
    {
        return app(PeminjamanService::class);
    }

    private function kembali(): PengembalianService
    {
        return app(PengembalianService::class);
    }

    /**
     * @return list<int>
     */
    private function idAnggota(int $jumlah): array
    {
        return $this->anggota->take($jumlah)->map(fn (Siswa $siswa): int => (int) $siswa->getKey())->values()->all();
    }

    /**
     * @return Collection<int, Siswa>
     */
    private function isiRombel(Rombel $rombel, int $jumlah): Collection
    {
        $siswa = new Collection;

        foreach (range(1, $jumlah) as $urutan) {
            $baru = Siswa::factory()->create();
            $baru->penempatanRombel()->create(['rombel_id' => $rombel->getKey(), 'tahun_ajaran_id' => $rombel->tahun_ajaran_id]);
            $siswa->push($baru);
        }

        return $siswa;
    }

    private function alasanPerorangan(Siswa $siswa, Buku $buku): string
    {
        try {
            $this->pinjam()->pinjamSiswa($this->petugas, $siswa, $buku);
            $this->fail('Pinjam perorangan seharusnya menolak siswa ini.');
        } catch (ValidationException $exception) {
            return (string) ($exception->errors()['peminjam'][0] ?? '');
        }
    }

    private function assertGalat(string $kolom, callable $aksi): void
    {
        try {
            $aksi();
            $this->fail("Seharusnya ditolak di kolom {$kolom}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($kolom, $exception->errors());
        }
    }
}
