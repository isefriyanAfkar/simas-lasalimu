<?php

namespace Tests\Feature\Domains\Kesiswaan;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Services\PoinService;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\AturanPoinSeeder;
use Database\Seeders\PeranDanIzinSeeder;

/**
 * Data contoh untuk test poin: tahun ajaran 2026/2027 aktif dengan semester
 * ganjil aktif (13 Juli sampai 31 Desember 2026), sebuah rombel, seorang
 * siswa yang ditempatkan di sana, dan hari ini 26 November 2026.
 */
trait PoinContoh
{
    private User $pelaku;

    private TahunAjaran $tahunAjaran;

    private Semester $semester;

    private Rombel $rombel;

    private Siswa $siswa;

    private function siapkanPoin(): void
    {
        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $this->seed(AturanPoinSeeder::class);
        $this->pelaku = User::factory()->create();
        $this->tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26', 'status_aktif' => true]);
        $this->semester = Semester::factory()->for($this->tahunAjaran)->create(['status_aktif' => true]);
        $this->rombel = Rombel::factory()->for($this->tahunAjaran)->create();
        $this->siswa = $this->siswaBaru();
    }

    private function siswaBaru(): Siswa
    {
        $siswa = Siswa::factory()->create();
        PenempatanRombel::factory()->for($siswa)->for($this->rombel)->create();

        return $siswa;
    }

    private function aturan(string $kode): AturanPoin
    {
        return AturanPoin::query()->where('kode', $kode)->firstOrFail();
    }

    private function service(): PoinService
    {
        return app(PoinService::class);
    }

    /**
     * Akun guru biasa: guru aktif tanpa jabatan apa pun.
     */
    private function akunGuru(): User
    {
        $ptk = Ptk::factory()->create();

        return $ptk->user;
    }

    /**
     * Akun guru BK: guru dengan penugasan mapel berlayanan BK di semester aktif.
     */
    private function akunGuruBk(): User
    {
        $akun = $this->akunGuru();
        $mapel = MataPelajaran::query()->where('kode', 'BK')->first()
            ?? MataPelajaran::factory()->create(['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'layanan' => LayananMapel::Bk]);
        $rombelBk = Rombel::factory()->for($this->tahunAjaran)->create(['tingkat' => Tingkat::XI]);

        PenugasanMengajar::factory()->create([
            'semester_id' => $this->semester->id,
            'rombel_id' => $rombelBk->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $akun->ptk->id,
            'jp' => 2,
        ]);

        return $akun;
    }
}
