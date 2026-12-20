<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Services\PtkService;
use App\Domains\People\Services\SiswaService;
use App\Domains\People\Services\TanggunganSebelumKeluar;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\TanggunganPerpustakaan;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * P-19: tanggungan satu siswa atau PTK adalah pinjaman berstatus Dipinjam
 * dari semua tahun ajaran, sebagai kalimat siap tampil. Hanya peringatan:
 * ubahStatus tetap berhasil dan pinjaman tidak berubah. Hari ini dibekukan
 * pada 21 Desember 2026.
 */
class TanggunganPerpustakaanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');

        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);

        $tendik = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $tendik->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $this->petugas = $tendik->user;
    }

    public function test_kontrak_diikat_ke_tanggungan_perpustakaan(): void
    {
        $this->assertInstanceOf(TanggunganPerpustakaan::class, app(TanggunganSebelumKeluar::class));
    }

    public function test_tanpa_pinjaman_tidak_ada_tanggungan(): void
    {
        $this->assertSame([], $this->service()->untukSiswa(Siswa::factory()->create()));
        $this->assertSame([], $this->service()->untukPtk(Ptk::factory()->create()));
    }

    public function test_satu_buku_belum_kembali_menjadi_satu_kalimat(): void
    {
        $siswa = Siswa::factory()->create();
        Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Matematika X']), 'buku')->create(['jatuh_tempo' => '2027-01-03']);

        $this->assertSame(
            ['1 buku belum dikembalikan: Matematika X (jatuh tempo 3 Januari 2027).'],
            $this->service()->untukSiswa($siswa),
        );
    }

    public function test_beberapa_buku_diurutkan_menurut_jatuh_tempo_lalu_id(): void
    {
        $siswa = Siswa::factory()->create();
        Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Fisika X']), 'buku')->create(['jatuh_tempo' => '2027-02-10']);
        Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Matematika X']), 'buku')->create(['jatuh_tempo' => '2027-01-03']);

        $this->assertSame(
            ['2 buku belum dikembalikan: Matematika X (jatuh tempo 3 Januari 2027), Fisika X (jatuh tempo 10 Februari 2027).'],
            $this->service()->untukSiswa($siswa),
        );
    }

    public function test_yang_sudah_kembali_atau_hilang_bukan_tanggungan(): void
    {
        $siswa = Siswa::factory()->create();
        Pinjaman::factory()->for($siswa)->kembali()->create();
        Pinjaman::factory()->for($siswa)->hilang()->create();
        Pinjaman::factory()->create();

        $this->assertSame([], $this->service()->untukSiswa($siswa));
    }

    public function test_denda_belum_dibayar_menjadi_kalimat_dengan_titik_ribuan(): void
    {
        $siswa = Siswa::factory()->create();
        $pinjaman = Pinjaman::factory()->for($siswa)->kembali('2026-12-10', KondisiKembali::Rusak)->create();
        DendaPerpustakaan::factory()->for($pinjaman)->create(['jenis' => JenisDenda::Rusak, 'nominal' => 15000]);

        $this->assertSame(['Denda belum dibayar Rp15.000.'], $this->service()->untukSiswa($siswa));
    }

    public function test_denda_dari_semua_pinjaman_dan_tahun_ajaran_dijumlahkan_bersama_buku_belum_kembali(): void
    {
        $siswa = Siswa::factory()->create();
        $lama = Pinjaman::factory()->for($siswa)->kembali('2025-12-10', KondisiKembali::Rusak)->create(['tahun_ajaran_id' => Rombel::factory()->create()->tahun_ajaran_id]);
        $baru = Pinjaman::factory()->for($siswa)->hilang()->create();
        DendaPerpustakaan::factory()->for($lama)->create(['jenis' => JenisDenda::Rusak, 'nominal' => 15000]);
        DendaPerpustakaan::factory()->for($baru)->create(['jenis' => JenisDenda::Hilang, 'nominal' => 50000]);
        Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Matematika X']), 'buku')->create(['jatuh_tempo' => '2027-01-03']);

        $this->assertSame([
            '1 buku belum dikembalikan: Matematika X (jatuh tempo 3 Januari 2027).',
            'Denda belum dibayar Rp65.000.',
        ], $this->service()->untukSiswa($siswa));
    }

    public function test_denda_lunas_dan_dibebaskan_bukan_tanggungan(): void
    {
        $siswa = Siswa::factory()->create();
        $a = Pinjaman::factory()->for($siswa)->kembali('2026-12-10', KondisiKembali::Rusak)->create();
        $b = Pinjaman::factory()->for($siswa)->hilang()->create();
        DendaPerpustakaan::factory()->for($a)->create(['status' => StatusDenda::Lunas]);
        DendaPerpustakaan::factory()->for($b)->create(['jenis' => JenisDenda::Hilang, 'status' => StatusDenda::Dibebaskan]);
        DendaPerpustakaan::factory()->create();

        $this->assertSame([], $this->service()->untukSiswa($siswa));
    }

    public function test_denda_ptk_masuk_tanggungan_ptk_itu_saja(): void
    {
        $ptk = Ptk::factory()->create();
        $pinjamanPtk = Pinjaman::factory()->untukPtk()->hilang()->create(['ptk_id' => $ptk->getKey()]);
        DendaPerpustakaan::factory()->for($pinjamanPtk)->create(['jenis' => JenisDenda::Hilang, 'nominal' => 50000]);

        $this->assertSame(['Denda belum dibayar Rp50.000.'], $this->service()->untukPtk($ptk));
        $this->assertSame([], $this->service()->untukPtk(Ptk::factory()->create()));
    }

    public function test_denda_terlambat_berjalan_disebut_sebagai_perkiraan_yang_belum_ditagih(): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->denda_mulai_berlaku = '2026-01-01';
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
        $siswa = Siswa::factory()->create();
        Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Matematika X']), 'buku')->create(['jatuh_tempo' => '2026-12-18']);

        $this->assertSame([
            '1 buku belum dikembalikan: Matematika X (jatuh tempo 18 Desember 2026).',
            'Perkiraan denda terlambat yang masih berjalan Rp3.000 (perkiraan, belum ditagih).',
        ], $this->service()->untukSiswa($siswa));
        $this->assertSame(0, DendaPerpustakaan::query()->count());
    }

    public function test_tanpa_tanggal_mulai_berlaku_tidak_ada_perkiraan_denda(): void
    {
        $siswa = Siswa::factory()->create();
        Pinjaman::factory()->for($siswa)->for(Buku::factory()->state(['judul' => 'Matematika X']), 'buku')->create(['jatuh_tempo' => '2026-12-18']);

        $this->assertSame(
            ['1 buku belum dikembalikan: Matematika X (jatuh tempo 18 Desember 2026).'],
            $this->service()->untukSiswa($siswa),
        );
    }

    public function test_pinjaman_tahun_ajaran_lama_tetap_dihitung(): void
    {
        $siswa = Siswa::factory()->create();
        $lama = app(TahunAjaranService::class)->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        $rombelLama = Rombel::factory()->create(['tahun_ajaran_id' => $lama->getKey()]);
        Pinjaman::factory()->for($siswa)->create(['rombel_id' => $rombelLama->getKey(), 'tahun_ajaran_id' => $lama->getKey(), 'jatuh_tempo' => '2026-06-20']);

        $kalimat = $this->service()->untukSiswa($siswa);

        $this->assertCount(1, $kalimat);
        $this->assertStringStartsWith('1 buku belum dikembalikan: ', $kalimat[0]);
        $this->assertStringContainsString('(jatuh tempo 20 Juni 2026)', $kalimat[0]);
    }

    public function test_tanggungan_ptk(): void
    {
        $ptk = Ptk::factory()->create();
        Pinjaman::factory()->untukPtk()->for(Buku::factory()->state(['judul' => 'Panduan Guru']), 'buku')->create(['ptk_id' => $ptk->getKey(), 'jatuh_tempo' => '2027-06-26']);

        $this->assertSame(
            ['1 buku belum dikembalikan: Panduan Guru (jatuh tempo 26 Juni 2027).'],
            $this->service()->untukPtk($ptk),
        );
    }

    public function test_ubah_status_siswa_tetap_berhasil_dan_pinjaman_tidak_berubah(): void
    {
        $siswa = Siswa::factory()->create();
        $pinjaman = Pinjaman::factory()->for($siswa)->create();
        $operator = User::factory()->operator()->create();

        app(SiswaService::class)->ubahStatus($operator, $siswa, ['status' => 'lulus', 'tanggal_keluar' => '2026-12-20', 'keterangan_keluar' => 'Lulus']);

        $this->assertSame(StatusSiswa::Lulus, $siswa->fresh()->status);
        $this->assertSame(StatusPinjaman::Dipinjam, $pinjaman->fresh()->status);
        $this->assertCount(1, $this->service()->untukSiswa($siswa->fresh()));
    }

    public function test_ubah_status_ptk_tetap_berhasil_dan_pinjaman_tidak_berubah(): void
    {
        $ptk = Ptk::factory()->create();
        $pinjaman = Pinjaman::factory()->untukPtk()->create(['ptk_id' => $ptk->getKey()]);
        $operator = User::factory()->operator()->create();

        app(PtkService::class)->ubahStatus($operator, $ptk, ['status' => 'pensiun', 'tanggal_keluar' => '2026-12-20', 'keterangan_keluar' => 'Pensiun']);

        $this->assertSame(StatusPtk::Pensiun, $ptk->fresh()->status);
        $this->assertSame(StatusPinjaman::Dipinjam, $pinjaman->fresh()->status);
        $this->assertCount(1, $this->service()->untukPtk($ptk->fresh()));
    }

    public function test_cari_peminjam_menemukan_siswa_dan_ptk_apa_pun_statusnya(): void
    {
        $aktif = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso']))->create();
        $lulus = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Lulusan']), 'user')->create(['status' => StatusSiswa::Lulus, 'tanggal_keluar' => '2026-06-20', 'keterangan_keluar' => 'Lulus']);
        $ptk = Ptk::factory()->for(User::factory()->state(['name' => 'Budiman']))->create();
        Siswa::factory()->for(User::factory()->state(['name' => 'Citra Dewi']))->create();

        $hasil = $this->service()->cariPeminjam($this->petugas, 'budi');

        $this->assertSame([
            'siswa:'.$lulus->getKey() => 'Budi Lulusan (siswa, lulus)',
            'siswa:'.$aktif->getKey() => 'Budi Santoso (siswa)',
            'ptk:'.$ptk->getKey() => $ptk->nama_lengkap.' (guru/staf)',
        ], $hasil);
    }

    public function test_cari_peminjam_menolak_yang_bukan_petugas(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->service()->cariPeminjam(User::factory()->operator()->create(), 'budi');
    }

    public function test_peminjam_dari_kartu_mengembalikan_kunci_dan_menolak_kartu_nonaktif(): void
    {
        $siswa = Siswa::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);

        $this->assertSame('siswa:'.$siswa->getKey(), $this->service()->peminjamDariKartu($this->petugas, $kartu->kode));

        $nonaktif = KartuPresensi::factory()->nonaktif()->create();
        try {
            $this->service()->peminjamDariKartu($this->petugas, $nonaktif->kode);
            $this->fail('Kartu nonaktif seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Kartu ini sudah dinonaktifkan.'], $exception->errors()['kartu'] ?? null);
        }
    }

    public function test_tanggungan_dan_pinjaman_terbuka_per_kunci_hanya_milik_orang_itu(): void
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => 'Budi Santoso']))->create();
        $milikSiswa = Pinjaman::factory()->for($siswa)->create();
        Pinjaman::factory()->for($siswa)->kembali()->create();
        Pinjaman::factory()->create();
        $kunci = 'siswa:'.$siswa->getKey();

        $this->assertSame('Budi Santoso', $this->service()->namaPeminjam($this->petugas, $kunci));
        $this->assertCount(1, $this->service()->tanggunganPeminjam($this->petugas, $kunci));
        $this->assertSame([$milikSiswa->getKey()], $this->service()->queryPinjamanTerbuka($this->petugas, $kunci)->pluck('id')->all());
    }

    public function test_tentukan_peminjam_mendahulukan_kartu_lalu_pilihan_nama(): void
    {
        $siswa = Siswa::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $ptk = Ptk::factory()->create();

        $this->assertSame('siswa:'.$siswa->getKey(), $this->service()->tentukanPeminjam($this->petugas, $kartu->kode, 'ptk:'.$ptk->getKey()));
        $this->assertSame('ptk:'.$ptk->getKey(), $this->service()->tentukanPeminjam($this->petugas, '  ', 'ptk:'.$ptk->getKey()));
        $this->assertSame('ptk:'.$ptk->getKey(), $this->service()->tentukanPeminjam($this->petugas, null, 'ptk:'.$ptk->getKey()));
    }

    public function test_tentukan_peminjam_tanpa_isian_atau_dengan_kunci_salah_ditolak(): void
    {
        try {
            $this->service()->tentukanPeminjam($this->petugas, null, null);
            $this->fail('Tanpa isian seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Pindai kartu atau pilih nama peminjam.'], $exception->errors()['kartu'] ?? null);
        }

        try {
            $this->service()->tentukanPeminjam($this->petugas, null, 'ptk:999999');
            $this->fail('Kunci tidak dikenal seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Peminjam tidak ditemukan.'], $exception->errors()['peminjam'] ?? null);
        }
    }

    public function test_query_pinjaman_tanpa_peminjam_kosong(): void
    {
        Pinjaman::factory()->create();

        $this->assertSame([], $this->service()->queryPinjamanTerbuka($this->petugas, null)->pluck('id')->all());
    }

    public function test_kunci_tidak_dikenal_ditolak(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()->namaPeminjam($this->petugas, 'siswa:999999');
    }

    private function service(): TanggunganPerpustakaan
    {
        return app(TanggunganPerpustakaan::class);
    }
}
