<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PertemuanGuru: blok mengajar seorang guru pada satu tanggal. Hari ini
 * Senin 7 Desember 2026, Ganjil 2026/2027. Pola Reguler Senin–Jumat: jam
 * ke-1 07.00, ke-2 07.45, ke-3 08.30, ke-4 09.15–10.00, istirahat, ke-5
 * 10.15, ke-6 11.00–11.45. Periode Ujian 21–25 Desember memakai pola
 * Pendek (3 jam, 07.00–08.30); Rabu 16 Desember libur "Libur Semester".
 *
 * Roster (mulai 7 Desember), Senin: X-A Matematika jam 1–2 oleh Hafida dan
 * Darto (team teaching), X-A Matematika jam 4–5 (melewati istirahat), X-B
 * Matematika jam 3 (Hafida), kelompok PJOK 1 jam 6 (Sari); Rabu: X-A
 * Matematika jam 1.
 */
class PertemuanGuruTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Semester $ganjil;

    private Ptk $hafida;

    private Ptk $darto;

    private Ptk $sari;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $xb = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);
        $mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->hafida = $this->guru('Hafida');
        $this->darto = $this->guru('Darto');
        $this->sari = $this->guru('Sari');
        $mtkXaHafida = $this->penugasan($xa, $mtk, $this->hafida);
        $mtkXaDarto = $this->penugasan($xa, $mtk, $this->darto);
        $mtkXb = $this->penugasan($xb, $mtk, $this->hafida);
        $pjok = KelompokMapelPilihan::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tingkat' => Tingkat::X,
            'mata_pelajaran_id' => MataPelajaran::factory()->pilihan()->create(['kode' => 'PJOK', 'nama' => 'Pendidikan Jasmani'])->id,
            'nama' => 'PJOK 1',
            'nomor' => 1,
            'ptk_id' => $this->sari->id,
            'jp' => 1,
        ]);

        $reguler = app(PolaJamService::class)->buat($operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'pelajaran', 'mulai' => '08:30', 'selesai' => '09:15'],
            ['jenis' => 'pelajaran', 'mulai' => '09:15', 'selesai' => '10:00'],
            ['jenis' => 'istirahat', 'mulai' => '10:00', 'selesai' => '10:15'],
            ['jenis' => 'pelajaran', 'mulai' => '10:15', 'selesai' => '11:00'],
            ['jenis' => 'pelajaran', 'mulai' => '11:00', 'selesai' => '11:45'],
        ]]);
        $pendek = app(PolaJamService::class)->buat($operator, ['nama' => 'Pendek', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:30'],
            ['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '08:00'],
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:30'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }

        $ujian = PeriodeKhusus::query()->create(['nama' => 'Ujian', 'tanggal_mulai' => '2026-12-21', 'tanggal_selesai' => '2026-12-25']);

        foreach (Hari::cases() as $hari) {
            HariPeriodeKhusus::query()->create(['periode_khusus_id' => $ujian->id, 'hari' => $hari, 'pola_jam_id' => $hari->value <= 5 ? $pendek->id : null]);
        }

        HariLibur::factory()->create(['nama' => 'Libur Semester', 'tanggal_mulai' => '2026-12-16', 'tanggal_selesai' => '2026-12-16', 'kelompok' => null]);

        $versi = VersiRoster::factory()->terbit('2026-12-07')->create(['semester_id' => $this->ganjil->id]);

        foreach ([
            [Hari::Senin, 1, $mtkXaHafida], [Hari::Senin, 2, $mtkXaHafida],
            [Hari::Senin, 1, $mtkXaDarto], [Hari::Senin, 2, $mtkXaDarto],
            [Hari::Senin, 3, $mtkXb],
            [Hari::Senin, 4, $mtkXaHafida], [Hari::Senin, 5, $mtkXaHafida],
            [Hari::Senin, 6, $pjok],
            [Hari::Rabu, 1, $mtkXaHafida],
        ] as [$hari, $jamKe, $sumber]) {
            EntriRoster::factory()->create([
                'versi_roster_id' => $versi->id,
                'hari' => $hari,
                'jam_ke' => $jamKe,
                'penugasan_mengajar_id' => $sumber instanceof PenugasanMengajar ? $sumber->id : null,
                'kelompok_mapel_pilihan_id' => $sumber instanceof KelompokMapelPilihan ? $sumber->id : null,
            ]);
        }
    }

    /**
     * Jam ke- berurutan untuk rombel dan mapel yang sama menjadi satu blok,
     * juga kalau melewati istirahat; rombel lain atau jam yang terputus
     * menjadi blok sendiri. Team teaching menjadi satu blok dengan kedua
     * gurunya, untuk kedua guru.
     */
    public function test_jam_berurutan_dan_team_teaching_menjadi_satu_blok(): void
    {
        $this->assertSame([
            ['Jam ke-1–2', '07.00–08.30', 'X-A · Matematika', ['Darto', 'Hafida']],
            ['Jam ke-3', '08.30–09.15', 'X-B · Matematika', ['Hafida']],
            ['Jam ke-4–5', '09.15–11.00', 'X-A · Matematika', ['Hafida']],
        ], $this->ringkas($this->pertemuan()->pada($this->hafida, '2026-12-07')->blok));

        $this->assertSame([
            ['Jam ke-1–2', '07.00–08.30', 'X-A · Matematika', ['Darto', 'Hafida']],
        ], $this->ringkas($this->pertemuan()->pada($this->darto, '2026-12-07')->blok));

        $blok = $this->pertemuan()->pada($this->darto, '2026-12-07')->blok[0];
        $this->assertCount(2, $blok->penugasan);
        $this->assertSame('2026-12-07T08:30:00+07:00', $blok->selesaiPada->toIso8601String());
    }

    /**
     * Jam berurutan untuk rombel dan mapel yang sama tetapi dengan guru yang
     * berganti (mapel dibagi dua guru) bukan team teaching: setiap guru
     * mendapat bloknya sendiri.
     */
    public function test_jam_berurutan_dengan_guru_berganti_menjadi_blok_terpisah(): void
    {
        $xb = Rombel::query()->where('penanda', 'B')->sole();
        $mtk = MataPelajaran::query()->where('kode', 'MTK')->sole();
        EntriRoster::factory()->create([
            'versi_roster_id' => VersiRoster::query()->sole()->id,
            'hari' => Hari::Senin,
            'jam_ke' => 4,
            'penugasan_mengajar_id' => $this->penugasan($xb, $mtk, $this->darto)->id,
        ]);

        $this->assertSame([
            ['Jam ke-1–2', '07.00–08.30', 'X-A · Matematika', ['Darto', 'Hafida']],
            ['Jam ke-3', '08.30–09.15', 'X-B · Matematika', ['Hafida']],
            ['Jam ke-4–5', '09.15–11.00', 'X-A · Matematika', ['Hafida']],
        ], $this->ringkas($this->pertemuan()->pada($this->hafida, '2026-12-07')->blok));
        $this->assertSame([
            ['Jam ke-1–2', '07.00–08.30', 'X-A · Matematika', ['Darto', 'Hafida']],
            ['Jam ke-4', '09.15–10.00', 'X-B · Matematika', ['Darto']],
        ], $this->ringkas($this->pertemuan()->pada($this->darto, '2026-12-07')->blok));
    }

    public function test_kelompok_menjadi_blok_dengan_kelompoknya(): void
    {
        $blok = $this->pertemuan()->pada($this->sari, '2026-12-07')->blok;

        $this->assertSame([['Jam ke-6', '11.00–11.45', 'Kelompok PJOK 1 · Pendidikan Jasmani', ['Sari']]], $this->ringkas($blok));
        $this->assertNull($blok[0]->rombel);
        $this->assertSame([], $blok[0]->penugasan);
    }

    public function test_hari_libur_tanpa_blok_dengan_nama_liburnya(): void
    {
        $hari = $this->pertemuan()->pada($this->hafida, '2026-12-16');

        $this->assertSame([], $hari->blok);
        $this->assertSame('Libur Semester', $hari->libur);
        $this->assertNull($hari->sekarang);
        $this->assertNull($this->pertemuan()->pada($this->hafida, '2026-12-09')->libur);
    }

    public function test_periode_khusus_memakai_jamnya(): void
    {
        $this->assertSame([['Jam ke-1', '07.00–07.30', 'X-A · Matematika', ['Hafida']]], $this->ringkas($this->pertemuan()->pada($this->hafida, '2026-12-23')->blok));
    }

    /**
     * Blok "sekarang": yang sedang berlangsung; sebelum blok pertama, blok
     * berikutnya; sesudah blok terakhir, blok terakhir.
     *
     * @return array<string, array{string, int}>
     */
    public static function jamSekarang(): array
    {
        return [
            'sebelum mulai' => ['06:30:00', 0],
            'di jam ke-2' => ['08:00:00', 0],
            'di jam ke-3' => ['08:40:00', 1],
            'tepat jam ke-4 mulai' => ['09:15:00', 2],
            'di istirahat' => ['10:05:00', 2],
            'sesudah semua' => ['12:00:00', 2],
        ];
    }

    #[DataProvider('jamSekarang')]
    public function test_blok_sekarang_menurut_jam_sekolah(string $jam, int $sekarang): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-07 {$jam}", 'Asia/Jakarta'));

        $hari = $this->pertemuan()->hariIni($this->hafida);

        $this->assertSame('2026-12-07', $hari->tanggal);
        $this->assertSame($sekarang, $hari->sekarang);
    }

    public function test_blok_terjadwal_satu_rentang_sama_dengan_per_tanggal(): void
    {
        $perTanggal = [];

        foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-14', '2026-12-16'] as $tanggal) {
            foreach ($this->pertemuan()->blokTerjadwal($tanggal) as $blok) {
                $perTanggal[] = [$blok->tanggal, $blok->kunci(), ...$this->ringkas([$blok])];
            }
        }

        $rentang = array_map(fn (BlokPertemuan $blok): array => [$blok->tanggal, $blok->kunci(), ...$this->ringkas([$blok])], $this->pertemuan()->blokTerjadwalAntara('2026-12-07', '2026-12-16'));

        $this->assertCount(9, $rentang);
        $this->assertSame($perTanggal, $rentang);
    }

    public function test_blok_terjadwal_satu_rentang_memakai_jumlah_query_yang_sama_untuk_2_dan_10_hari(): void
    {
        $hitung = function (string $sampai): int {
            app()->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->pertemuan()->blokTerjadwalAntara('2026-12-07', $sampai);
            $jumlah = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $jumlah;
        };

        $hitung('2026-12-16');

        $this->assertSame($hitung('2026-12-08'), $hitung('2026-12-16'));
    }

    /**
     * @param  list<BlokPertemuan>  $blok
     * @return list<array{string, string, string, list<string>}>
     */
    private function ringkas(array $blok): array
    {
        return array_map(fn (BlokPertemuan $satu): array => [
            $satu->jam(),
            $satu->pukul(),
            $satu->label(),
            array_map(fn (Ptk $ptk): string => $ptk->user->name, $satu->guru),
        ], $blok);
    }

    private function penugasan(Rombel $rombel, MataPelajaran $mapel, Ptk $ptk): PenugasanMengajar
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

    private function guru(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create();
    }

    private function pertemuan(): PertemuanGuru
    {
        return app(PertemuanGuru::class);
    }
}
