<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\BarisDaftarUid;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\PendaftaranUid;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DaftarUidRombelTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    private TahunAjaran $tahunAjaran;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->petugas = User::factory()->operator()->create();
        $this->tahunAjaran = TahunAjaran::factory()->create(['status_aktif' => true]);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'A']);
    }

    public function test_pilihan_rombel_hanya_rombel_tahun_ajaran_aktif(): void
    {
        $rombelB = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']);
        Rombel::factory()->create(['tingkat' => Tingkat::X, 'penanda' => 'C']);

        $this->assertSame([$this->rombel->id => 'X-A', $rombelB->id => 'X-B'], $this->pendaftaran()->pilihanRombel());
    }

    public function test_daftar_rombel_hanya_siswa_aktif_urut_nama_lalu_nis_dengan_uid_dan_tanda_qr(): void
    {
        $citraNisBesar = $this->siswa('Citra', '2026000020');
        $citraNisKecil = $this->siswa('Citra', '2026000003');
        $ani = $this->siswa('Ani', '2026000050');
        $budi = $this->siswa('Budi', '2026000007');
        $this->siswa('Dewi Alumni', '2026000001', StatusSiswa::Lulus);
        $siswaRombelLain = $this->siswa('Eka', '2026000002', rombel: Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']));
        $this->kartu($ani, '0000000111');
        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $ani->id, 'jenis' => 'qr']);
        $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);
        $kartuLamaCitra = $this->kartu($citraNisKecil, '0000000222');
        $this->service()->nonaktifkan($this->petugas, $kartuLamaCitra, ['alasan' => 'hilang']);
        $this->kartu($citraNisBesar, '0000000333');
        $this->kartu($siswaRombelLain, '0000000444');

        $daftar = $this->pendaftaran()->daftarRombel($this->rombel->id);

        $this->assertSame([
            [$ani->id, 'Ani', '2026000050', '0000000111', true],
            [$budi->id, 'Budi', '2026000007', null, true],
            [$citraNisKecil->id, 'Citra', '2026000003', null, false],
            [$citraNisBesar->id, 'Citra', '2026000020', '0000000333', false],
        ], array_map(fn (BarisDaftarUid $baris): array => [$baris->siswaId, $baris->nama, $baris->nis, $baris->uidAktif, $baris->punyaQrAktif], $daftar));
    }

    public function test_siswa_aktif_berurut_memakai_urutan_yang_sama_dengan_daftar(): void
    {
        $citra = $this->siswa('Citra', '2026000020');
        $ani = $this->siswa('Ani', '2026000050');
        $this->siswa('Dewi Alumni', '2026000001', StatusSiswa::Keluar);

        $this->assertSame([$ani->id, $citra->id], $this->pendaftaran()->siswaAktifBerurut($this->rombel->id)->pluck('id')->all());
    }

    public function test_daftar_rombel_yang_bukan_rombel_tahun_ajaran_aktif_ditolak(): void
    {
        $rombelLain = Rombel::factory()->create(['tingkat' => Tingkat::X, 'penanda' => 'C']);

        try {
            $this->pendaftaran()->daftarRombel($rombelLain->id);
            $this->fail('Daftar rombel di luar tahun ajaran aktif diberikan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['rombel_id' => ['Rombel ini bukan rombel tahun ajaran aktif.']], $exception->errors());
        }
    }

    public function test_siswa_berikutnya_tanpa_uid_melompati_yang_sudah_punya_dan_null_di_akhir(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $budi = $this->siswa('Budi', '2026000011');
        $citra = $this->siswa('Citra', '2026000012');
        $dewi = $this->siswa('Dewi', '2026000013');
        $this->kartu($ani, '0000000111');
        $this->kartu($citra, '0000000222');

        $this->assertSame(
            [$budi->id, $dewi->id, $dewi->id, null],
            [
                $this->pendaftaran()->siswaBerikutnyaTanpaUid($this->rombel->id, $ani->id),
                $this->pendaftaran()->siswaBerikutnyaTanpaUid($this->rombel->id, $budi->id),
                $this->pendaftaran()->siswaBerikutnyaTanpaUid($this->rombel->id, $citra->id),
                $this->pendaftaran()->siswaBerikutnyaTanpaUid($this->rombel->id, $dewi->id),
            ],
        );
    }

    public function test_siswa_berikutnya_tidak_memutar_ke_awal_walau_ada_yang_belum_punya_uid_di_depan(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $budi = $this->siswa('Budi', '2026000011');
        $this->kartu($budi, '0000000111');

        $this->assertNull($this->pendaftaran()->siswaBerikutnyaTanpaUid($this->rombel->id, $budi->id));
        $this->assertSame($ani->id, $this->pendaftaran()->siswaBerikutnyaTanpaUid($this->rombel->id, 0));
    }

    public function test_pilih_dari_qr_aktif_mengembalikan_siswanya_dan_menerima_huruf_kecil_dan_spasi(): void
    {
        $budi = $this->siswa('Budi');
        $qr = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);

        $this->assertTrue($this->pendaftaran()->pilihDariQr(' '.strtolower($qr->kode)."\n")->is($budi));
        $this->assertTrue($this->pendaftaran()->pilihDariQr($qr->kode, $this->rombel->id)->is($budi));
    }

    public function test_pilih_dari_qr_tanpa_rombel_menerima_siswa_rombel_mana_pun(): void
    {
        $rombelLain = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']);
        $eka = $this->siswa('Eka', rombel: $rombelLain);
        $qr = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $eka->id, 'jenis' => 'qr']);

        $this->assertTrue($this->pendaftaran()->pilihDariQr($qr->kode)->is($eka));
    }

    public function test_pilih_dari_qr_menolak_bacaan_yang_bukan_qr_sistem(): void
    {
        $this->assertBacaanDitolak('0012345678', null, 'Bacaan ini bukan kode QR kartu sistem. Tempelkan stiker QR, bukan kartu RFID.');
        $this->assertBacaanDitolak('ABC', null, 'Bacaan ini bukan kode QR kartu sistem. Tempelkan stiker QR, bukan kartu RFID.');
    }

    public function test_pilih_dari_qr_menolak_qr_yang_tidak_dikenal(): void
    {
        $this->assertBacaanDitolak('0123456789ABCDEFGHJKMNPQRS', null, 'Kode QR ini tidak dikenal.');
    }

    public function test_pilih_dari_qr_menolak_stiker_lama_yang_sudah_nonaktif(): void
    {
        $budi = $this->siswa('Budi');
        $qr = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);
        $this->service()->nonaktifkan($this->petugas, $qr, ['alasan' => 'rusak']);

        $this->assertBacaanDitolak($qr->kode, null, 'Kode QR ini sudah tidak berlaku (stiker lama). Pakai stiker QR yang terbaru.');
    }

    public function test_pilih_dari_qr_menolak_kartu_milik_guru_atau_staf(): void
    {
        $ptk = Ptk::factory()->create(['user_id' => User::factory()->create(['name' => 'Hafida'])->id]);
        $qr = $this->service()->tambah($this->petugas, ['kelompok' => 'ptk', 'pemegang_id' => $ptk->id, 'jenis' => 'qr']);

        $this->assertBacaanDitolak($qr->kode, null, 'Kode QR ini milik guru/staf Hafida, bukan siswa.');
    }

    public function test_pilih_dari_qr_menolak_siswa_yang_tidak_aktif(): void
    {
        $alumni = $this->siswa('Citra', status: StatusSiswa::Lulus);
        $qr = KartuPresensi::factory()->create(['jenis' => 'qr', 'kode' => '0123456789ABCDEFGHJKMNPQRS', 'siswa_id' => $alumni->id]);

        $this->assertBacaanDitolak($qr->kode, null, 'Citra berstatus Lulus, jadi tidak bisa dipilih.');
    }

    public function test_pilih_dari_qr_dengan_rombel_menolak_siswa_dari_rombel_lain(): void
    {
        $rombelLain = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']);
        $eka = $this->siswa('Eka', rombel: $rombelLain);
        $qr = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $eka->id, 'jenis' => 'qr']);

        $this->assertBacaanDitolak($qr->kode, $this->rombel->id, 'Eka bukan anggota rombel X-A.');
    }

    public function test_cari_pemegang_siswa_bisa_dibatasi_pada_satu_rombel(): void
    {
        $rombelLain = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']);
        $budi = $this->siswa('Budi Santoso', '2026000007');
        $budiLain = $this->siswa('Budi Lain', '2026000008', rombel: $rombelLain);

        $this->assertSame([$budiLain->id, $budi->id], array_keys($this->service()->cariPemegang(KelompokPresensi::Siswa, 'budi')));
        $this->assertSame([$budi->id => 'Budi Santoso (NIS 2026000007)'], $this->service()->cariPemegang(KelompokPresensi::Siswa, 'budi', rombelId: $this->rombel->id));
        $this->assertSame([$budiLain->id => 'Budi Lain (NIS 2026000008)'], $this->service()->cariPemegang(KelompokPresensi::Siswa, 'budi', rombelId: $rombelLain->id));
    }

    private function assertBacaanDitolak(string $bacaan, ?int $rombelId, string $pesan): void
    {
        try {
            $this->pendaftaran()->pilihDariQr($bacaan, $rombelId);
            $this->fail('Bacaan QR yang tidak sah dipilih.');
        } catch (ValidationException $exception) {
            $this->assertSame(['bacaan' => [$pesan]], $exception->errors());
        }
    }

    private function siswa(string $nama, ?string $nis = null, StatusSiswa $status = StatusSiswa::Aktif, ?Rombel $rombel = null): Siswa
    {
        $siswa = Siswa::factory()->create(array_filter(['user_id' => User::factory()->create(['name' => $nama])->id, 'status' => $status, 'nis' => $nis], fn (mixed $nilai): bool => $nilai !== null));
        PenempatanRombel::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => ($rombel ?? $this->rombel)->id]);

        return $siswa;
    }

    private function kartu(Siswa $siswa, string $uid): KartuPresensi
    {
        return KartuPresensi::factory()->create(['kode' => $uid, 'siswa_id' => $siswa->id]);
    }

    private function pendaftaran(): PendaftaranUid
    {
        return app(PendaftaranUid::class);
    }

    private function service(): KartuPresensiService
    {
        return app(KartuPresensiService::class);
    }
}
