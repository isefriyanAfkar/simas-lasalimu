<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\StatusPeriksaKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\PemeriksaKartu;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PemeriksaKartuTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $petugas;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->petugas = User::factory()->operator()->create();
        $tahunAjaran = TahunAjaran::factory()->create(['status_aktif' => true]);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'A']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_kartu_rfid_aktif_siswa_menampilkan_nama_rombel_status_dan_foto(): void
    {
        $siswa = $this->siswa('Budi Santoso', 'foto/pengguna/budi.jpg');
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $siswa->id]);

        $hasil = $this->pemeriksa()->periksa("0012345678\r\n");

        $this->assertSame(StatusPeriksaKartu::Aktif, $hasil->status);
        $this->assertSame([JenisKartu::Rfid, '0012345678', 'Budi Santoso', 'foto/pengguna/budi.jpg', 'rombel X-A', 'Aktif'], [$hasil->jenis, $hasil->kodeTampil, $hasil->namaPemilik, $hasil->pathFoto, $hasil->keteranganPemilik, $hasil->statusPemilik]);
        $this->assertSame([null, null, null], [$hasil->alasanTidakSah, $hasil->alasanNonaktif, $hasil->dinonaktifkanPada]);
    }

    public function test_kartu_aktif_membawa_id_akun_pemilik_untuk_tautan_foto_siswa_maupun_guru(): void
    {
        $siswa = $this->siswa('Budi Santoso', 'foto/pengguna/budi.jpg');
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $siswa->id]);
        $ptk = Ptk::factory()->create(['user_id' => User::factory()->create(['name' => 'Hafida'])->id]);
        KartuPresensi::factory()->create(['kode' => '0087654321', 'siswa_id' => null, 'ptk_id' => $ptk->id]);

        $this->assertSame($siswa->user_id, $this->pemeriksa()->periksa('0012345678')->userId);
        $this->assertSame($ptk->user_id, $this->pemeriksa()->periksa('0087654321')->userId);
        $this->assertNull($this->pemeriksa()->periksa('0099999999')->userId);
    }

    public function test_siswa_tanpa_foto_dan_tanpa_rombel_dilaporkan_apa_adanya(): void
    {
        $siswa = Siswa::factory()->create(['user_id' => User::factory()->create(['name' => 'Citra Lestari'])->id]);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $siswa->id]);

        $hasil = $this->pemeriksa()->periksa('0012345678');

        $this->assertSame([null, 'belum punya rombel di tahun ajaran aktif'], [$hasil->pathFoto, $hasil->keteranganPemilik]);
    }

    public function test_kartu_rfid_aktif_guru_menampilkan_nama_lengkap_dan_keterangan_guru_atau_staf(): void
    {
        $ptk = Ptk::factory()->create(['user_id' => User::factory()->create(['name' => 'Hafida'])->id, 'gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.']);
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => null, 'ptk_id' => $ptk->id]);

        $hasil = $this->pemeriksa()->periksa('0012345678');

        $this->assertSame(StatusPeriksaKartu::Aktif, $hasil->status);
        $this->assertSame(['Dra. Hafida, S.Pd.', 'Guru', 'Aktif', null], [$hasil->namaPemilik, $hasil->keteranganPemilik, $hasil->statusPemilik, $hasil->pathFoto]);
    }

    public function test_kartu_qr_aktif_dikenali_dan_kodenya_tersamar(): void
    {
        $siswa = $this->siswa('Budi Santoso');
        $qr = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $siswa->id, 'jenis' => 'qr']);

        $hasil = $this->pemeriksa()->periksa(' '.strtolower($qr->kode)."\n");

        $this->assertSame(StatusPeriksaKartu::Aktif, $hasil->status);
        $this->assertSame([JenisKartu::Qr, '****'.substr($qr->kode, -4), 'Budi Santoso'], [$hasil->jenis, $hasil->kodeTampil, $hasil->namaPemilik]);
        $this->assertStringNotContainsString($qr->kode, (string) json_encode($hasil));
    }

    public function test_kartu_nonaktif_menampilkan_pemilik_terakhir_alasan_dan_tanggal(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 08:00:00', 'Asia/Makassar'));
        $siswa = $this->siswa('Budi Santoso');
        $kartu = KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $siswa->id]);
        $this->service()->nonaktifkan($this->petugas, $kartu, ['alasan' => 'hilang']);

        $hasil = $this->pemeriksa()->periksa('0012345678');

        $this->assertSame(StatusPeriksaKartu::Nonaktif, $hasil->status);
        $this->assertSame([JenisKartu::Rfid, '0012345678', 'Budi Santoso', 'rombel X-A', 'Aktif', AlasanNonaktifKartu::Hilang, '2026-12-10 08:00:00'], [$hasil->jenis, $hasil->kodeTampil, $hasil->namaPemilik, $hasil->keteranganPemilik, $hasil->statusPemilik, $hasil->alasanNonaktif, $hasil->dinonaktifkanPada?->format('Y-m-d H:i:s')]);
    }

    public function test_kartu_nonaktif_karena_lulus_menampilkan_status_pemilik_sekarang(): void
    {
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        KartuPresensi::factory()->nonaktif()->create(['kode' => '0012345678', 'siswa_id' => $alumni->id, 'alasan_nonaktif' => AlasanNonaktifKartu::Lulus]);

        $hasil = $this->pemeriksa()->periksa('0012345678');

        $this->assertSame([StatusPeriksaKartu::Nonaktif, AlasanNonaktifKartu::Lulus, 'Lulus'], [$hasil->status, $hasil->alasanNonaktif, $hasil->statusPemilik]);
    }

    public function test_uid_yang_dipakai_ulang_menampilkan_kartu_aktifnya_bukan_yang_lama(): void
    {
        $lama = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        KartuPresensi::factory()->nonaktif()->create(['kode' => '0012345678', 'siswa_id' => $lama->id]);
        $baru = $this->siswa('Budi Santoso');
        KartuPresensi::factory()->create(['kode' => '0012345678', 'siswa_id' => $baru->id]);

        $hasil = $this->pemeriksa()->periksa('0012345678');

        $this->assertSame([StatusPeriksaKartu::Aktif, 'Budi Santoso'], [$hasil->status, $hasil->namaPemilik]);
    }

    public function test_uid_dan_qr_yang_tidak_terdaftar_dilaporkan_dengan_kode_yang_dibaca(): void
    {
        $uid = $this->pemeriksa()->periksa("0099999999\n");
        $qr = $this->pemeriksa()->periksa('0123456789abcdefghjkmnpqrs');

        $this->assertSame([StatusPeriksaKartu::TidakTerdaftar, '0099999999', null], [$uid->status, $uid->kodeDibaca, $uid->namaPemilik]);
        $this->assertSame([StatusPeriksaKartu::TidakTerdaftar, '0123456789ABCDEFGHJKMNPQRS'], [$qr->status, $qr->kodeDibaca]);
    }

    public function test_bacaan_tak_sah_dilaporkan_dengan_alasan_uid(): void
    {
        $heksadesimal = $this->pemeriksa()->periksa('00BC614E');
        $pendek = $this->pemeriksa()->periksa('12345678');
        $kosong = $this->pemeriksa()->periksa('  ');

        $this->assertSame([StatusPeriksaKartu::TidakSah, '00BC614E', null], [$heksadesimal->status, $heksadesimal->bacaan, $heksadesimal->kodeDibaca]);
        $this->assertSame('UID hanya boleh berisi angka 0–9. Bacaan heksadesimal (berisi huruf A–F) ditolak; atur pembaca agar mengetik 10 angka desimal.', $heksadesimal->alasanTidakSah);
        $this->assertSame([StatusPeriksaKartu::TidakSah, 'UID harus tepat 10 angka, bacaan ini 8 angka.'], [$pendek->status, $pendek->alasanTidakSah]);
        $this->assertSame([StatusPeriksaKartu::TidakSah, 'Bacaan kartu kosong. Tempelkan kartu ke pembaca.'], [$kosong->status, $kosong->alasanTidakSah]);
    }

    private function siswa(string $nama, ?string $foto = null, StatusSiswa $status = StatusSiswa::Aktif): Siswa
    {
        $siswa = Siswa::factory()->create(['user_id' => User::factory()->create(['name' => $nama, 'foto' => $foto])->id, 'status' => $status]);
        PenempatanRombel::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => $this->rombel->id]);

        return $siswa;
    }

    private function pemeriksa(): PemeriksaKartu
    {
        return app(PemeriksaKartu::class);
    }

    private function service(): KartuPresensiService
    {
        return app(KartuPresensiService::class);
    }
}
