<?php

namespace Tests\Feature\Domains\Attendance;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;

/**
 * Jadwal contoh untuk test jurnal mengajar. Hari ini Senin 7 Desember 2026
 * pukul 07.10, Ganjil 2026/2027. Pola Reguler Senin–Jumat: jam ke-1 07.00,
 * ke-2 07.45, ke-3 08.30, ke-4 09.15–10.00, istirahat, ke-5 10.15, ke-6
 * 11.00–11.45.
 *
 * Roster Senin: X-A Matematika jam 1–2 (Hafida dan Darto, team teaching),
 * X-B Matematika jam 3 (Hafida), X-B BK jam 5 (Sari, mapel layanan), X-A P5
 * jam 4 (Darto, mapel kegiatan), kelompok PJOK 1 jam 6 (Sari).
 *
 * Siswa: X-A Andi, Budi, Citra, dan Dodi (sudah keluar); X-B Eka. Kelompok
 * PJOK 1 beranggotakan Andi dan Eka.
 */
trait JadwalMengajarContoh
{
    private Semester $ganjil;

    private User $operator;

    private Rombel $xa;

    private Rombel $xb;

    private MataPelajaran $mtk;

    private KelompokMapelPilihan $pjok;

    private Ptk $hafida;

    private Ptk $darto;

    private Ptk $sari;

    private Siswa $andi;

    private Siswa $budi;

    private Siswa $citra;

    private Siswa $dodi;

    private Siswa $eka;

    private function siapkanJadwalMengajar(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 07:10:00', 'Asia/Jakarta'));
        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->xb = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);
        $this->mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $bk = MataPelajaran::factory()->create(['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'jenis' => JenisMapel::Layanan]);
        $p5 = MataPelajaran::factory()->create(['kode' => 'P5', 'nama' => 'Projek Penguatan Profil', 'jenis' => JenisMapel::Kegiatan]);
        $this->hafida = $this->guruContoh('Hafida');
        $this->darto = $this->guruContoh('Darto');
        $this->sari = $this->guruContoh('Sari');
        $this->pjok = KelompokMapelPilihan::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tingkat' => Tingkat::X,
            'mata_pelajaran_id' => MataPelajaran::factory()->pilihan()->create(['kode' => 'PJOK', 'nama' => 'Pendidikan Jasmani'])->id,
            'nama' => 'PJOK 1',
            'nomor' => 1,
            'ptk_id' => $this->sari->id,
            'jp' => 1,
        ]);

        $this->andi = $this->siswaContoh('Andi', $this->xa);
        $this->budi = $this->siswaContoh('Budi', $this->xa);
        $this->citra = $this->siswaContoh('Citra', $this->xa);
        $this->dodi = $this->siswaContoh('Dodi', $this->xa, StatusSiswa::Keluar);
        $this->eka = $this->siswaContoh('Eka', $this->xb);

        foreach ([$this->andi, $this->eka] as $anggota) {
            AnggotaKelompokMapelPilihan::factory()->create(['kelompok_id' => $this->pjok->id, 'siswa_id' => $anggota->id]);
        }

        $reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'pelajaran', 'mulai' => '08:30', 'selesai' => '09:15'],
            ['jenis' => 'pelajaran', 'mulai' => '09:15', 'selesai' => '10:00'],
            ['jenis' => 'istirahat', 'mulai' => '10:00', 'selesai' => '10:15'],
            ['jenis' => 'pelajaran', 'mulai' => '10:15', 'selesai' => '11:00'],
            ['jenis' => 'pelajaran', 'mulai' => '11:00', 'selesai' => '11:45'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }

        $mtkXaHafida = $this->penugasanContoh($this->xa, $this->mtk, $this->hafida);
        $mtkXaDarto = $this->penugasanContoh($this->xa, $this->mtk, $this->darto);
        $mtkXb = $this->penugasanContoh($this->xb, $this->mtk, $this->hafida);
        $bkXb = $this->penugasanContoh($this->xb, $bk, $this->sari);
        $p5Xa = $this->penugasanContoh($this->xa, $p5, $this->darto);
        $versi = VersiRoster::factory()->terbit('2026-12-07')->create(['semester_id' => $this->ganjil->id]);

        foreach ([
            [1, $mtkXaHafida], [2, $mtkXaHafida], [1, $mtkXaDarto], [2, $mtkXaDarto],
            [3, $mtkXb], [4, $p5Xa], [5, $bkXb], [6, $this->pjok],
        ] as [$jamKe, $sumber]) {
            EntriRoster::factory()->create([
                'versi_roster_id' => $versi->id,
                'hari' => Hari::Senin,
                'jam_ke' => $jamKe,
                'penugasan_mengajar_id' => $sumber instanceof PenugasanMengajar ? $sumber->id : null,
                'kelompok_mapel_pilihan_id' => $sumber instanceof KelompokMapelPilihan ? $sumber->id : null,
            ]);
        }
    }

    /**
     * Blok guru hari ini yang dimulai di jam ke-$jamKe.
     */
    private function blokContoh(Ptk $guru, int $jamKe): BlokPertemuan
    {
        foreach (app(PertemuanGuru::class)->hariIni($guru)->blok as $blok) {
            if ($blok->jamMulaiKe === $jamKe) {
                return $blok;
            }
        }

        $this->fail("Tidak ada blok jam ke-{$jamKe} untuk guru ini.");
    }

    private function guruContoh(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create();
    }

    private function siswaContoh(string $nama, Rombel $rombel, StatusSiswa $status = StatusSiswa::Aktif): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create(['status' => $status]);
        PenempatanRombel::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => $rombel->id]);

        return $siswa;
    }

    private function penugasanContoh(Rombel $rombel, MataPelajaran $mapel, Ptk $ptk): PenugasanMengajar
    {
        return PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => 4,
        ]);
    }
}
