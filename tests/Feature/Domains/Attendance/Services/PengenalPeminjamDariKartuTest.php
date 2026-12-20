<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KodeKartu;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Services\PengenalPeminjam;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Kontrak PengenalPeminjam diisi Attendance: kartu aktif milik siswa atau
 * PTK aktif dikenali; kartu tidak dikenal, kartu nonaktif, dan pemegang
 * yang tidak aktif ditolak dengan pesan berbahasa Indonesia.
 */
class PengenalPeminjamDariKartuTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_kontrak_diikat_ke_pengisi_attendance(): void
    {
        $this->assertSame('App\\Domains\\Attendance\\Services\\PengenalPeminjamDariKartu', $this->pengenal()::class);
    }

    public function test_kartu_rfid_aktif_siswa_aktif_dikenali_sebagai_siswa(): void
    {
        $kartu = KartuPresensi::factory()->create();

        $hasil = $this->pengenal()->kenali($kartu->kode);

        $this->assertTrue($hasil->diterima());
        $this->assertSame($kartu->siswa_id, $hasil->siswa?->getKey());
        $this->assertNull($hasil->ptk);
        $this->assertNull($hasil->pesanPenolakan);
    }

    public function test_kartu_aktif_ptk_aktif_dikenali_sebagai_ptk(): void
    {
        $ptk = Ptk::factory()->create();
        $kartu = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->getKey()]);

        $hasil = $this->pengenal()->kenali($kartu->kode);

        $this->assertTrue($hasil->diterima());
        $this->assertSame($ptk->getKey(), $hasil->ptk?->getKey());
        $this->assertNull($hasil->siswa);
    }

    public function test_kode_qr_aktif_dikenali(): void
    {
        $kartu = KartuPresensi::factory()->create(['jenis' => JenisKartu::Qr, 'kode' => KodeKartu::qrBaru()]);

        $hasil = $this->pengenal()->kenali($kartu->kode);

        $this->assertSame($kartu->siswa_id, $hasil->siswa?->getKey());
    }

    public function test_kode_tidak_dikenal_ditolak(): void
    {
        $hasil = $this->pengenal()->kenali('0000000001');

        $this->assertFalse($hasil->diterima());
        $this->assertSame('Kartu tidak dikenal.', $hasil->pesanPenolakan);
        $this->assertNull($hasil->siswa);
        $this->assertNull($hasil->ptk);
    }

    public function test_bacaan_yang_bukan_kode_ditolak_sebagai_tidak_dikenal(): void
    {
        $this->assertSame('Kartu tidak dikenal.', $this->pengenal()->kenali('bukan kode')->pesanPenolakan);
        $this->assertSame('Kartu tidak dikenal.', $this->pengenal()->kenali('')->pesanPenolakan);
    }

    public function test_kartu_nonaktif_ditolak_walau_pemegangnya_aktif(): void
    {
        $kartu = KartuPresensi::factory()->nonaktif()->create();

        $hasil = $this->pengenal()->kenali($kartu->kode);

        $this->assertFalse($hasil->diterima());
        $this->assertSame('Kartu ini sudah dinonaktifkan.', $hasil->pesanPenolakan);
        $this->assertNull($hasil->siswa);
    }

    public function test_kartu_aktif_didahulukan_atas_kartu_nonaktif_berkode_sama(): void
    {
        $lama = KartuPresensi::factory()->nonaktif()->create();
        $baru = KartuPresensi::factory()->create(['kode' => $lama->kode]);

        $hasil = $this->pengenal()->kenali($lama->kode);

        $this->assertSame($baru->siswa_id, $hasil->siswa?->getKey());
    }

    public function test_pemegang_siswa_yang_sudah_keluar_ditolak(): void
    {
        foreach ([StatusSiswa::Lulus, StatusSiswa::MutasiKeluar, StatusSiswa::Keluar] as $status) {
            $kartu = KartuPresensi::factory()->for(Siswa::factory()->state(['status' => $status]))->create();

            $hasil = $this->pengenal()->kenali($kartu->kode);

            $this->assertSame('Pemilik kartu tidak berstatus aktif.', $hasil->pesanPenolakan, $status->value);
            $this->assertNull($hasil->siswa);
        }
    }

    public function test_pemegang_siswa_dengan_akun_nonaktif_ditolak(): void
    {
        $kartu = KartuPresensi::factory()->create();
        $kartu->siswa->user->update(['status_aktif' => false]);

        $this->assertSame('Pemilik kartu tidak berstatus aktif.', $this->pengenal()->kenali($kartu->kode)->pesanPenolakan);
    }

    public function test_pemegang_ptk_yang_tidak_aktif_atau_akunnya_nonaktif_ditolak(): void
    {
        $pensiun = Ptk::factory()->create(['status' => StatusPtk::Pensiun]);
        $kartuPensiun = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $pensiun->getKey()]);

        $akunMati = Ptk::factory()->create();
        $akunMati->user->update(['status_aktif' => false]);
        $kartuAkunMati = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $akunMati->getKey()]);

        foreach ([$kartuPensiun, $kartuAkunMati] as $kartu) {
            $hasil = $this->pengenal()->kenali($kartu->kode);

            $this->assertSame('Pemilik kartu tidak berstatus aktif.', $hasil->pesanPenolakan);
            $this->assertNull($hasil->ptk);
        }
    }

    private function pengenal(): PengenalPeminjam
    {
        return app(PengenalPeminjam::class);
    }
}
