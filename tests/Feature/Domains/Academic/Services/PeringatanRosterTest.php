<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PeriodeKhususService;
use App\Domains\Academic\Services\PolaJamMingguanService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Peringatan roster di luar RosterService: anggota kelompok yang bentrok,
 * guru pengganti yang bentrok di jam yang dialihkan kepadanya, penugasan
 * yang diakhiri padahal dipakai roster, dan jam roster yang hilang karena
 * periode khusus atau jadwal mingguan baru. Semuanya ditolak di konfirmasi
 * sampai dikirim lagi dengan konfirmasi, dan hanya versi terbit yang
 * berlaku atau terjadwal yang dihitung; versi yang sudah digantikan dan draf
 * tidak.
 *
 * Hari ini Senin 7 Desember 2026 pukul 06.30, di dalam Ganjil 2026/2027
 * (sampai 31 Desember). Senin sampai Jumat memakai pola Reguler (6 jam).
 * Hafida mengajar X-A MTK, Darto X-B ENG dan kelompok BIO 1 (anggota Andi
 * dari X-A), Sari kelompok PJOK 1 (anggota Dewi dari X-B).
 */
class PeringatanRosterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Semester $ganjil;

    private Rombel $xa;

    private Rombel $xb;

    private MataPelajaran $mtk;

    private MataPelajaran $eng;

    private Ptk $hafida;

    private Ptk $darto;

    private Ptk $sari;

    private PenugasanMengajar $mtkXa;

    private PenugasanMengajar $engXb;

    private KelompokMapelPilihan $pjok;

    private KelompokMapelPilihan $bio;

    private Siswa $andi;

    private Siswa $eko;

    private PolaJam $pendek;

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
        $this->eng = MataPelajaran::factory()->create(['kode' => 'ENG', 'nama' => 'Bahasa Inggris']);
        $this->hafida = $this->guru('Hafida');
        $this->darto = $this->guru('Darto');
        $this->sari = $this->guru('Sari');
        $this->mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $this->engXb = $this->penugasan($this->xb, $this->eng, $this->darto);
        $this->andi = $this->siswa('Andi', $this->xa);
        $dewi = $this->siswa('Dewi', $this->xb);
        $this->eko = $this->siswa('Eko', $this->xb);
        $this->pjok = $this->kelompok('PJOK', 'PJOK 1', $this->sari);
        $this->bio = $this->kelompok('BIO', 'BIO 1', $this->darto);
        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $this->pjok, $dewi);
        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $this->bio, $this->andi);

        $reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'pelajaran', 'mulai' => '08:30', 'selesai' => '09:15'],
            ['jenis' => 'pelajaran', 'mulai' => '09:15', 'selesai' => '10:00'],
            ['jenis' => 'istirahat', 'mulai' => '10:00', 'selesai' => '10:15'],
            ['jenis' => 'pelajaran', 'mulai' => '10:15', 'selesai' => '11:00'],
            ['jenis' => 'pelajaran', 'mulai' => '11:00', 'selesai' => '11:45'],
        ]]);
        $this->pendek = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Pendek', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:30'],
            ['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '08:00'],
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:30'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }
    }

    public function test_a_member_without_a_clash_is_added_without_confirmation(): void
    {
        $this->versi('2026-12-07', [[Hari::Senin, 2, $this->pjok], [Hari::Senin, 1, $this->mtkXa]]);

        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $this->pjok, $this->eko);

        $this->assertTrue($this->anggota($this->pjok, $this->eko));
    }

    public function test_a_member_who_would_clash_is_refused_until_confirmed(): void
    {
        $this->versiBentrokAnggota();

        $this->assertKonfirmasi(
            ['Andi (X-A): Senin jam ke-2 bentrok dengan kelompok BIO 1 (–) · BIO 1; Selasa jam ke-1 bentrok dengan X-A Matematika.'],
            fn () => app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $this->pjok, $this->andi),
        );
        $this->assertFalse($this->anggota($this->pjok, $this->andi));

        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $this->pjok, $this->andi, konfirmasi: true);

        $this->assertTrue($this->anggota($this->pjok, $this->andi));
        $log = Activity::query()->where('event', AksiAkademik::SiswaMasukKelompokPilihan->value)->where('subject_id', $this->andi->id)->latest('id')->first();
        $this->assertSame(['Andi (X-A): Senin jam ke-2 bentrok dengan kelompok BIO 1 (–) · BIO 1; Selasa jam ke-1 bentrok dengan X-A Matematika.'], $log?->properties['peringatan']);
    }

    public function test_adding_several_members_reports_each_clash_on_its_own_row(): void
    {
        $this->versiBentrokAnggota();

        $hasil = app(KelompokMapelPilihanService::class)->tambahAnggotaBanyak($this->operator, $this->pjok, [$this->eko, $this->andi]);

        $this->assertSame([(int) $this->eko->id], $hasil['berhasil']);
        $this->assertSame([(int) $this->andi->id => 'Andi (X-A): Senin jam ke-2 bentrok dengan kelompok BIO 1 (–) · BIO 1; Selasa jam ke-1 bentrok dengan X-A Matematika.'], $hasil['gagal']);

        $hasil = app(KelompokMapelPilihanService::class)->tambahAnggotaBanyak($this->operator, $this->pjok, [$this->andi], konfirmasi: true);

        $this->assertSame([(int) $this->andi->id], $hasil['berhasil']);
        $this->assertTrue($this->anggota($this->pjok, $this->andi));
    }

    public function test_a_replacement_teacher_who_would_clash_at_the_redirected_hours_needs_confirmation(): void
    {
        $this->versi('2026-11-30', [[Hari::Jumat, 1, $this->mtkXa], [Hari::Jumat, 1, $this->engXb]]);
        $this->versi('2026-12-07', [[Hari::Senin, 1, $this->mtkXa], [Hari::Senin, 1, $this->engXb], [Hari::Rabu, 2, $this->mtkXa], [Hari::Rabu, 2, $this->bio]]);
        $this->versi('2026-12-14', [[Hari::Senin, 1, $this->mtkXa], [Hari::Senin, 1, $this->engXb], [Hari::Kamis, 3, $this->mtkXa]]);
        $this->mtkXa->update(['tanggal_selesai' => '2026-12-10', 'catatan_selesai' => 'Pindah tugas']);
        $data = ['semester_id' => $this->ganjil->id, 'rombel_id' => $this->xa->id, 'mata_pelajaran_id' => $this->mtk->id, 'ptk_id' => $this->darto->id, 'jp' => 2];

        $this->assertKonfirmasi([
            'Senin jam ke-1 (X-A Matematika): Darto sudah mengajar X-B Bahasa Inggris.',
            'Rabu jam ke-2 (X-A Matematika): Darto sudah mengajar kelompok BIO 1 (–) · BIO 1.',
        ], fn () => app(PenugasanMengajarService::class)->tambah($this->operator, $data));
        $this->assertSame(2, PenugasanMengajar::query()->count());

        $pengganti = app(PenugasanMengajarService::class)->tambah($this->operator, [...$data, 'konfirmasi' => true]);

        $this->assertTrue($pengganti->ptk->is($this->darto));
    }

    public function test_a_replacement_teacher_without_a_clash_and_a_team_teaching_partner_need_no_confirmation(): void
    {
        $this->versi('2026-12-07', [[Hari::Senin, 1, $this->mtkXa], [Hari::Senin, 1, $this->engXb]]);
        $data = ['semester_id' => $this->ganjil->id, 'rombel_id' => $this->xa->id, 'mata_pelajaran_id' => $this->mtk->id, 'jp' => 2];

        app(PenugasanMengajarService::class)->tambah($this->operator, [...$data, 'ptk_id' => $this->darto->id]);
        $this->mtkXa->update(['tanggal_selesai' => '2026-12-10', 'catatan_selesai' => 'Pindah tugas']);
        app(PenugasanMengajarService::class)->tambah($this->operator, [...$data, 'ptk_id' => $this->sari->id]);

        $this->assertSame(4, PenugasanMengajar::query()->count());
    }

    public function test_ending_an_assignment_the_roster_uses_needs_confirmation(): void
    {
        $this->versi('2026-11-30', [[Hari::Jumat, 1, $this->mtkXa]]);
        $this->versi('2026-12-07', [[Hari::Senin, 1, $this->mtkXa], [Hari::Rabu, 2, $this->mtkXa]]);
        $this->versi('2026-12-14', [[Hari::Kamis, 3, $this->mtkXa]]);
        $draf = VersiRoster::factory()->create(['semester_id' => $this->ganjil->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $draf->id, 'hari' => Hari::Jumat, 'jam_ke' => 2, 'penugasan_mengajar_id' => $this->mtkXa->id]);
        $data = ['tanggal_selesai' => '2026-12-10', 'catatan_selesai' => 'Pindah tugas'];
        $pesan = 'Penugasan ini dipakai roster mulai 2026-12-07 (2 jam) dan roster mulai 2026-12-14 (1 jam). Sesudah tanggal selesai, jam itu diajar penugasan pengganti kalau penggantinya tepat satu; selain itu tampil tanpa guru.';

        $this->assertKonfirmasi([$pesan], fn () => app(PenugasanMengajarService::class)->akhiri($this->operator, $this->mtkXa, $data));
        $this->assertNull($this->mtkXa->refresh()->tanggal_selesai);

        app(PenugasanMengajarService::class)->akhiri($this->operator, $this->mtkXa, [...$data, 'konfirmasi' => true]);
        app(PenugasanMengajarService::class)->akhiri($this->operator, $this->engXb, $data);

        $this->assertSame('2026-12-10', $this->mtkXa->refresh()->tanggal_selesai?->toDateString());
        $this->assertSame('2026-12-10', $this->engXb->refresh()->tanggal_selesai?->toDateString());
        $log = Activity::query()->where('event', AksiAkademik::PenugasanMengajarDiakhiri->value)->where('subject_id', $this->mtkXa->id)->sole();
        $this->assertSame([$pesan], $log->properties['peringatan']);
    }

    public function test_a_special_period_names_the_roster_hours_it_drops(): void
    {
        $this->versi('2026-11-30', [[Hari::Kamis, 6, $this->mtkXa]]);
        $this->versi('2026-12-07', [[Hari::Senin, 5, $this->mtkXa], [Hari::Senin, 6, $this->engXb], [Hari::Selasa, 1, $this->mtkXa], [Hari::Rabu, 4, $this->pjok]]);
        $data = [
            'nama' => 'Ujian',
            'tanggal_mulai' => '2026-12-21',
            'tanggal_selesai' => '2026-12-25',
            'hari' => [1 => $this->pendek->id, 2 => $this->pendek->id, 3 => $this->pendek->id, 4 => $this->pendek->id, 5 => $this->pendek->id, 6 => null, 7 => null],
        ];
        $harapan = [
            'Senin: 3 jam pelajaran, biasanya 6',
            'Selasa: 3 jam pelajaran, biasanya 6',
            'Rabu: 3 jam pelajaran, biasanya 6',
            'Kamis: 3 jam pelajaran, biasanya 6',
            'Jumat: 3 jam pelajaran, biasanya 6',
            'Roster: Senin jam ke-5 dan ke-6 (X-A Matematika dan X-B Bahasa Inggris) tidak ada selama periode ini.',
            'Roster: Rabu jam ke-4 (kelompok PJOK 1 (–) · PJOK 1) tidak ada selama periode ini.',
        ];

        $this->assertSame($harapan, app(PeriodeKhususService::class)->peringatan($data));
        $this->assertKonfirmasi($harapan, fn () => app(PeriodeKhususService::class)->buat($this->operator, $data));
    }

    public function test_a_new_weekly_pattern_names_the_roster_hours_it_drops(): void
    {
        $this->versi('2026-12-07', [[Hari::Senin, 5, $this->mtkXa], [Hari::Senin, 6, $this->engXb], [Hari::Selasa, 5, $this->mtkXa]]);
        $data = ['hari' => Hari::Senin->value, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->pendek->id];
        $harapan = ['Roster: Senin jam ke-5 dan ke-6 (X-A Matematika dan X-B Bahasa Inggris) tidak ada mulai 2026-12-14.'];

        $this->assertSame($harapan, app(PolaJamMingguanService::class)->peringatan($data));
        $this->assertKonfirmasi($harapan, fn () => app(PolaJamMingguanService::class)->ubah($this->operator, $data));
        $this->assertSame(0, PolaJamMingguan::query()->whereDate('berlaku_mulai', '2026-12-14')->count());

        $versi = app(PolaJamMingguanService::class)->ubah($this->operator, [...$data, 'konfirmasi' => true]);

        $log = Activity::query()->where('event', AksiAkademik::JamPelajaranDijadwalkan->value)->where('subject_id', $versi->id)->sole();
        $this->assertSame($harapan, $log->properties['peringatan']);
    }

    public function test_a_roster_that_no_longer_holds_on_the_new_pattern_dates_is_not_named(): void
    {
        $this->versi('2026-12-07', [[Hari::Senin, 5, $this->mtkXa], [Hari::Senin, 6, $this->engXb]]);
        $this->versi('2026-12-14', [[Hari::Senin, 1, $this->mtkXa], [Hari::Senin, 2, $this->engXb]]);

        $this->assertSame([], app(PolaJamMingguanService::class)->peringatan(['hari' => Hari::Senin->value, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->pendek->id]));
        app(PolaJamMingguanService::class)->ubah($this->operator, ['hari' => Hari::Senin->value, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->pendek->id]);

        $this->assertSame(1, PolaJamMingguan::query()->whereDate('berlaku_mulai', '2026-12-14')->count());
    }

    /**
     * Senin 14 Desember memakai periode khusus, bukan jadwal mingguan, dan
     * mulai 21 Desember roster tidak lagi memakai jam ke-5. Pola baru Senin
     * mulai 14 Desember tidak menghilangkan jam roster apa pun.
     */
    public function test_a_new_weekly_pattern_does_not_name_roster_hours_on_special_period_dates(): void
    {
        $this->versi('2026-12-07', [[Hari::Senin, 5, $this->mtkXa]]);
        $this->versi('2026-12-21', [[Hari::Senin, 1, $this->mtkXa]]);
        app(PeriodeKhususService::class)->buat($this->operator, [
            'nama' => 'Class meeting',
            'tanggal_mulai' => '2026-12-14',
            'tanggal_selesai' => '2026-12-14',
            'hari' => [1 => $this->reguler()->id, 2 => null, 3 => null, 4 => null, 5 => null, 6 => null, 7 => null],
            'konfirmasi' => true,
        ]);

        $this->assertSame([], app(PolaJamMingguanService::class)->peringatan(['hari' => Hari::Senin->value, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->pendek->id]));
    }

    /**
     * Senin memakai pola Pendek sejak 9 November; pola Reguler mulai 14
     * Desember masih terjadwal. Membatalkannya mengembalikan Senin ke pola
     * Pendek, jadi jam ke-5 roster hilang: ditolak sampai dikonfirmasi, lalu
     * dicatat di log.
     */
    public function test_cancelling_a_weekly_pattern_names_the_roster_hours_it_drops(): void
    {
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-11-09', 'pola_jam_id' => $this->pendek->id]);
        $terjadwal = PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->reguler()->id]);
        $this->versi('2026-12-14', [[Hari::Senin, 5, $this->mtkXa]]);
        $harapan = ['Roster: Senin jam ke-5 (X-A Matematika) tidak ada mulai 2026-12-14.'];

        $this->assertSame($harapan, app(PolaJamMingguanService::class)->peringatanBatal($terjadwal));
        $this->assertKonfirmasi($harapan, fn () => app(PolaJamMingguanService::class)->batalkan($this->operator, $terjadwal));
        $this->assertNotNull($terjadwal->fresh());

        app(PolaJamMingguanService::class)->batalkan($this->operator, $terjadwal, konfirmasi: true);

        $this->assertNull($terjadwal->fresh());
        $log = Activity::query()->where('event', AksiAkademik::JamPelajaranDibatalkan->value)->sole();
        $this->assertSame($harapan, $log->properties['peringatan']);
    }

    public function test_cancelling_a_weekly_pattern_without_lost_roster_hours_needs_no_confirmation(): void
    {
        $terjadwal = PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-12-14', 'pola_jam_id' => $this->pendek->id]);
        $this->versi('2026-12-14', [[Hari::Senin, 5, $this->mtkXa]]);

        $this->assertSame([], app(PolaJamMingguanService::class)->peringatanBatal($terjadwal));
        app(PolaJamMingguanService::class)->batalkan($this->operator, $terjadwal);

        $this->assertNull($terjadwal->fresh());
    }

    private function reguler(): PolaJam
    {
        return PolaJam::query()->where('nama', 'Reguler')->sole();
    }

    /**
     * Versi lama (sudah digantikan) dan draf juga punya bentrok untuk Andi,
     * tetapi tidak dihitung. Versi berlaku: kelompok PJOK 1 Senin jam ke-2,
     * bersamaan dengan kelompok BIO 1. Versi terjadwal: PJOK 1 Selasa jam
     * ke-1, bersamaan dengan X-A MTK yang diajar berdua (team teaching,
     * disebut sekali).
     */
    private function versiBentrokAnggota(): void
    {
        $partner = $this->penugasan($this->xa, $this->mtk, $this->darto);
        $this->versi('2026-11-30', [[Hari::Senin, 3, $this->pjok], [Hari::Senin, 3, $this->mtkXa]]);
        $this->versi('2026-12-07', [[Hari::Senin, 2, $this->pjok], [Hari::Senin, 2, $this->bio], [Hari::Senin, 1, $this->mtkXa]]);
        $this->versi('2026-12-14', [[Hari::Selasa, 1, $this->pjok], [Hari::Selasa, 1, $this->mtkXa], [Hari::Selasa, 1, $partner]]);
        $draf = VersiRoster::factory()->create(['semester_id' => $this->ganjil->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $draf->id, 'hari' => Hari::Kamis, 'jam_ke' => 1, 'penugasan_mengajar_id' => null, 'kelompok_mapel_pilihan_id' => $this->pjok->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $draf->id, 'hari' => Hari::Kamis, 'jam_ke' => 1, 'penugasan_mengajar_id' => $this->mtkXa->id]);
    }

    /**
     * @param  list<string>  $pesan
     */
    private function assertKonfirmasi(array $pesan, Closure $operasi): void
    {
        try {
            $operasi();
            $this->fail('Seharusnya ditolak sampai dikonfirmasi.');
        } catch (ValidationException $exception) {
            $this->assertSame(['konfirmasi' => $pesan], $exception->errors());
        }
    }

    private function anggota(KelompokMapelPilihan $kelompok, Siswa $siswa): bool
    {
        return AnggotaKelompokMapelPilihan::query()->where('kelompok_id', $kelompok->id)->where('siswa_id', $siswa->id)->exists();
    }

    /**
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function versi(string $berlakuMulai, array $isi): VersiRoster
    {
        $versi = VersiRoster::factory()->terbit($berlakuMulai)->create(['semester_id' => $this->ganjil->id]);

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

    private function kelompok(string $kode, string $nama, Ptk $ptk): KelompokMapelPilihan
    {
        return KelompokMapelPilihan::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tingkat' => Tingkat::X,
            'mata_pelajaran_id' => MataPelajaran::factory()->pilihan()->create(['kode' => $kode, 'nama' => $kode])->id,
            'nama' => $nama,
            'ptk_id' => $ptk->id,
            'jp' => 1,
        ]);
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

    private function guru(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create();
    }
}
