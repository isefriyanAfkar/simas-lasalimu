<?php

namespace Tests\Feature\Database;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\ContohRosterBentrokSeeder;
use Database\Seeders\ContohRosterSeeder;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * ContohRosterSeeder dan ContohRosterBentrokSeeder: roster contoh lewat
 * Service, aman dijalankan dua kali, ditolak di production. Hari ini Senin
 * 7 Desember 2026 pukul 06.30 WIB, di dalam Ganjil 2026/2027 (semester
 * aktif). Senin sampai Jumat memakai pola dengan 6 jam pelajaran.
 */
class ContohRosterSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Semester $ganjil;

    private Rombel $xa;

    private Rombel $xb;

    private MataPelajaran $mtk;

    private Ptk $hafida;

    private Ptk $darto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        User::factory()->superAdmin()->create();
        $this->operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->xb = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);
        $this->siswa('Andi', $this->xa);
        $this->siswa('Citra', $this->xa);
        $this->siswa('Budi', $this->xb);
        $this->mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika', 'urutan' => 1]);
        MataPelajaran::factory()->create(['kode' => 'ENG', 'nama' => 'Bahasa Inggris', 'urutan' => 2]);
        MataPelajaran::factory()->pilihan()->create(['kode' => 'PJOK', 'nama' => 'Pendidikan Jasmani']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
        $this->darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
    }

    public function test_it_publishes_a_roster_without_clashes_through_the_services(): void
    {
        $this->jadwalMingguan();

        $this->seedContoh(ContohRosterSeeder::class);

        $versi = VersiRoster::query()->sole();
        $this->assertSame([RosterService::STATUS_TERJADWAL, '2026-12-07'], [app(RosterService::class)->statusVersi($this->ganjil)[$versi->id], $versi->berlaku_mulai?->toDateString()]);
        $this->assertSame([
            'Senin' => [
                'Jam ke-1: X-A Matematika (Hafida)',
                'Jam ke-2: X-A Matematika (Hafida)',
                'Jam ke-3: X-A Bahasa Inggris (Darto)',
                'Jam ke-4: X-A Bahasa Inggris (Darto)',
                'Jam ke-5: X-B Matematika (Darto)',
                'Jam ke-6: X-B Matematika (Darto)',
            ],
            'Selasa' => [
                'Jam ke-1: X-B Bahasa Inggris (Hafida)',
                'Jam ke-2: X-B Bahasa Inggris (Hafida)',
                'Jam ke-3: kelompok PJOK 1 (–) · Contoh 1 (Hafida)',
                'Jam ke-4: kelompok PJOK 1 (–) · Contoh 1 (Hafida)',
            ],
        ], app(RosterService::class)->isiPerHari($versi));

        $kelompok = KelompokMapelPilihan::query()->sole();
        $this->assertSame(['Andi', 'Budi'], app(PenugasanGuru::class)->anggotaKelompok($kelompok)->map(fn (Siswa $siswa): string => $siswa->user->name)->all());
        $this->assertSame(4, PenugasanMengajar::query()->count());
    }

    public function test_it_uses_a_running_assignment_that_already_exists(): void
    {
        $this->jadwalMingguan();
        PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $this->xa->id,
            'mata_pelajaran_id' => $this->mtk->id,
            'ptk_id' => $this->darto->id,
            'jp' => 4,
        ]);

        $this->seedContoh(ContohRosterSeeder::class);

        $this->assertSame(4, PenugasanMengajar::query()->count());
        $this->assertSame('Jam ke-1: X-A Matematika (Darto)', app(RosterService::class)->isiPerHari(VersiRoster::query()->sole())['Senin'][0]);
    }

    public function test_a_second_run_creates_nothing(): void
    {
        $this->jadwalMingguan();
        $this->seedContoh(ContohRosterSeeder::class);
        $jumlah = $this->jumlah();

        $this->seedContoh(ContohRosterSeeder::class);

        $this->assertSame($jumlah, $this->jumlah());
    }

    public function test_it_needs_two_active_teachers(): void
    {
        $this->jadwalMingguan();
        $this->darto->delete();

        $this->assertGagal('Seeder contoh roster butuh paling sedikit 2 guru aktif.', ContohRosterSeeder::class);
    }

    public function test_it_needs_a_weekly_schedule(): void
    {
        $this->assertGagal('Jadwal jam pelajaran mingguan masih kosong atau kurang. Jalankan dulu: php artisan db:seed --class=ContohPolaJamSeeder', ContohRosterSeeder::class);
        $this->assertSame([0, 0], [PenugasanMengajar::query()->count(), VersiRoster::query()->count()]);
    }

    public function test_it_needs_a_super_admin_to_act_as(): void
    {
        $this->jadwalMingguan();
        User::query()->role('super_admin')->get()->each(fn (User $user) => $user->removeRole('super_admin'));

        $this->assertGagal('Buat akun super admin dulu (php artisan simas:buat-super-admin).', ContohRosterSeeder::class);
    }

    public function test_it_is_refused_in_production(): void
    {
        $this->jadwalMingguan();
        $this->app['env'] = 'production';

        $this->assertGagal('Seeder contoh roster tidak boleh dijalankan di production.', ContohRosterSeeder::class);
        $this->assertGagal('Seeder contoh roster bentrok tidak boleh dijalankan di production.', ContohRosterBentrokSeeder::class);
        $this->assertSame(0, VersiRoster::query()->count());
    }

    /**
     * Mengisi jam menolak bentrok, jadi bentrok dibuat seperti di sekolah:
     * kelompok "Contoh Bentrok" dijadwalkan pada jam pelajaran X-A saat masih
     * kosong, lalu seorang siswa X-A masuk kelompok itu. Andi sudah di
     * "Contoh 1" (mapel yang sama), jadi yang masuk Citra. Senin jam ke-1 dan
     * ke-2 dilewati karena guru kelompok (Hafida) sedang mengajar X-A
     * Matematika.
     */
    public function test_the_clash_seeder_makes_a_copied_draft_with_a_student_clash(): void
    {
        $this->jadwalMingguan();
        $this->seedContoh(ContohRosterSeeder::class);
        $terbit = VersiRoster::query()->sole();

        $this->seedContoh(ContohRosterBentrokSeeder::class);

        $draf = VersiRoster::query()->whereKeyNot($terbit->id)->sole();
        $this->assertSame($terbit->id, $draf->disalin_dari_id);
        $this->assertSame(
            ['Senin jam ke-3: 1 siswa ada di X-A Bahasa Inggris dan kelompok PJOK 2 (–) · Contoh Bentrok sekaligus (Citra).'],
            app(RosterService::class)->pratinjauTerbit($draf, '2026-12-14')['galat'],
        );

        $jumlah = $this->jumlah();
        $this->seedContoh(ContohRosterBentrokSeeder::class);
        $this->assertSame($jumlah, $this->jumlah());
    }

    public function test_the_clash_seeder_needs_a_published_roster(): void
    {
        $this->jadwalMingguan();

        $this->assertGagal('Belum ada roster terbit di semester aktif. Jalankan dulu: php artisan db:seed --class=ContohRosterSeeder', ContohRosterBentrokSeeder::class);
    }

    public function test_the_clash_seeder_stops_when_its_group_still_has_members(): void
    {
        $this->jadwalMingguan();
        $this->seedContoh(ContohRosterSeeder::class);
        $this->seedContoh(ContohRosterBentrokSeeder::class);
        $draf = VersiRoster::query()->where('status', 'draf')->sole();
        app(RosterService::class)->hapusDraf($this->operator, $draf);

        $this->assertGagal('Kelompok "Contoh Bentrok" dari percobaan sebelumnya masih punya anggota. Keluarkan anggotanya di halaman Kelompok Mapel Pilihan, lalu jalankan lagi.', ContohRosterBentrokSeeder::class);
        $this->assertSame(0, VersiRoster::query()->where('status', 'draf')->count());
    }

    private function jadwalMingguan(): void
    {
        $pola = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => array_map(
            fn (int $jam): array => ['jenis' => 'pelajaran', 'mulai' => sprintf('%02d:00', 6 + $jam), 'selesai' => sprintf('%02d:45', 6 + $jam)],
            range(1, 6),
        )]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $pola->id]);
        }
    }

    /**
     * @return list<int>
     */
    private function jumlah(): array
    {
        return [
            PenugasanMengajar::query()->count(),
            KelompokMapelPilihan::query()->count(),
            VersiRoster::query()->count(),
            EntriRoster::query()->count(),
            Activity::query()->count(),
        ];
    }

    /**
     * @param  class-string  $seeder
     */
    private function assertGagal(string $pesan, string $seeder): void
    {
        try {
            $this->seedContoh($seeder);
            $this->fail("Seeder tidak menolak: {$pesan}");
        } catch (RuntimeException $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    /**
     * @param  class-string  $seeder
     */
    private function seedContoh(string $seeder): void
    {
        $this->artisan('db:seed', ['--class' => $seeder, '--force' => true])->assertSuccessful();
    }

    private function siswa(string $nama, Rombel $rombel): void
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        app(PenempatanRombelService::class)->tempatkan($this->operator, $siswa, $rombel);
    }
}
