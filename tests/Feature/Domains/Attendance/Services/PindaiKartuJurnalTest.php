<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KodeKartu;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PertemuanGuru;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * PertemuanGuru::pesertaDariKartu: kartu yang dipindai guru di Isi jurnal,
 * dengan jadwal contoh JadwalMengajarContoh. Peserta X-A Matematika jam
 * ke-1–2: Andi, Budi, Citra.
 */
class PindaiKartuJurnalTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    /**
     * @var list<int>
     */
    private array $peserta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        $this->peserta = [$this->andi->id, $this->budi->id, $this->citra->id];
    }

    public function test_kartu_rfid_dan_qr_peserta_dikenali(): void
    {
        KartuPresensi::factory()->create(['siswa_id' => $this->budi->id, 'kode' => '1000000001']);
        $qr = KartuPresensi::factory()->create(['siswa_id' => $this->citra->id, 'jenis' => JenisKartu::Qr, 'kode' => KodeKartu::qrBaru()]);

        $this->assertSame(['id' => $this->budi->id, 'nama' => 'Budi'], $this->pertemuan()->pesertaDariKartu('1000000001', $this->peserta));
        $this->assertSame(['id' => $this->citra->id, 'nama' => 'Citra'], $this->pertemuan()->pesertaDariKartu($qr->kode, $this->peserta));
    }

    public function test_kartu_siswa_di_luar_pertemuan_ditolak_dengan_namanya(): void
    {
        KartuPresensi::factory()->create(['siswa_id' => $this->eka->id, 'kode' => '1000000005']);

        $this->assertDitolak('Kartu Eka bukan untuk peserta pertemuan ini.', '1000000005');
    }

    public function test_kode_tidak_dikenal_kartu_nonaktif_dan_kartu_guru_ditolak(): void
    {
        KartuPresensi::factory()->nonaktif()->create(['siswa_id' => $this->andi->id, 'kode' => '1000000002']);
        KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $this->hafida->id, 'kode' => '1000000003']);

        $this->assertDitolak('Kartu tidak dikenali.', '1000000004');
        $this->assertDitolak('Kartu tidak dikenali.', 'FFFF0000');
        $this->assertDitolak('Kartu ini sudah nonaktif.', '1000000002');
        $this->assertDitolak('Ini kartu guru atau staf, bukan kartu siswa.', '1000000003');
    }

    private function assertDitolak(string $pesan, string $kode): void
    {
        try {
            $this->pertemuan()->pesertaDariKartu($kode, $this->peserta);
            $this->fail("Tidak ditolak: {$pesan}");
        } catch (PelanggaranAturanPresensi $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    private function pertemuan(): PertemuanGuru
    {
        return app(PertemuanGuru::class);
    }
}
