<?php

namespace Tests\Feature\Domains\Academic\Services;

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
use App\Domains\Academic\Services\JadwalPelajaran;
use App\Domains\Academic\Services\KejadianPelajaran;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * JadwalPelajaran: siapa mengajar apa kepada siapa pada suatu tanggal dan
 * jam ke-. Hari ini Senin 7 Desember 2026, di dalam Ganjil 2026/2027 (sampai
 * 31 Desember). Senin sampai Jumat memakai pola Reguler (6 jam, jam pertama
 * 07.00); periode Ujian 21–25 Desember memakai pola Pendek (3 jam); Rabu 16
 * Desember libur. Versi roster disimpan langsung sebagai fixture; aturan
 * penerbitannya milik RosterServiceTest.
 *
 * Versi 1 mulai 7 Desember: Senin jam 1 X-A MTK (Hafida), Senin jam 4 X-B
 * ENG (Darto), Rabu jam 2 kelompok PJOK 1 (Sari, anggota Andi dari X-A dan
 * Dewi dari X-B). Versi 2 mulai 14 Desember: Senin jam 1 X-B ENG, Senin jam
 * 5 X-A MTK, Rabu jam 2 kelompok PJOK 1.
 */
class JadwalPelajaranTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Semester $ganjil;

    private Rombel $xa;

    private Rombel $xb;

    private MataPelajaran $mtk;

    private Ptk $hafida;

    private Ptk $darto;

    private Ptk $sari;

    private PenugasanMengajar $mtkXa;

    private PenugasanMengajar $engXb;

    private KelompokMapelPilihan $pjok;

    private Siswa $andi;

    private Siswa $dewi;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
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
        $eng = MataPelajaran::factory()->create(['kode' => 'ENG', 'nama' => 'Bahasa Inggris']);
        $this->hafida = $this->guru('Hafida');
        $this->darto = $this->guru('Darto');
        $this->sari = $this->guru('Sari');
        $this->mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $this->engXb = $this->penugasan($this->xb, $eng, $this->darto);
        $this->andi = $this->siswa('Andi', $this->xa);
        $this->dewi = $this->siswa('Dewi', $this->xb);
        $this->siswa('Citra', $this->xa);
        $this->pjok = KelompokMapelPilihan::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tingkat' => Tingkat::X,
            'mata_pelajaran_id' => MataPelajaran::factory()->pilihan()->create(['kode' => 'PJOK', 'nama' => 'Pendidikan Jasmani'])->id,
            'nama' => 'PJOK 1',
            'nomor' => 1,
            'ptk_id' => $this->sari->id,
            'jp' => 1,
        ]);
        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $this->pjok, $this->andi);
        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $this->pjok, $this->dewi);

        $reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'pelajaran', 'mulai' => '08:30', 'selesai' => '09:15'],
            ['jenis' => 'pelajaran', 'mulai' => '09:15', 'selesai' => '10:00'],
            ['jenis' => 'istirahat', 'mulai' => '10:00', 'selesai' => '10:15'],
            ['jenis' => 'pelajaran', 'mulai' => '10:15', 'selesai' => '11:00'],
            ['jenis' => 'pelajaran', 'mulai' => '11:00', 'selesai' => '11:45'],
        ]]);
        $pendek = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Pendek', 'slot' => [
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

        HariLibur::factory()->create(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-16', 'tanggal_selesai' => '2026-12-16', 'kelompok' => null]);

        $this->versi('2026-12-07', [[Hari::Senin, 1, $this->mtkXa], [Hari::Senin, 4, $this->engXb], [Hari::Rabu, 2, $this->pjok]]);
        $this->versi('2026-12-14', [[Hari::Senin, 1, $this->engXb], [Hari::Senin, 5, $this->mtkXa], [Hari::Rabu, 2, $this->pjok]]);
    }

    public function test_a_date_gives_its_lessons_with_times_teacher_subject_and_participants(): void
    {
        $this->assertSame([
            ['2026-12-07', 1, '07:00', '07:45', 'Hafida', 'MTK', 'X-A'],
            ['2026-12-07', 4, '09:15', '10:00', 'Darto', 'ENG', 'X-B'],
        ], $this->ringkas($this->jadwal()->untuk('2026-12-07')));

        $kejadian = $this->jadwal()->untuk('2026-12-07')[0];
        $this->assertSame('2026-12-07T07:00:00+07:00', $kejadian->mulaiPada->toIso8601String());
        $this->assertTrue($kejadian->penugasan?->is($this->mtkXa));
        $this->assertNull($kejadian->kelompok);
    }

    /**
     * @return array<string, array{string, list<array{string, int, string, string, string|null, string, string}>}>
     */
    public static function tanggalAntarVersi(): array
    {
        return [
            'Senin sebelum versi pertama' => ['2026-11-30', []],
            'Rabu versi pertama, kelompok' => ['2026-12-09', [['2026-12-09', 2, '07:45', '08:30', 'Sari', 'PJOK', 'kelompok PJOK 1']]],
            'Senin versi kedua' => ['2026-12-14', [
                ['2026-12-14', 1, '07:00', '07:45', 'Darto', 'ENG', 'X-B'],
                ['2026-12-14', 5, '10:15', '11:00', 'Hafida', 'MTK', 'X-A'],
            ]],
            'Rabu libur' => ['2026-12-16', []],
            'Senin periode khusus, jam ke-5 tidak ada' => ['2026-12-21', [['2026-12-21', 1, '07:00', '07:30', 'Darto', 'ENG', 'X-B']]],
            'Senin di semester lain' => ['2027-01-04', []],
        ];
    }

    /**
     * @param  list<array{string, int, string, string, string|null, string, string}>  $harapan
     */
    #[DataProvider('tanggalAntarVersi')]
    public function test_each_date_combines_holidays_periods_patterns_and_the_version_in_force(string $tanggal, array $harapan): void
    {
        $this->assertSame($harapan, $this->ringkas($this->jadwal()->untuk($tanggal)));
    }

    public function test_a_draft_is_never_read(): void
    {
        $draf = VersiRoster::factory()->create(['semester_id' => $this->ganjil->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $draf->id, 'hari' => Hari::Senin, 'jam_ke' => 2, 'penugasan_mengajar_id' => $this->mtkXa->id]);

        $this->assertSame([1, 4], array_map(fn (KejadianPelajaran $satu): int => $satu->jamKe, $this->jadwal()->untuk('2026-12-07')));
    }

    public function test_a_range_lists_every_date_in_order(): void
    {
        $this->assertSame([
            ['2026-12-07', 1, '07:00', '07:45', 'Hafida', 'MTK', 'X-A'],
            ['2026-12-07', 4, '09:15', '10:00', 'Darto', 'ENG', 'X-B'],
            ['2026-12-09', 2, '07:45', '08:30', 'Sari', 'PJOK', 'kelompok PJOK 1'],
            ['2026-12-14', 1, '07:00', '07:45', 'Darto', 'ENG', 'X-B'],
            ['2026-12-14', 5, '10:15', '11:00', 'Hafida', 'MTK', 'X-A'],
        ], $this->ringkas($this->jadwal()->antara('2026-12-06', '2026-12-14')));
    }

    public function test_a_teacher_sees_rombel_lessons_and_groups(): void
    {
        $this->assertSame([
            ['2026-12-07', 1, '07:00', '07:45', 'Hafida', 'MTK', 'X-A'],
            ['2026-12-14', 5, '10:15', '11:00', 'Hafida', 'MTK', 'X-A'],
        ], $this->ringkas($this->jadwal()->guruAntara($this->hafida, '2026-12-07', '2026-12-14')));

        $this->assertSame([
            ['2026-12-09', 2, '07:45', '08:30', 'Sari', 'PJOK', 'kelompok PJOK 1'],
        ], $this->ringkas($this->jadwal()->guruAntara($this->sari, '2026-12-07', '2026-12-13')));
    }

    public function test_a_rombel_sees_only_its_own_lessons(): void
    {
        $this->assertSame([
            ['2026-12-07', 4, '09:15', '10:00', 'Darto', 'ENG', 'X-B'],
        ], $this->ringkas($this->jadwal()->rombelAntara($this->xb, '2026-12-07', '2026-12-13')));
    }

    public function test_a_student_sees_the_lessons_of_their_rombel_and_their_groups(): void
    {
        $this->assertSame([
            ['2026-12-07', 1, '07:00', '07:45', 'Hafida', 'MTK', 'X-A'],
            ['2026-12-09', 2, '07:45', '08:30', 'Sari', 'PJOK', 'kelompok PJOK 1'],
        ], $this->ringkas($this->jadwal()->siswaAntara($this->andi, '2026-12-07', '2026-12-13')));

        $this->assertSame([
            ['2026-12-07', 4, '09:15', '10:00', 'Darto', 'ENG', 'X-B'],
            ['2026-12-09', 2, '07:45', '08:30', 'Sari', 'PJOK', 'kelompok PJOK 1'],
        ], $this->ringkas($this->jadwal()->siswaAntara($this->dewi, '2026-12-07', '2026-12-13')));
    }

    /**
     * Keputusan 1: sesudah penugasan berakhir, entrinya dibaca sebagai
     * penugasan pengganti yang tepat satu (semester, rombel, dan mapel sama,
     * belum dipakai versi itu); selain itu tanpa guru.
     */
    public function test_an_ended_assignment_is_read_as_its_one_replacement(): void
    {
        $this->mtkXa->update(['tanggal_selesai' => '2026-12-08', 'catatan_selesai' => 'Pindah tugas']);
        $pengganti = $this->penugasan($this->xa, $this->mtk, $this->darto);

        $this->assertSame([['2026-12-07', 1, '07:00', '07:45', 'Hafida', 'MTK', 'X-A']], $this->ringkas($this->jadwal()->rombelAntara($this->xa, '2026-12-07', '2026-12-07')));

        $kejadian = $this->jadwal()->rombelAntara($this->xa, '2026-12-14', '2026-12-14');
        $this->assertSame([['2026-12-14', 5, '10:15', '11:00', 'Darto', 'MTK', 'X-A']], $this->ringkas($kejadian));
        $this->assertTrue($kejadian[0]->penugasan?->is($pengganti));
        $this->assertSame([], $this->ringkas($this->jadwal()->guruAntara($this->hafida, '2026-12-14', '2026-12-14')));
        $this->assertSame([1, 5], array_map(fn (KejadianPelajaran $satu): int => $satu->jamKe, $this->jadwal()->guruAntara($this->darto, '2026-12-14', '2026-12-14')));
    }

    public function test_an_ended_assignment_without_exactly_one_replacement_has_no_teacher(): void
    {
        $this->mtkXa->update(['tanggal_selesai' => '2026-12-08', 'catatan_selesai' => 'Pindah tugas']);
        $this->penugasan($this->xa, $this->mtk, $this->darto);
        $this->penugasan($this->xa, $this->mtk, $this->sari);

        $kejadian = $this->jadwal()->rombelAntara($this->xa, '2026-12-14', '2026-12-14');

        $this->assertSame([['2026-12-14', 5, '10:15', '11:00', null, 'MTK', 'X-A']], $this->ringkas($kejadian));
        $this->assertTrue($kejadian[0]->penugasan?->is($this->mtkXa));
    }

    public function test_a_team_teaching_partner_is_no_replacement(): void
    {
        $partner = $this->penugasan($this->xa, $this->mtk, $this->sari);
        $this->versi('2026-12-15', [[Hari::Senin, 5, $this->mtkXa], [Hari::Senin, 5, $partner]]);
        $this->mtkXa->update(['tanggal_selesai' => '2026-12-18', 'catatan_selesai' => 'Pindah tugas']);

        $this->assertSame([
            ['2026-12-28', 5, '10:15', '11:00', null, 'MTK', 'X-A'],
            ['2026-12-28', 5, '10:15', '11:00', 'Sari', 'MTK', 'X-A'],
        ], $this->ringkas($this->jadwal()->rombelAntara($this->xa, '2026-12-28', '2026-12-28')));
    }

    public function test_a_range_reads_the_same_number_of_queries_however_long_it_is(): void
    {
        $this->mtkXa->update(['tanggal_selesai' => '2026-12-08', 'catatan_selesai' => 'Pindah tugas']);
        $this->penugasan($this->xa, $this->mtk, $this->darto);

        $this->assertSame($this->jumlahQuery('2026-12-07', '2026-12-27'), $this->jumlahQuery('2026-12-07', '2027-03-31'));
    }

    /**
     * Kisi penyusun, Lihat Jadwal, dan cetak membaca satu versi apa adanya,
     * draf maupun terbit, tanpa melihat tanggal. Rombel yang siswanya ada di
     * kelompok pada jam itu ditandai moving class dengan nama kelompoknya,
     * juga rombel yang tidak punya pelajaran di jam itu.
     */
    public function test_versi_membaca_isi_draf_dan_terbit_per_hari_dan_jam_dengan_moving_class(): void
    {
        $terbit = $this->versi('2026-12-28', [[Hari::Senin, 1, $this->mtkXa], [Hari::Rabu, 2, $this->pjok]]);
        $draf = $this->versi(null, [[Hari::Senin, 1, $this->engXb], [Hari::Senin, 1, $this->mtkXa]]);

        $rosterTerbit = $this->jadwal()->versi($terbit);
        $rosterDraf = $this->jadwal()->versi($draf);

        $this->assertTrue($rosterTerbit->versi->is($terbit));
        $this->assertSame(['X-A Matematika'], $this->label($rosterTerbit->di(Hari::Senin, 1)));
        $this->assertSame(['kelompok PJOK 1 (–) · PJOK 1'], $this->label($rosterTerbit->kelompokDi(Hari::Rabu, 2, Tingkat::X)));
        $this->assertSame([], $rosterTerbit->rombelDi(Hari::Rabu, 2, $this->xa->id));
        $this->assertSame([['PJOK (–)'], ['PJOK (–)'], []], [
            $rosterTerbit->movingClass(Hari::Rabu, 2, $this->xa->id),
            $rosterTerbit->movingClass(Hari::Rabu, 2, $this->xb->id),
            $rosterTerbit->movingClass(Hari::Senin, 1, $this->xa->id),
        ]);
        $this->assertSame(['X-A Matematika', 'X-B Bahasa Inggris'], $this->label($rosterDraf->di(Hari::Senin, 1)));
        $this->assertSame(['X-B Bahasa Inggris'], $this->label($rosterDraf->rombelDi(Hari::Senin, 1, $this->xb->id)));
        $this->assertSame([], $rosterDraf->di(Hari::Rabu, 2));
    }

    /**
     * Per guru: guru yang mengajar di versi itu (urut nama) dan pelajaran
     * seorang guru pada satu jam, termasuk kelompok yang diampunya.
     */
    public function test_versi_membaca_guru_dan_pelajarannya_per_jam(): void
    {
        $roster = $this->jadwal()->versi($this->versi('2026-12-28', [[Hari::Senin, 1, $this->mtkXa], [Hari::Senin, 4, $this->engXb], [Hari::Rabu, 2, $this->pjok]]));

        $this->assertSame([$this->darto->id => 'Darto', $this->hafida->id => 'Hafida', $this->sari->id => 'Sari'], $roster->guru());
        $this->assertSame(['X-A Matematika'], $this->label($roster->guruDi(Hari::Senin, 1, $this->mtkXa->ptk_id)));
        $this->assertSame([], $roster->guruDi(Hari::Senin, 1, $this->engXb->ptk_id));
        $this->assertSame(['kelompok PJOK 1 (–) · PJOK 1'], $this->label($roster->guruDi(Hari::Rabu, 2, $this->pjok->ptk_id)));
    }

    /**
     * Label kelompok untuk kisi, Lihat Jadwal, dan cetak: kode mapel, nomor
     * kelompok yang tersimpan, dan nomor guru ("PJOK 2 (7)"). Nomor tidak
     * ditulis kalau di versi itu hanya ada satu kelompok untuk tingkat dan
     * mapel tersebut, walaupun semesternya punya lebih. Guru tanpa kode
     * tampil "–".
     */
    public function test_label_kelompok_kode_mapel_nomor_dan_nomor_guru(): void
    {
        $this->sari->update(['kode' => '7']);
        $this->darto->update(['kode' => '12']);
        $pjok3 = $this->kelompokLain('PJOK 10', $this->darto, nomor: 3);
        $pjok2 = $this->kelompokLain('PJOK 2', $this->hafida, nomor: 2);
        $pjokXi = $this->kelompokLain('Olahraga Lanjut', $this->sari, Tingkat::XI, nomor: 4);
        $fisika = $this->kelompokLain('Fisika Terapan', $this->darto, mapel: MataPelajaran::factory()->pilihan()->create(['kode' => 'FIS', 'nama' => 'Fisika']), nomor: 2);

        $roster = $this->jadwal()->versi($this->versi('2026-12-21', [[Hari::Rabu, 2, $this->pjok], [Hari::Rabu, 3, $pjok3], [Hari::Kamis, 1, $pjokXi], [Hari::Kamis, 2, $fisika]]));

        $this->assertSame(
            ['PJOK 1 (7)', 'PJOK 3 (12)', 'PJOK (7)', 'FIS (12)'],
            array_map($roster->labelKelompok(...), [$this->pjok, $pjok3, $pjokXi, $fisika]),
        );
        $this->assertSame(['PJOK 1 (7)'], $roster->movingClass(Hari::Rabu, 2, $this->xa->id));

        $sendiri = $this->jadwal()->versi($this->versi(null, [[Hari::Rabu, 2, $this->pjok]]));
        $this->assertSame(['PJOK (7)', 'PJOK (–)'], [$sendiri->labelKelompok($this->pjok), $sendiri->labelKelompok($pjok2)]);
    }

    /**
     * Nomor kelompok tersimpan, jadi label di versi terbit tetap sama
     * walaupun sesudahnya kelompok kedua ditambahkan atau sebuah kelompok
     * diganti namanya.
     */
    public function test_label_di_versi_terbit_tetap_sesudah_kelompok_ditambah_atau_diganti_namanya(): void
    {
        $this->sari->update(['kode' => '7']);
        $kelompok = app(KelompokMapelPilihanService::class);
        $pjok2 = $kelompok->buat($this->operator, ['semester_id' => $this->ganjil->id, 'tingkat' => 10, 'mata_pelajaran_id' => $this->pjok->mata_pelajaran_id, 'nama' => 'PJOK 2', 'ptk_id' => $this->sari->id, 'jp' => 1]);
        $berdua = $this->versi('2026-12-28', [[Hari::Rabu, 2, $this->pjok], [Hari::Rabu, 3, $pjok2]]);
        $sendiri = $this->versi('2026-12-30', [[Hari::Rabu, 2, $this->pjok]]);
        $label = fn (): array => [
            $this->jadwal()->versi($berdua)->movingClass(Hari::Rabu, 2, $this->xa->id),
            $this->jadwal()->versi($berdua)->labelKelompok($pjok2->refresh()),
            $this->jadwal()->versi($sendiri)->movingClass(Hari::Rabu, 2, $this->xa->id),
        ];
        $sebelum = $label();

        $kelompok->buat($this->operator, ['semester_id' => $this->ganjil->id, 'tingkat' => 10, 'mata_pelajaran_id' => $this->pjok->mata_pelajaran_id, 'nama' => 'PJOK 0', 'ptk_id' => $this->sari->id, 'jp' => 1]);
        $kelompok->ubah($this->operator, $this->pjok, ['nama' => 'Zumba', 'ptk_id' => $this->sari->id, 'jp' => 1]);

        $this->assertSame([['PJOK 1 (7)'], 'PJOK 2 (7)', ['PJOK (7)']], $sebelum);
        $this->assertSame($sebelum, $label());
    }

    /**
     * Beberapa kelompok dalam satu jam diurutkan menurut nomornya, lalu
     * nama: PJOK 2 sebelum PJOK 10, walaupun nama PJOK 10 lebih dulu
     * menurut abjad.
     */
    public function test_kelompok_dalam_satu_jam_urut_nomor_lalu_nama(): void
    {
        $sepuluh = $this->kelompokLain('Atletik', $this->darto, nomor: 10);
        $dua = $this->kelompokLain('Bulu Tangkis', $this->hafida, nomor: 2);

        $roster = $this->jadwal()->versi($this->versi('2026-12-21', [[Hari::Kamis, 3, $sepuluh], [Hari::Kamis, 3, $dua]]));

        $this->assertSame(
            ['Bulu Tangkis', 'Atletik'],
            array_map(fn (EntriRoster $entri): string => (string) $entri->kelompokMapelPilihan?->nama, $roster->kelompokDi(Hari::Kamis, 3, Tingkat::X)),
        );
    }

    public function test_versi_membaca_dengan_jumlah_query_yang_sama_untuk_3_dan_15_rombel(): void
    {
        $kecil = $this->versi('2026-12-28', [[Hari::Senin, 1, $this->mtkXa], [Hari::Senin, 2, $this->engXb], [Hari::Rabu, 2, $this->pjok]]);
        $isi = [[Hari::Rabu, 2, $this->pjok]];

        foreach (['C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O'] as $nomor => $penanda) {
            $rombel = app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => 10, 'penanda' => $penanda]);
            $siswa = $this->siswa("Siswa {$penanda}", $rombel);
            app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $this->pjok, $siswa);
            $isi[] = [Hari::Senin, 1 + $nomor % 6, $this->penugasan($rombel, $this->mtk, $this->guru("Guru {$penanda}"))];
        }

        $besar = $this->versi(null, $isi);

        $this->assertSame(['X-C Matematika', 'X-I Matematika', 'X-O Matematika'], $this->label($this->jadwal()->versi($besar)->di(Hari::Senin, 1)));
        $this->assertCount(15, array_filter(
            array_map(fn (Rombel $rombel): array => $this->jadwal()->versi($besar)->movingClass(Hari::Rabu, 2, $rombel->id), Rombel::query()->get()->all()),
        ));
        $this->assertSame($this->jumlahQueryVersi($kecil), $this->jumlahQueryVersi($besar));
    }

    private function jumlahQueryVersi(VersiRoster $versi): int
    {
        $jadwal = $this->jadwal();
        $versi = VersiRoster::query()->findOrFail($versi->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $jadwal->versi($versi);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /**
     * @param  list<EntriRoster>  $entri
     * @return list<string>
     */
    private function label(array $entri): array
    {
        return array_map(fn (EntriRoster $satu): string => JadwalPelajaran::labelEntri($satu), $entri);
    }

    private function jumlahQuery(string $dari, string $sampai): int
    {
        $jadwal = $this->jadwal();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $jadwal->antara($dari, $sampai);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /**
     * @param  list<KejadianPelajaran>  $kejadian
     * @return list<array{string, int, string, string, string|null, string, string}>
     */
    private function ringkas(array $kejadian): array
    {
        return array_map(fn (KejadianPelajaran $satu): array => [
            $satu->tanggal,
            $satu->jamKe,
            $satu->mulai,
            $satu->selesai,
            $satu->ptk?->nama_lengkap,
            $satu->mataPelajaran->kode,
            $satu->rombel?->nama ?? 'kelompok '.$satu->kelompok?->nama,
        ], $kejadian);
    }

    /**
     * Versi terbit mulai $berlakuMulai, atau draf kalau null.
     *
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function versi(?string $berlakuMulai, array $isi): VersiRoster
    {
        $versi = ($berlakuMulai === null ? VersiRoster::factory() : VersiRoster::factory()->terbit($berlakuMulai))->create(['semester_id' => $this->ganjil->id]);

        foreach ($isi as [$hari, $jamKe, $sumber]) {
            EntriRoster::factory()->create([
                'versi_roster_id' => $versi->id,
                'hari' => $hari,
                'jam_ke' => $jamKe,
                'penugasan_mengajar_id' => $sumber instanceof PenugasanMengajar ? $sumber->id : null,
                'kelompok_mapel_pilihan_id' => $sumber instanceof KelompokMapelPilihan ? $sumber->id : null,
            ]);
        }

        return $versi;
    }

    private function penugasan(Rombel $rombel, MataPelajaran $mapel, Ptk $ptk): PenugasanMengajar
    {
        return PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => 2,
        ]);
    }

    private function siswa(string $nama, Rombel $rombel): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        app(PenempatanRombelService::class)->tempatkan($this->operator, $siswa, $rombel);

        return $siswa;
    }

    private function kelompokLain(string $nama, Ptk $ptk, Tingkat $tingkat = Tingkat::X, ?Semester $semester = null, ?MataPelajaran $mapel = null, int $nomor = 1): KelompokMapelPilihan
    {
        return KelompokMapelPilihan::factory()->create([
            'semester_id' => ($semester ?? $this->ganjil)->id,
            'tingkat' => $tingkat,
            'mata_pelajaran_id' => ($mapel ?? $this->pjok->mataPelajaran)->id,
            'nama' => $nama,
            'nomor' => $nomor,
            'ptk_id' => $ptk->id,
            'jp' => 1,
        ]);
    }

    private function guru(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create();
    }

    private function jadwal(): JadwalPelajaran
    {
        return app(JadwalPelajaran::class);
    }
}
