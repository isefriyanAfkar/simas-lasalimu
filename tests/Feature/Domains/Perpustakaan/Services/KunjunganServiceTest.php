<?php

namespace Tests\Feature\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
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
use App\Domains\Perpustakaan\Enums\TujuanKunjungan;
use App\Domains\Perpustakaan\Models\Kunjungan;
use App\Domains\Perpustakaan\Services\KunjunganService;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Kunjungan perpustakaan: hanya Petugas Perpustakaan yang mencatat, kartu
 * dikenali lewat PengenalPeminjam, orang yang sama tidak dicatat lagi dalam
 * 30 menit (diperiksa di bawah kunci baris orangnya), rombel dan tahun ajaran
 * siswa disalin saat dicatat, dan pembatalan hanya untuk catatan hari itu.
 * Hari ini dibekukan pada 21 Desember 2026 pukul 08.00.
 */
class KunjunganServiceTest extends TestCase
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

    public function test_petugas_mencatat_kunjungan_siswa_dari_kartu_dengan_rombel_tahun_ajaran_dan_tujuan(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);

        $hasil = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::Belajar);

        $kunjungan = $hasil->kunjungan->refresh();
        $this->assertTrue($hasil->dicatat);
        $this->assertSame($siswa->user->name, $hasil->nama);
        $this->assertSame('08.00', $hasil->pukul);
        $this->assertSame($siswa->getKey(), $kunjungan->siswa_id);
        $this->assertNull($kunjungan->ptk_id);
        $this->assertSame($this->rombel->getKey(), $kunjungan->rombel_id);
        $this->assertSame($this->tahunAjaran->getKey(), $kunjungan->tahun_ajaran_id);
        $this->assertSame(TujuanKunjungan::Belajar, $kunjungan->tujuan);
        $this->assertSame('2026-12-21', $kunjungan->tanggal->toDateString());
        $this->assertSame('2026-12-21 08:00:00', $kunjungan->waktu->format('Y-m-d H:i:s'));
        $this->assertSame($this->petugas->getKey(), $kunjungan->dicatat_oleh);
        $this->assertNull($kunjungan->dibatalkan_pada);
    }

    public function test_petugas_mencatat_kunjungan_ptk_tanpa_rombel_tetapi_dengan_tahun_ajaran_aktif(): void
    {
        $ptk = Ptk::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->getKey()]);

        $hasil = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $kunjungan = $hasil->kunjungan->refresh();
        $this->assertTrue($hasil->dicatat);
        $this->assertSame($ptk->getKey(), $kunjungan->ptk_id);
        $this->assertNull($kunjungan->siswa_id);
        $this->assertNull($kunjungan->rombel_id);
        $this->assertSame($this->tahunAjaran->getKey(), $kunjungan->tahun_ajaran_id);
    }

    public function test_bukan_petugas_perpustakaan_ditolak_dan_tidak_ada_yang_tercatat(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $guruBiasa = Ptk::factory()->create()->user;
        $operator = User::factory()->operator()->create();

        foreach ([$guruBiasa, $operator, User::factory()->superAdmin()->create()] as $pelaku) {
            try {
                $this->service()->catatDariKartu($pelaku, $kartu->kode, TujuanKunjungan::MembacaBuku);
                $this->fail('Seharusnya ditolak.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Kunjungan::query()->count());
    }

    public function test_kartu_tidak_dikenal_atau_nonaktif_atau_pemegangnya_nonaktif_ditolak_dengan_pesan_di_kolom_kartu(): void
    {
        $nonaktif = KartuPresensi::factory()->nonaktif()->create();
        $siswaKeluar = $this->siswaDiRombel();
        $siswaKeluar->update(['status' => StatusSiswa::Keluar]);
        $kartuKeluar = KartuPresensi::factory()->create(['siswa_id' => $siswaKeluar->getKey()]);
        $siswaAkunMati = $this->siswaDiRombel();
        $siswaAkunMati->user->update(['status_aktif' => false]);
        $kartuAkunMati = KartuPresensi::factory()->create(['siswa_id' => $siswaAkunMati->getKey()]);
        $ptkTidakAktif = Ptk::factory()->create(['status' => StatusPtk::Pensiun]);
        $kartuPtk = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptkTidakAktif->getKey()]);

        $diharapkan = [
            '0000000001' => 'Kartu tidak dikenal.',
            $nonaktif->kode => 'Kartu ini sudah dinonaktifkan.',
            $kartuKeluar->kode => 'Pemilik kartu tidak berstatus aktif.',
            $kartuAkunMati->kode => 'Pemilik kartu tidak berstatus aktif.',
            $kartuPtk->kode => 'Pemilik kartu tidak berstatus aktif.',
        ];

        foreach ($diharapkan as $kode => $pesan) {
            try {
                $this->service()->catatDariKartu($this->petugas, (string) $kode, TujuanKunjungan::MembacaBuku);
                $this->fail('Seharusnya ditolak.');
            } catch (ValidationException $exception) {
                $this->assertSame([$pesan], $exception->errors()['kartu'] ?? null);
            }
        }

        $this->assertSame(0, Kunjungan::query()->count());
    }

    public function test_siswa_aktif_tanpa_rombel_di_tahun_ajaran_aktif_ditolak(): void
    {
        $tanpaRombel = Siswa::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $tanpaRombel->getKey()]);

        try {
            $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Siswa belum punya rombel di tahun ajaran aktif.'], $exception->errors()['kartu'] ?? null);
        }

        $this->assertSame(0, Kunjungan::query()->count());
    }

    public function test_orang_yang_sama_dalam_30_menit_tidak_dicatat_lagi_dan_pesannya_memuat_pukul_pertama(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $this->travelTo('2026-12-21 08:29:59');
        $kedua = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::Belajar);

        $this->assertFalse($kedua->dicatat);
        $this->assertSame('08.00', $kedua->pukul);
        $this->assertSame('Sudah tercatat pukul 08.00', $kedua->pesan);
        $this->assertSame($siswa->user->name, $kedua->nama);
        $this->assertSame(1, Kunjungan::query()->count());
        $this->assertSame(TujuanKunjungan::MembacaBuku, Kunjungan::query()->firstOrFail()->tujuan);
    }

    public function test_tepat_30_menit_sesudah_kunjungan_pertama_dicatat_lagi(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $this->travelTo('2026-12-21 08:30:00');
        $kedua = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::Belajar);

        $this->assertTrue($kedua->dicatat);
        $this->assertSame('08.30', $kedua->pukul);
        $this->assertSame(2, Kunjungan::query()->count());
    }

    public function test_tap_yang_ditolak_tidak_menggeser_jendela_30_menit(): void
    {
        $ptk = Ptk::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->getKey()]);
        $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $this->travelTo('2026-12-21 08:20:00');
        $this->assertFalse($this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku)->dicatat);

        $this->travelTo('2026-12-21 08:31:00');
        $this->assertTrue($this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku)->dicatat);
    }

    public function test_orang_lain_tidak_terpengaruh_jendela_30_menit(): void
    {
        $pertama = KartuPresensi::factory()->create(['siswa_id' => $this->siswaDiRombel()->getKey()]);
        $kedua = KartuPresensi::factory()->create(['siswa_id' => $this->siswaDiRombel()->getKey()]);

        $this->assertTrue($this->service()->catatDariKartu($this->petugas, $pertama->kode, TujuanKunjungan::MembacaBuku)->dicatat);
        $this->assertTrue($this->service()->catatDariKartu($this->petugas, $kedua->kode, TujuanKunjungan::MembacaBuku)->dicatat);
        $this->assertSame(2, Kunjungan::query()->count());
    }

    public function test_pemeriksaan_30_menit_berjalan_di_bawah_kunci_baris_orangnya(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $kueri = [];
        DB::listen(function ($peristiwa) use (&$kueri): void {
            $kueri[] = strtolower($peristiwa->sql);
        });

        $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $terkunci = array_filter($kueri, fn (string $sql): bool => str_contains($sql, 'from `siswa`') && str_contains($sql, 'for update'));
        $this->assertNotEmpty($terkunci, 'Baris siswa harus dikunci (for update) sebelum memeriksa kunjungan sebelumnya.');
    }

    public function test_pemeriksaan_30_menit_ptk_berjalan_di_bawah_kunci_baris_ptk(): void
    {
        $ptk = Ptk::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->getKey()]);
        $kueri = [];
        DB::listen(function ($peristiwa) use (&$kueri): void {
            $kueri[] = strtolower($peristiwa->sql);
        });

        $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $terkunci = array_filter($kueri, fn (string $sql): bool => str_contains($sql, 'from `ptk`') && str_contains($sql, 'for update'));
        $this->assertNotEmpty($terkunci, 'Baris ptk harus dikunci (for update) sebelum memeriksa kunjungan sebelumnya.');
    }

    public function test_siswa_boleh_dicatat_lagi_seketika_sesudah_kunjungannya_dibatalkan(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $pertama = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku)->kunjungan;
        $this->service()->batal($this->petugas, $pertama);

        $kedua = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::Belajar);

        $this->assertTrue($kedua->dicatat);
        $this->assertSame(1, Kunjungan::query()->whereNull('dibatalkan_pada')->count());
        $this->assertSame(TujuanKunjungan::Belajar, Kunjungan::query()->whereNull('dibatalkan_pada')->firstOrFail()->tujuan);
    }

    public function test_batas_hari_pembatalan_memakai_tanggal_di_zona_waktu_sekolah(): void
    {
        config(['app.timezone' => 'Asia/Makassar']);
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);

        // 21 Des 23.00 WITA = 21 Des 15.00 UTC.
        $this->travelTo(CarbonImmutable::parse('2026-12-21 15:00:00', 'UTC'));
        $kunjungan = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku)->kunjungan;
        $this->assertSame('2026-12-21', $kunjungan->refresh()->tanggal->toDateString());

        // 22 Des 00.30 WITA = 21 Des 16.30 UTC: di UTC masih tanggal yang sama, di sekolah sudah besok.
        $this->travelTo(CarbonImmutable::parse('2026-12-21 16:30:00', 'UTC'));

        try {
            $this->service()->batal($this->petugas, $kunjungan);
            $this->fail('Seharusnya ditolak: sudah ganti hari di sekolah.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Hanya kunjungan hari ini yang boleh dibatalkan.'], $exception->errors()['kunjungan'] ?? null);
        }

        $this->assertNull($kunjungan->refresh()->dibatalkan_pada);

        // 23.50 WITA hari yang sama: masih boleh.
        $this->travelTo(CarbonImmutable::parse('2026-12-21 15:50:00', 'UTC'));
        $this->service()->batal($this->petugas, $kunjungan);
        $this->assertNotNull($kunjungan->refresh()->dibatalkan_pada);
    }

    public function test_kunjungan_yang_dibatalkan_tidak_menghalangi_kunjungan_berikutnya(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $pertama = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku)->kunjungan;
        $this->service()->batal($this->petugas, $pertama);

        $this->travelTo('2026-12-21 08:05:00');
        $kedua = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::Belajar);

        $this->assertTrue($kedua->dicatat);
        $this->assertSame(2, Kunjungan::query()->count());
        $this->assertSame(1, Kunjungan::query()->whereNull('dibatalkan_pada')->count());
    }

    public function test_jendela_30_menit_memakai_waktu_bukan_pergantian_hari(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $this->travelTo('2026-12-21 23:50:00');
        $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $this->travelTo('2026-12-22 00:10:00');
        $hasil = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $this->assertFalse($hasil->dicatat, 'Jendela 30 menit memakai waktu, bukan pergantian hari.');
    }

    public function test_catat_dari_pilihan_nama_mengikuti_aturan_yang_sama(): void
    {
        $siswa = $this->siswaDiRombel();
        $ptk = Ptk::factory()->create();

        $hasilSiswa = $this->service()->catatDariPilihan($this->petugas, 'siswa:'.$siswa->getKey(), TujuanKunjungan::Lainnya);
        $hasilPtk = $this->service()->catatDariPilihan($this->petugas, 'ptk:'.$ptk->getKey(), TujuanKunjungan::MembacaBuku);
        $ulang = $this->service()->catatDariPilihan($this->petugas, 'siswa:'.$siswa->getKey(), TujuanKunjungan::Lainnya);

        $this->assertTrue($hasilSiswa->dicatat);
        $this->assertSame($this->rombel->getKey(), $hasilSiswa->kunjungan->refresh()->rombel_id);
        $this->assertTrue($hasilPtk->dicatat);
        $this->assertFalse($ulang->dicatat);
        $this->assertSame(2, Kunjungan::query()->count());
    }

    public function test_catat_dari_pilihan_menolak_kunci_rusak_orang_tidak_aktif_dan_bukan_petugas(): void
    {
        $keluar = $this->siswaDiRombel();
        $keluar->update(['status' => StatusSiswa::Lulus]);

        foreach (['', 'siswa', 'guru:1', 'siswa:abc', 'siswa:999999', 'siswa:'.$keluar->getKey()] as $kunci) {
            try {
                $this->service()->catatDariPilihan($this->petugas, $kunci, TujuanKunjungan::MembacaBuku);
                $this->fail("Seharusnya ditolak: {$kunci}");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('pengunjung', $exception->errors());
            }
        }

        $this->expectException(AuthorizationException::class);
        $this->service()->catatDariPilihan(Ptk::factory()->create()->user, 'ptk:'.Ptk::factory()->create()->getKey(), TujuanKunjungan::MembacaBuku);
    }

    public function test_pencarian_menemukan_siswa_aktif_menurut_nama_atau_nis_dan_ptk_aktif_serta_melewatkan_yang_nonaktif(): void
    {
        $siswa = $this->siswaDiRombel();
        $siswa->user->update(['name' => 'Budi Santoso']);
        $siswa->update(['nis' => '2026000555']);
        $keluar = $this->siswaDiRombel();
        $keluar->user->update(['name' => 'Budi Keluar']);
        $keluar->update(['status' => StatusSiswa::Keluar]);
        $ptk = Ptk::factory()->create();
        $ptk->user->update(['name' => 'Budiyati Guru']);
        $ptkPensiun = Ptk::factory()->create(['status' => StatusPtk::Pensiun]);
        $ptkPensiun->user->update(['name' => 'Budiman Pensiun']);
        $this->petugas->update(['name' => 'Petugas Perpustakaan']);

        $menurutNama = $this->service()->cariPengunjung($this->petugas, 'Budi');
        $menurutNis = $this->service()->cariPengunjung($this->petugas, '2026000555');

        $this->assertSame(['siswa:'.$siswa->getKey(), 'ptk:'.$ptk->getKey()], array_keys($menurutNama));
        $this->assertSame(['siswa:'.$siswa->getKey()], array_keys($menurutNis));
        $this->assertSame([], $this->service()->cariPengunjung($this->petugas, 'B'));
        $this->assertStringContainsString('Budi Santoso', $menurutNama['siswa:'.$siswa->getKey()]);

        $this->expectException(AuthorizationException::class);
        $this->service()->cariPengunjung(Ptk::factory()->create()->user, 'Budi');
    }

    public function test_batal_menandai_catatan_hari_ini_dan_mencatat_log_tanpa_menghapus_baris(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);
        $kunjungan = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku)->kunjungan;

        $this->travelTo('2026-12-21 09:00:00');
        $this->service()->batal($this->petugas, $kunjungan);

        $kunjungan->refresh();
        $this->assertSame('2026-12-21 09:00:00', $kunjungan->dibatalkan_pada?->format('Y-m-d H:i:s'));
        $this->assertSame($this->petugas->getKey(), $kunjungan->dibatalkan_oleh);
        $this->assertSame(1, Kunjungan::query()->count());

        $log = Activity::query()->where('event', AksiPerpustakaan::KunjunganDibatalkan->value)->firstOrFail();
        $this->assertSame('perpustakaan', $log->log_name);
        $this->assertSame($this->petugas->getKey(), $log->causer_id);
        $this->assertSame($kunjungan->getKey(), $log->subject_id);
        $this->assertSame($siswa->getKey(), $log->attribute_changes['attributes']['siswa_id']);
    }

    public function test_catat_mencatat_log_dengan_id_orang_tujuan_dan_waktu(): void
    {
        $siswa = $this->siswaDiRombel();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()]);

        $kunjungan = $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::PinjamKembali)->kunjungan;

        $log = Activity::query()->where('event', AksiPerpustakaan::KunjunganDicatat->value)->firstOrFail();
        $this->assertSame('perpustakaan', $log->log_name);
        $this->assertSame($this->petugas->getKey(), $log->causer_id);
        $this->assertSame($kunjungan->getKey(), $log->subject_id);
        $this->assertSame('pinjam_kembali', $log->attribute_changes['attributes']['tujuan']);
        $this->assertSame($siswa->getKey(), $log->attribute_changes['attributes']['siswa_id']);
        $this->assertSame('2026-12-21 08:00:00', $log->attribute_changes['attributes']['waktu']);
    }

    public function test_tap_yang_ditolak_karena_jeda_tidak_menulis_log_kedua(): void
    {
        $kartu = KartuPresensi::factory()->create(['siswa_id' => $this->siswaDiRombel()->getKey()]);
        $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);
        $this->service()->catatDariKartu($this->petugas, $kartu->kode, TujuanKunjungan::MembacaBuku);

        $this->assertSame(1, Activity::query()->where('event', AksiPerpustakaan::KunjunganDicatat->value)->count());
    }

    public function test_batal_ditolak_untuk_catatan_hari_lain_yang_sudah_batal_dan_bagi_bukan_petugas(): void
    {
        $kemarin = Kunjungan::factory()->create(['tanggal' => '2026-12-20', 'waktu' => '2026-12-20 09:00:00']);
        $sudahBatal = Kunjungan::factory()->dibatalkan()->create();
        $hariIni = Kunjungan::factory()->create();

        foreach ([$kemarin, $sudahBatal] as $baris) {
            try {
                $this->service()->batal($this->petugas, $baris);
                $this->fail('Seharusnya ditolak.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('kunjungan', $exception->errors());
            }
        }

        try {
            $this->service()->batal(Ptk::factory()->create()->user, $hariIni);
            $this->fail('Seharusnya ditolak.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNull($hariIni->refresh()->dibatalkan_pada);
        $this->assertNull($kemarin->refresh()->dibatalkan_pada);
    }

    public function test_daftar_hari_ini_hanya_memuat_catatan_hari_ini_yang_tidak_dibatalkan(): void
    {
        $hariIni = Kunjungan::factory()->create();
        Kunjungan::factory()->dibatalkan()->create();
        Kunjungan::factory()->create(['tanggal' => '2026-12-20', 'waktu' => '2026-12-20 09:00:00']);

        $ids = $this->service()->queryHariIni($this->petugas)->pluck('kunjungan_perpustakaan.id')->all();

        $this->assertSame([$hariIni->getKey()], $ids);

        $this->expectException(AuthorizationException::class);
        $this->service()->queryHariIni(Ptk::factory()->create()->user);
    }

    private function service(): KunjunganService
    {
        return app(KunjunganService::class);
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
}
