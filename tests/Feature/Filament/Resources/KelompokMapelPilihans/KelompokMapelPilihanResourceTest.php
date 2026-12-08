<?php

namespace Tests\Feature\Filament\Resources\KelompokMapelPilihans;

use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\MataPelajaranService;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Services\PtkService;
use App\Domains\People\Services\SiswaService;
use App\Filament\Resources\KelompokMapelPilihans\KelompokMapelPilihanResource;
use App\Filament\Resources\KelompokMapelPilihans\Pages\CreateKelompokMapelPilihan;
use App\Filament\Resources\KelompokMapelPilihans\Pages\EditKelompokMapelPilihan;
use App\Filament\Resources\KelompokMapelPilihans\Pages\ListKelompokMapelPilihans;
use App\Filament\Resources\KelompokMapelPilihans\RelationManagers\AnggotaKelompokRelationManager;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Kelompok Mapel Pilihan screen: groups per semester (the active one by
 * default), and on a group's page its members, added one by one or several
 * at once from a list filtered by rombel, with a report per student.
 */
class KelompokMapelPilihanResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * Batas query satu pembaruan form tambah anggota yang menampilkan
     * peringatan roster, untuk satu maupun 30 siswa.
     */
    private const int BATAS_QUERY_SATU_SISWA = 90;

    private User $operator;

    private Semester $ganjil;

    private Semester $lama;

    private Rombel $xia;

    private Rombel $xib;

    private MataPelajaran $biologi;

    private Ptk $hafida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $service = app(TahunAjaranService::class);
        $lalu = $service->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        $aktif = $service->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $service->activate(User::factory()->superAdmin()->create(), $aktif);
        $this->ganjil = $aktif->semester()->where('jenis', 'ganjil')->sole();
        $this->lama = $lalu->semester()->where('jenis', 'genap')->sole();
        $this->operator = User::factory()->operator()->create();
        $this->xia = app(RombelService::class)->create(['tahun_ajaran_id' => $aktif->id, 'tingkat' => 11, 'penanda' => 'A']);
        $this->xib = app(RombelService::class)->create(['tahun_ajaran_id' => $aktif->id, 'tingkat' => 11, 'penanda' => 'B']);
        $this->biologi = MataPelajaran::factory()->pilihan()->create(['kode' => 'BIO', 'nama' => 'Biologi']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
    }

    public function test_operator_opens_the_pages_and_a_user_without_role_cannot(): void
    {
        $kelompok = $this->kelompok('BIO 1');

        $this->actingAs($this->operator);
        $this->get(KelompokMapelPilihanResource::getUrl('index'))->assertOk()->assertSee('Kelompok Mapel Pilihan');
        $this->get(KelompokMapelPilihanResource::getUrl('create'))->assertOk();
        $this->get(KelompokMapelPilihanResource::getUrl('edit', ['record' => $kelompok]))->assertOk();

        $this->actingAs(User::factory()->create());
        $this->get(KelompokMapelPilihanResource::getUrl('index'))->assertForbidden();
        $this->get(KelompokMapelPilihanResource::getUrl('edit', ['record' => $kelompok]))->assertForbidden();
    }

    public function test_the_list_shows_the_active_semester_with_the_members_against_the_capacity(): void
    {
        $this->actingAs($this->operator);
        $kelompok = $this->kelompok('BIO 1', kapasitas: 25);
        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $kelompok, $this->siswa('Budi', $this->xia));
        $dulu = KelompokMapelPilihan::factory()->create(['semester_id' => $this->lama->id, 'mata_pelajaran_id' => $this->biologi->id, 'ptk_id' => $this->hafida->id]);

        Livewire::test(ListKelompokMapelPilihans::class)
            ->assertCanSeeTableRecords([$kelompok])
            ->assertCanNotSeeTableRecords([$dulu])
            ->assertTableColumnStateSet('anggota', '1 dari 25', $kelompok)
            ->assertTableColumnStateSet('mapel', 'BIO Biologi', $kelompok)
            ->assertTableColumnStateSet('nomor', 1, $kelompok);
    }

    public function test_operator_creates_and_changes_a_group_through_the_form(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(CreateKelompokMapelPilihan::class)
            ->assertSchemaStateSet(['semester_id' => $this->ganjil->id])
            ->fillForm(['tingkat' => 11, 'mata_pelajaran_id' => $this->biologi->id, 'nama' => 'BIO 1', 'ptk_id' => $this->hafida->id, 'jp' => 4, 'kapasitas' => 25])
            ->call('create')
            ->assertHasNoFormErrors();

        $kelompok = KelompokMapelPilihan::query()->sole();

        Livewire::test(EditKelompokMapelPilihan::class, ['record' => $kelompok->getRouteKey()])
            ->assertFormFieldDisabled('mata_pelajaran_id')
            ->fillForm(['nama' => 'BIO A', 'ptk_id' => $this->hafida->id, 'jp' => 3, 'kapasitas' => 30])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['BIO A', 3, 30], [$kelompok->fresh()->nama, $kelompok->fresh()->jp, $kelompok->fresh()->kapasitas]);
    }

    public function test_a_subject_that_is_not_pilihan_is_shown_on_its_field(): void
    {
        $this->actingAs($this->operator);
        $matematika = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);

        Livewire::test(CreateKelompokMapelPilihan::class)
            ->fillForm(['tingkat' => 11, 'mata_pelajaran_id' => $matematika->id, 'nama' => 'MTK 1', 'ptk_id' => $this->hafida->id, 'jp' => 4])
            ->call('create')
            ->assertHasFormErrors(['mata_pelajaran_id']);
    }

    public function test_mapel_yang_dinonaktifkan_saat_form_terbuka_memberi_pesan_dengan_arahan(): void
    {
        $this->actingAs($this->operator);

        $halaman = Livewire::test(CreateKelompokMapelPilihan::class)
            ->fillForm(['tingkat' => 11, 'mata_pelajaran_id' => $this->biologi->id, 'nama' => 'BIO 1', 'ptk_id' => $this->hafida->id, 'jp' => 4]);
        app(MataPelajaranService::class)->deactivate($this->operator, $this->biologi);
        $halaman->call('create');

        $this->assertSame(['Biologi sedang tidak aktif. Pilih mata pelajaran lain.'], $halaman->errors()->get('data.mata_pelajaran_id'));
        $this->assertSame(0, KelompokMapelPilihan::query()->count());
    }

    public function test_guru_yang_dinonaktifkan_saat_form_terbuka_memberi_pesan_yang_jelas(): void
    {
        $this->actingAs($this->operator);
        $isian = ['tingkat' => 11, 'mata_pelajaran_id' => $this->biologi->id, 'nama' => 'BIO 1', 'ptk_id' => $this->hafida->id, 'jp' => 4];

        $halaman = Livewire::test(CreateKelompokMapelPilihan::class)->fillForm($isian);
        app(PtkService::class)->ubahStatus($this->operator, $this->hafida, ['status' => 'mutasi', 'tanggal_keluar' => '2026-11-26', 'keterangan_keluar' => 'Mutasi']);
        $halaman->call('create');
        $this->assertSame(['Guru ini baru saja dinonaktifkan. Pilih guru lain.'], $halaman->errors()->get('data.ptk_id'));

        $this->assertSame(0, KelompokMapelPilihan::query()->count());
    }

    public function test_siswa_yang_dinonaktifkan_saat_form_anggota_terbuka_memberi_pesan_yang_jelas(): void
    {
        $this->actingAs($this->operator);
        $kelompok = $this->kelompok('BIO 1');
        $budi = $this->siswa('Budi', $this->xia);

        $halaman = $this->relationManager($kelompok)
            ->mountAction(TestAction::make('tambah')->table())
            ->fillForm(['siswa_id' => $budi->id]);
        app(SiswaService::class)->ubahStatus($this->operator, $budi, ['status' => 'mutasi_keluar', 'tanggal_keluar' => '2026-11-26', 'keterangan_keluar' => 'Pindah sekolah']);
        $halaman->callMountedAction();

        $this->assertSame(['Siswa ini baru saja dinonaktifkan atau sudah masuk kelompok lain untuk mapel ini. Pilih siswa lain.'], $halaman->errors()->get('mountedActions.0.data.siswa_id'));
        $this->assertSame(0, AnggotaKelompokMapelPilihan::query()->count());
    }

    public function test_members_are_added_one_by_one_and_several_at_once_with_a_report(): void
    {
        $this->actingAs($this->operator);
        $kelompok = $this->kelompok('BIO 1', kapasitas: 2);
        $budi = $this->siswa('Budi', $this->xia);
        $citra = $this->siswa('Citra', $this->xib);
        $dewi = $this->siswa('Dewi', $this->xib);

        $this->relationManager($kelompok)
            ->callAction(TestAction::make('tambah')->table(), ['siswa_id' => $budi->id])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('tambahSekaligus')->table(), ['rombel_id' => $this->xib->id, 'siswa_id' => [$citra->id, $dewi->id]])
            ->assertNotified('1 siswa ditambahkan, 1 gagal');

        $this->assertSame([$budi->id, $citra->id], AnggotaKelompokMapelPilihan::query()->orderBy('id')->pluck('siswa_id')->all());
    }

    public function test_a_member_who_clashes_with_the_roster_is_warned_and_must_be_confirmed(): void
    {
        $this->actingAs($this->operator);
        $kelompok = $this->kelompok('BIO 1');
        $budi = $this->siswa('Budi', $this->xia);
        $citra = $this->siswa('Citra', $this->xia);
        $penugasan = PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'rombel_id' => $this->xia->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika'])->id,
        ]);
        $versi = VersiRoster::factory()->terbit('2026-11-23')->create(['semester_id' => $this->ganjil->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::Senin, 'jam_ke' => 1, 'penugasan_mengajar_id' => null, 'kelompok_mapel_pilihan_id' => $kelompok->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::Senin, 'jam_ke' => 1, 'penugasan_mengajar_id' => $penugasan->id]);

        $this->relationManager($kelompok)
            ->mountAction(TestAction::make('tambah')->table())
            ->setActionData(['siswa_id' => $budi->id])
            ->assertMountedActionModalSee('Budi (XI-A): Senin jam ke-1 bentrok dengan XI-A Matematika.')
            ->callMountedAction()
            ->assertHasFormErrors(['konfirmasi'])
            ->setActionData(['konfirmasi' => true])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('tambahSekaligus')->table(), ['rombel_id' => $this->xia->id, 'siswa_id' => [$citra->id]])
            ->assertNotified('0 siswa ditambahkan, 1 gagal');

        $this->assertSame([$budi->id], AnggotaKelompokMapelPilihan::query()->pluck('siswa_id')->all());
    }

    public function test_the_member_list_shows_how_many_pilihan_subjects_each_student_takes(): void
    {
        $this->actingAs($this->operator);
        $kimia = MataPelajaran::factory()->pilihan()->create(['kode' => 'KIM', 'nama' => 'Kimia']);
        $bio = $this->kelompok('BIO 1');
        $kim = app(KelompokMapelPilihanService::class)->buat($this->operator, ['semester_id' => $this->ganjil->id, 'tingkat' => 11, 'mata_pelajaran_id' => $kimia->id, 'nama' => 'KIM 1', 'ptk_id' => $this->hafida->id, 'jp' => 4, 'kapasitas' => null]);
        $budi = $this->siswa('Budi', $this->xia);
        $anggota = app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $bio, $budi);
        app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $kim, $budi);

        $this->relationManager($bio)
            ->assertCanSeeTableRecords([$anggota])
            ->assertTableColumnStateSet('rombel', 'XI-A', $anggota)
            ->assertTableColumnStateSet('jumlah_pilihan', 2, $anggota);
    }

    public function test_an_active_member_can_be_taken_out(): void
    {
        $this->actingAs($this->operator);
        $kelompok = $this->kelompok('BIO 1');
        $anggota = app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $kelompok, $this->siswa('Budi', $this->xia));

        $this->relationManager($kelompok)
            ->callAction(TestAction::make('keluarkan')->table($anggota));

        $this->assertNull($anggota->fresh());
    }

    public function test_a_group_of_an_earlier_semester_offers_no_change(): void
    {
        $this->actingAs($this->operator);
        $dulu = KelompokMapelPilihan::factory()->create(['semester_id' => $this->lama->id, 'mata_pelajaran_id' => $this->biologi->id, 'ptk_id' => $this->hafida->id]);

        Livewire::test(ListKelompokMapelPilihans::class)
            ->filterTable('semester_id', $this->lama->id)
            ->assertCanSeeTableRecords([$dulu])
            ->assertActionHidden(TestAction::make('hapus')->table($dulu));

        $this->relationManager($dulu)
            ->assertActionHidden(TestAction::make('tambah')->table())
            ->assertActionHidden(TestAction::make('tambahSekaligus')->table());
    }

    /**
     * Memilih satu siswa yang bentrok memuat roster sekali, berapa pun isi
     * roster: jumlah query pembaruan form punya batas atas tetap.
     */
    public function test_choosing_one_member_reads_the_roster_with_a_fixed_number_of_queries(): void
    {
        $this->actingAs($this->operator);
        $kelompok = $this->kelompok('BIO 1');
        $budi = $this->siswa('Budi', $this->xia);
        $this->rosterPadat($kelompok);
        $halaman = $this->relationManager($kelompok)->mountAction(TestAction::make('tambah')->table());

        $jumlah = $this->jumlahQuery(fn () => $halaman->setActionData(['siswa_id' => $budi->id]));

        $this->assertLessThanOrEqual(self::BATAS_QUERY_SATU_SISWA, $jumlah, "{$jumlah} query");
        $halaman->assertMountedActionModalSee('Budi (XI-A): Senin jam ke-1 bentrok dengan XI-A Mapel 1.');
    }

    /**
     * Tambah sekaligus 30 siswa yang semuanya bentrok: roster dimuat sekali
     * dan rombel serta kelompok siswa dibaca sekaligus, jadi batasnya sama
     * dengan memilih satu siswa.
     */
    public function test_choosing_thirty_members_at_once_reads_the_roster_with_a_fixed_number_of_queries(): void
    {
        $this->actingAs($this->operator);
        $kelompok = $this->kelompok('BIO 1');
        $siswa = array_map(fn (int $nomor): int => (int) $this->siswa(sprintf('Siswa %02d', $nomor), $this->xia)->getKey(), range(1, 30));
        $this->rosterPadat($kelompok);
        $halaman = $this->relationManager($kelompok)
            ->mountAction(TestAction::make('tambahSekaligus')->table())
            ->setActionData(['rombel_id' => $this->xia->id]);

        $jumlah = $this->jumlahQuery(fn () => $halaman->setActionData(['siswa_id' => $siswa]));

        $this->assertLessThanOrEqual(self::BATAS_QUERY_SATU_SISWA, $jumlah, "{$jumlah} query");
        $halaman->assertMountedActionModalSee('Siswa 30 (XI-A): Senin jam ke-1 bentrok dengan XI-A Mapel 1.');
    }

    /**
     * Roster terbit dengan kelompok itu di Senin jam ke-1 bersama XI-A
     * Mapel 1, dan 20 jam pelajaran XI-A lain (Mapel 1 sampai Mapel 20).
     */
    private function rosterPadat(KelompokMapelPilihan $kelompok): void
    {
        $versi = VersiRoster::factory()->terbit('2026-11-23')->create(['semester_id' => $this->ganjil->id]);
        EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::Senin, 'jam_ke' => 1, 'penugasan_mengajar_id' => null, 'kelompok_mapel_pilihan_id' => $kelompok->id]);

        foreach (range(1, 20) as $nomor) {
            $penugasan = PenugasanMengajar::factory()->create([
                'semester_id' => $this->ganjil->id,
                'rombel_id' => $this->xia->id,
                'mata_pelajaran_id' => MataPelajaran::factory()->create(['kode' => "M{$nomor}", 'nama' => "Mapel {$nomor}"])->id,
            ]);
            EntriRoster::factory()->create(['versi_roster_id' => $versi->id, 'hari' => Hari::from(intdiv($nomor - 1, 5) + 1), 'jam_ke' => ($nomor - 1) % 5 + 1, 'penugasan_mengajar_id' => $penugasan->id]);
        }
    }

    private function jumlahQuery(Closure $operasi): int
    {
        $jumlah = 0;
        DB::listen(function () use (&$jumlah): void {
            $jumlah++;
        });

        $operasi();

        return $jumlah;
    }

    private function relationManager(KelompokMapelPilihan $kelompok): mixed
    {
        return Livewire::test(AnggotaKelompokRelationManager::class, ['ownerRecord' => $kelompok, 'pageClass' => EditKelompokMapelPilihan::class]);
    }

    private function kelompok(string $nama, ?int $kapasitas = null): KelompokMapelPilihan
    {
        return app(KelompokMapelPilihanService::class)->buat($this->operator, ['semester_id' => $this->ganjil->id, 'tingkat' => 11, 'mata_pelajaran_id' => $this->biologi->id, 'nama' => $nama, 'ptk_id' => $this->hafida->id, 'jp' => 4, 'kapasitas' => $kapasitas]);
    }

    private function siswa(string $nama, Rombel $rombel): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        app(PenempatanRombelService::class)->tempatkan($this->operator, $siswa, $rombel);

        return $siswa;
    }
}
