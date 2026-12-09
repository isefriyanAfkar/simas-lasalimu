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
        KartuPresensi::factory()->create(['siswa_id' => $this->budi->id, 'kode' => 'A1B2C3D4']);
        $qr = KartuPresensi::factory()->create(['siswa_id' => $this->citra->id, 'jenis' => JenisKartu::Qr, 'kode' => KodeKartu::qrBaru()]);

        $this->assertSame(['id' => $this->budi->id, 'nama' => 'Budi'], $this->pertemuan()->pesertaDariKartu('A1B2C3D4', $this->peserta));
        $this->assertSame(['id' => $this->citra->id, 'nama' => 'Citra'], $this->pertemuan()->pesertaDariKartu($qr->kode, $this->peserta));
    }

    public function test_kartu_siswa_di_luar_pertemuan_ditolak_dengan_namanya(): void
    {
        KartuPresensi::factory()->create(['siswa_id' => $this->eka->id, 'kode' => 'E1E2E3E4']);

        $this->assertDitolak('Kartu Eka bukan untuk peserta pertemuan ini.', 'E1E2E3E4');
    }

    public function test_kode_tidak_dikenal_kartu_nonaktif_dan_kartu_guru_ditolak(): void
    {
        KartuPresensi::factory()->nonaktif()->create(['siswa_id' => $this->andi->id, 'kode' => 'B1B2B3B4']);
        KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $this->hafida->id, 'kode' => 'C1C2C3C4']);

        $this->assertDitolak('Kartu tidak dikenali.', 'FFFF0000');
        $this->assertDitolak('Kartu ini sudah nonaktif.', 'B1B2B3B4');
        $this->assertDitolak('Ini kartu guru atau staf, bukan kartu siswa.', 'C1C2C3C4');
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
