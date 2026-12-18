<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Enums\StatusVersiRoster;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\DokumenRoster;
use App\Domains\Academic\Services\HasilPdf;
use App\Domains\Academic\Services\IsiCetakRoster;
use App\Domains\Academic\Services\PdfRoster;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Services\SidikDibuka;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Filament\Pages\KelolaRosterPelajaran;
use App\Filament\Pages\SusunRoster;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Dompdf\Exception as DompdfException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Halaman Roster Pelajaran: versi roster per semester, dengan Buat draf,
 * Terbitkan, Batalkan, Hapus draf, dan Lihat isi lewat RosterService. Hari
 * ini Senin 7 Desember 2026 pukul 06.30 WIB, di dalam Ganjil 2026/2027
 * (semester aktif, sampai 31 Desember). Senin sampai Jumat memakai pola
 * Reguler (2 jam pelajaran, jam pertama 07.00).
 */
class RosterPelajaranPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Semester $ganjil;

    private Semester $genap;

    private Rombel $xa;

    private Rombel $xb;

    private MataPelajaran $mtk;

    private Ptk $hafida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->genap = $tahunAjaran->semester()->where('jenis', 'genap')->sole();
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->xb = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);
        $this->mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();

        $reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }
    }

    public function test_super_admin_and_operator_open_the_page(): void
    {
        foreach ([User::factory()->superAdmin()->create(), $this->operator] as $user) {
            $this->actingAs($user)
                ->get(KelolaRosterPelajaran::getUrl())
                ->assertOk()
                ->assertSeeText('Roster Pelajaran');
        }
    }

    /**
     * @return array<string, array{Peran|null}>
     */
    public static function bukanPengelola(): array
    {
        return [
            'petugas presensi' => [Peran::PetugasPresensi],
            'perangkat presensi' => [Peran::PerangkatPresensi],
            'tanpa role' => [null],
        ];
    }

    #[DataProvider('bukanPengelola')]
    public function test_other_roles_get_403(?Peran $peran): void
    {
        $user = User::factory()->create();

        if ($peran !== null) {
            $user->assignRole($peran->value);
        }

        $this->actingAs($user)
            ->get(KelolaRosterPelajaran::getUrl())
            ->assertForbidden();
    }

    /**
     * shield:generate akan membuat izin halaman untuknya; aksesnya mengikuti
     * VersiRosterPolicy.
     */
    public function test_the_page_is_excluded_from_shield(): void
    {
        $this->assertContains(KelolaRosterPelajaran::class, config('filament-shield.pages.exclude'));
    }

    public function test_a_semester_without_a_roster_says_what_to_do(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertSeeText('Belum ada roster untuk semester ini. Buat draf, lalu terbitkan.');
    }

    public function test_the_list_shows_the_versions_of_the_chosen_semester_with_their_status(): void
    {
        $this->actingAs($this->operator);
        $penugasan = $this->penugasan($this->xa, jp: 2);
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $penugasan], [Hari::Selasa, 1, $penugasan]]);
        $terjadwal = $this->versi($this->ganjil, '2026-12-14', [[Hari::Senin, 2, $penugasan]], disalinDari: $berlaku);
        $draf = $this->versi($this->ganjil, null, []);
        $genap = $this->versi($this->genap, '2027-01-04', []);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertCanSeeTableRecords([$berlaku, $terjadwal, $draf], inOrder: true)
            ->assertCanNotSeeTableRecords([$genap])
            ->assertTableColumnFormattedStateSet('status', 'Berlaku', $berlaku)
            ->assertTableColumnFormattedStateSet('status', 'Terjadwal', $terjadwal)
            ->assertTableColumnFormattedStateSet('status', 'Draf', $draf)
            ->assertTableColumnFormattedStateSet('berlaku_mulai', '30 Nov 2026', $berlaku)
            ->assertTableColumnFormattedStateSet('jumlah_jam', '2', $berlaku)
            ->assertTableColumnFormattedStateSet('disalin_dari', 'Roster mulai 30 Nov 2026', $terjadwal)
            ->filterTable('semester_id', $this->genap->id)
            ->assertCanSeeTableRecords([$genap])
            ->assertCanNotSeeTableRecords([$berlaku, $terjadwal, $draf]);
    }

    /**
     * Semester pilihan dibaca sekali per permintaan, berapa pun versi dan
     * kolom yang menanyakannya.
     */
    public function test_the_chosen_semester_is_read_once_per_request(): void
    {
        $this->actingAs($this->operator);
        $penugasan = $this->penugasan($this->xa, jp: 2);
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $penugasan]]);
        $this->versi($this->ganjil, '2026-12-14', [[Hari::Senin, 2, $penugasan]], disalinDari: $berlaku);
        $this->versi($this->ganjil, null, []);
        $baca = 0;
        DB::listen(function (QueryExecuted $query) use (&$baca): void {
            if (str_starts_with($query->sql, 'select * from `semester` where `semester`.`id` = ?')) {
                $baca++;
            }
        });

        Livewire::test(KelolaRosterPelajaran::class);

        $this->assertSame(1, $baca);
    }

    public function test_the_semester_choices_are_the_active_one_and_later(): void
    {
        $this->actingAs($this->operator);
        app(TahunAjaranService::class)->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-26']);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertTableFilterExists('semester_id', fn ($filter): bool => $filter->getOptions() === [
                $this->ganjil->id => 'Ganjil 2026/2027',
                $this->genap->id => 'Genap 2026/2027',
            ]);
    }

    public function test_an_empty_draft_is_made_through_the_service(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction('buatDraf')
            ->assertSchemaStateSet(['salin' => false])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Draf roster Ganjil 2026/2027 dibuat');

        $draf = VersiRoster::query()->sole();
        $this->assertSame([$this->ganjil->id, StatusVersiRoster::Draf, null], [$draf->semester_id, $draf->status, $draf->disalin_dari_id]);
    }

    public function test_a_draft_copies_the_latest_published_version_by_default(): void
    {
        $this->actingAs($this->operator);
        $terbit = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa)]]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction('buatDraf')
            ->assertSchemaStateSet(['salin' => true])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $draf = VersiRoster::query()->where('status', StatusVersiRoster::Draf->value)->sole();
        $this->assertSame([$terbit->id, 1], [$draf->disalin_dari_id, $draf->entri()->count()]);
    }

    public function test_a_draft_is_made_for_the_chosen_semester(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaRosterPelajaran::class)
            ->filterTable('semester_id', $this->genap->id)
            ->callAction('buatDraf', ['salin' => false])
            ->assertHasNoFormErrors();

        $this->assertSame($this->genap->id, VersiRoster::query()->sole()->semester_id);
    }

    public function test_buat_draf_is_hidden_while_the_semester_has_a_draft(): void
    {
        $this->actingAs($this->operator);
        $this->versi($this->ganjil, null, []);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertActionHidden('buatDraf')
            ->assertSeeText('Selesaikan atau hapus draf yang ada untuk membuat draf baru.')
            ->filterTable('semester_id', $this->genap->id)
            ->assertActionVisible('buatDraf')
            ->assertDontSeeText('Selesaikan atau hapus draf yang ada untuk membuat draf baru.');
    }

    public function test_each_action_shows_only_on_the_versions_it_fits(): void
    {
        $this->actingAs($this->operator);
        $berlaku = $this->versi($this->ganjil, '2026-11-30', []);
        $terjadwal = $this->versi($this->ganjil, '2026-12-14', []);
        $draf = $this->versi($this->ganjil, null, []);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertActionVisible(TestAction::make('terbitkan')->table($draf))
            ->assertActionHidden(TestAction::make('terbitkan')->table($terjadwal))
            ->assertActionVisible(TestAction::make('hapusDraf')->table($draf))
            ->assertActionHidden(TestAction::make('hapusDraf')->table($berlaku))
            ->assertActionVisible(TestAction::make('batalkan')->table($terjadwal))
            ->assertActionHidden(TestAction::make('batalkan')->table($berlaku))
            ->assertActionHidden(TestAction::make('batalkan')->table($draf))
            ->assertActionVisible(TestAction::make('lihatIsi')->table($berlaku))
            ->assertActionVisible(TestAction::make('susun')->table($draf))
            ->assertActionHasUrl(TestAction::make('susun')->table($draf), SusunRoster::getUrl(['semester' => $this->ganjil->id]))
            ->assertActionHidden(TestAction::make('susun')->table($berlaku));
    }

    /**
     * Versi Draf bukan dokumen resmi: "Cetak PDF" mengunduh pratinjau DRAF
     * di kertas pilihan.
     */
    public function test_cetak_pdf_versi_draf_mengunduh_pratinjau_di_kertas_pilihan(): void
    {
        $this->aturCetak();
        $draf = $this->versi($this->ganjil, null, [[Hari::Senin, 1, $this->penugasan($this->xb, jp: 1)]]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertActionHasLabel(TestAction::make('cetakPdf')->table($draf), 'Cetak PDF')
            ->callAction(TestAction::make('cetakPdf')->table($draf), data: ['kertas' => 'f4-tegak'])
            ->assertHasNoFormErrors()
            ->assertFileDownloaded('roster-ganjil-2026-2027-draf.pdf');
        $this->assertSame(0, DokumenResmi::query()->count());
    }

    /**
     * Versi Terbit tanpa dokumen aktif: "Ajukan persetujuan" dengan pilihan
     * kertas menyusun dan mengajukan dokumen resmi; tidak ada unduhan.
     */
    public function test_versi_terbit_diajukan_persetujuan_dengan_kertas_pilihan(): void
    {
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertActionHasLabel(TestAction::make('cetakPdf')->table($berlaku), 'Ajukan persetujuan')
            ->callAction(TestAction::make('cetakPdf')->table($berlaku), data: ['kertas' => 'a4-tegak'])
            ->assertHasNoFormErrors()
            ->assertNotified('Roster diajukan ke kepala sekolah untuk disetujui.')
            ->assertNoFileDownloaded();

        $dokumen = DokumenResmi::query()->sole();
        $this->assertSame(['roster-semester', $berlaku->id, StatusDokumen::Menunggu, ['kertas' => 'a4-tegak']], [$dokumen->jenis, $dokumen->sumber_id, $dokumen->status, $dokumen->isian]);
    }

    /**
     * Dokumen Menunggu: aksi berganti menjadi "Pratinjau", PDF DRAF dari isi
     * saat ini (nama berkas bertanda draf), tanpa QR.
     */
    public function test_dokumen_menunggu_menampilkan_pratinjau_draf(): void
    {
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $this->ajukan($berlaku);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertActionHasLabel(TestAction::make('cetakPdf')->table($berlaku), 'Pratinjau')
            ->callAction(TestAction::make('cetakPdf')->table($berlaku))
            ->assertFileDownloaded('roster-ganjil-2026-2027-mulai-2026-11-30-draf.pdf');
    }

    /**
     * Dokumen Disetujui: "Cetak PDF" dari salinan beku dengan QR; nama berkas
     * tanpa tanda draf.
     */
    public function test_dokumen_disetujui_dicetak_dari_salinan(): void
    {
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $this->setujui($this->ajukan($berlaku));
        config(['app.url' => 'https://simas.sekolah.id']);
        $asli = new GambarQr;
        $qr = Mockery::mock(GambarQr::class);
        $qr->shouldReceive('png')
            ->once()
            ->with(Mockery::pattern('#^https://simas\.sekolah\.id/verifikasi/[a-z2-7]{32}$#'))
            ->andReturnUsing(fn (string $alamat): string => $asli->png($alamat));
        $this->app->instance(GambarQr::class, $qr);

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertActionHasLabel(TestAction::make('cetakPdf')->table($berlaku), 'Cetak PDF')
            ->callAction(TestAction::make('cetakPdf')->table($berlaku))
            ->assertFileDownloaded('roster-ganjil-2026-2027-mulai-2026-11-30.pdf');
    }

    /**
     * Dokumen Ditolak atau Dicabut bersifat akhir: aksi kembali menjadi
     * "Ajukan persetujuan" dan membuat dokumen baru.
     */
    public function test_dokumen_ditolak_boleh_diajukan_lagi_sebagai_dokumen_baru(): void
    {
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $lama = $this->ajukan($berlaku);
        app(DokumenResmiService::class)->tolak($this->hafida->user, $lama, 'Perbaiki');

        Livewire::test(KelolaRosterPelajaran::class)
            ->assertActionHasLabel(TestAction::make('cetakPdf')->table($berlaku), 'Ajukan persetujuan')
            ->callAction(TestAction::make('cetakPdf')->table($berlaku), data: ['kertas' => 'f4-tegak'])
            ->assertNotified('Roster diajukan ke kepala sekolah untuk disetujui.');

        $this->assertSame([StatusDokumen::Ditolak, StatusDokumen::Menunggu], DokumenResmi::query()->orderBy('id')->get()->map->status->all());
    }

    /**
     * Kertas yang tidak muat (menurut PdfRoster::alasanTidakMuat) tampil
     * nonaktif dengan alasannya, dan bawaannya kertas pertama yang muat
     * dalam urutan F4 tegak, A4 tegak, F4 mendatar, A4 mendatar.
     */
    public function test_kertas_yang_tidak_muat_nonaktif_dengan_alasan_dan_bawaannya_yang_pertama_muat(): void
    {
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $this->app->instance(PdfRoster::class, new class extends PdfRoster
        {
            public function alasanTidakMuat(IsiCetakRoster $isi): array
            {
                return [
                    'f4-tegak' => 'F4 tegak: terlalu lebar untuk 15 rombel',
                    'a4-tegak' => 'A4 tegak: terlalu lebar untuk 15 rombel',
                ];
            }
        });

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('cetakPdf')->table($berlaku))
            ->assertSchemaStateSet(['kertas' => 'f4-mendatar'])
            ->assertFormFieldExists('kertas', 'mountedActionSchema0', function (Select $kertas): bool {
                return $kertas->getOptions() === [
                    'f4-tegak' => 'F4 tegak: terlalu lebar untuk 15 rombel',
                    'a4-tegak' => 'A4 tegak: terlalu lebar untuk 15 rombel',
                    'f4-mendatar' => 'F4 mendatar (330 × 215 mm)',
                    'a4-mendatar' => 'A4 mendatar (297 × 210 mm)',
                ] && $kertas->isOptionDisabled('f4-tegak', 'F4 tegak: terlalu lebar untuk 15 rombel')
                    && $kertas->isOptionDisabled('a4-tegak', 'A4 tegak: terlalu lebar untuk 15 rombel')
                    && ! $kertas->isOptionDisabled('f4-mendatar', 'F4 mendatar (330 × 215 mm)');
            })
            ->setActionData(['kertas' => 'f4-tegak'])
            ->callMountedAction()
            ->assertHasFormErrors(['kertas' => ['in']])
            ->assertNoFileDownloaded();
    }

    /**
     * Kalau tidak ada kertas yang muat, modal mengatakannya; kalau ada yang
     * muat, pesan itu tidak tampil.
     */
    public function test_modal_mengatakan_kalau_tidak_ada_kertas_yang_muat(): void
    {
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $pesan = 'Tidak ada kertas yang muat untuk roster ini. Lihat alasannya di setiap pilihan kertas.';
        $keterangan = fn (Select $kertas): array => array_map(
            fn (Component $satu): string => $satu instanceof Text ? (string) $satu->getContent() : '',
            $kertas->getChildSchema(Select::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [],
        );

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('cetakPdf')->table($berlaku))
            ->assertFormFieldExists('kertas', 'mountedActionSchema0', fn (Select $kertas): bool => ! in_array($pesan, $keterangan($kertas), true));

        $this->app->instance(PdfRoster::class, new class extends PdfRoster
        {
            public function alasanTidakMuat(IsiCetakRoster $isi): array
            {
                $alasan = [];

                foreach (KertasCetak::cases() as $kertas) {
                    $alasan[$kertas->value] = "{$kertas->nama()}: terlalu lebar untuk 40 rombel";
                }

                return $alasan;
            }
        });

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('cetakPdf')->table($berlaku))
            ->assertFormFieldExists('kertas', 'mountedActionSchema0', fn (Select $kertas): bool => $keterangan($kertas) === [$pesan]);
    }

    /**
     * Galat lain saat menghitung kertas yang muat (misalnya cache font tidak
     * bisa ditulis) dicatat ke log galat; modal tetap terbuka dengan semua
     * kertas aktif.
     */
    public function test_galat_menghitung_kertas_dicatat_dan_semua_kertas_aktif(): void
    {
        Exceptions::fake();
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $this->app->instance(PdfRoster::class, new class extends PdfRoster
        {
            public function alasanTidakMuat(IsiCetakRoster $isi): array
            {
                throw new DompdfException('Font cache tidak bisa ditulis');
            }
        });

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('cetakPdf')->table($berlaku))
            ->assertSchemaStateSet(['kertas' => 'f4-tegak'])
            ->assertFormFieldExists('kertas', 'mountedActionSchema0', fn (Select $kertas): bool => ! $kertas->isOptionDisabled('f4-tegak', 'F4 tegak (215 × 330 mm)'));

        Exceptions::assertReported(fn (DompdfException $galat): bool => $galat->getMessage() === 'Font cache tidak bisa ditulis');
    }

    /**
     * Isi cetak (DokumenRoster::untuk) disusun sekali per permintaan: sekali
     * saat modal dibuka, sekali saat mengunduh, walaupun formulir dan aksi
     * sama-sama memakainya.
     */
    public function test_isi_cetak_disusun_sekali_per_permintaan(): void
    {
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, null, [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $asli = app(DokumenRoster::class);
        $susun = 0;
        $tiruan = Mockery::mock(DokumenRoster::class);
        $tiruan->shouldReceive('untuk')->andReturnUsing(function (VersiRoster $versi) use ($asli, &$susun): IsiCetakRoster {
            $susun++;

            return $asli->untuk($versi);
        });
        $tiruan->shouldReceive('namaFile')->andReturnUsing(fn (VersiRoster $versi): string => $asli->namaFile($versi));
        $this->app->instance(DokumenRoster::class, $tiruan);

        $halaman = Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('cetakPdf')->table($berlaku));
        $this->assertSame(1, $susun, 'membuka modal');

        $susun = 0;
        $halaman->callMountedAction()
            ->assertFileDownloaded('roster-ganjil-2026-2027-draf.pdf');
        $this->assertSame(1, $susun, 'mengunduh');
    }

    /**
     * Kalau isi cetak belum bisa disusun (misalnya guru tanpa kode), modal
     * tetap terbuka dengan semua kertas aktif; penolakannya muncul saat
     * mengunduh.
     */
    public function test_semua_kertas_aktif_kalau_isi_cetak_belum_bisa_disusun(): void
    {
        $this->aturCetak();
        $this->hafida->update(['kode' => null]);
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('cetakPdf')->table($berlaku))
            ->assertSchemaStateSet(['kertas' => 'f4-tegak'])
            ->assertFormFieldExists('kertas', 'mountedActionSchema0', fn (Select $kertas): bool => ! $kertas->isOptionDisabled('f4-tegak', 'F4 tegak (215 × 330 mm)'));
    }

    /**
     * Galat saat dompdf menggambar (waktu atau memori habis) menjadi
     * notifikasi, bukan halaman galat.
     */
    public function test_galat_membuat_pdf_menjadi_notifikasi(): void
    {
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, null, [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $this->app->instance(PdfRoster::class, new PdfRoster(batasDetik: 0.0));

        Livewire::test(KelolaRosterPelajaran::class)
            ->callAction(TestAction::make('cetakPdf')->table($berlaku), data: ['kertas' => 'f4-tegak'])
            ->assertNotified('Waktu membuat PDF roster habis. Coba lagi beberapa saat lagi; kalau tetap gagal, hubungi admin.')
            ->assertNoFileDownloaded();
    }

    /**
     * Galat dompdf lain (bukan waktu atau memori) menjadi notifikasi umum,
     * dicatat ke log galat, tanpa unduhan.
     */
    public function test_galat_lain_saat_membuat_pdf_menjadi_notifikasi_dan_dicatat(): void
    {
        Exceptions::fake();
        $this->aturCetak();
        $berlaku = $this->versi($this->ganjil, null, [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);
        $this->app->instance(PdfRoster::class, new class extends PdfRoster
        {
            public function buat(IsiCetakRoster $isi, KertasCetak $kertas): HasilPdf
            {
                throw new DompdfException('Frame not found in cellmap');
            }
        });

        Livewire::test(KelolaRosterPelajaran::class)
            ->callAction(TestAction::make('cetakPdf')->table($berlaku), data: ['kertas' => 'f4-tegak'])
            ->assertNotified('Roster belum bisa dicetak karena PDF gagal dibuat. Coba lagi; kalau tetap gagal, hubungi admin.')
            ->assertNoFileDownloaded();

        Exceptions::assertReported(fn (DompdfException $galat): bool => $galat->getMessage() === 'Frame not found in cellmap');
    }

    public function test_cetak_pdf_ditolak_dengan_pesan_kalau_guru_belum_punya_kode(): void
    {
        $this->aturCetak();
        $this->hafida->update(['kode' => null]);
        $berlaku = $this->versi($this->ganjil, '2026-11-30', [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->callAction(TestAction::make('cetakPdf')->table($berlaku), data: ['kertas' => 'f4-tegak'])
            ->assertNotified('Guru berikut belum punya kode (nomor guru): Hafida. Isi kodenya di halaman Guru dan Staf.')
            ->assertNoFileDownloaded();
    }

    public function test_a_draft_is_published_from_the_earliest_date_by_default(): void
    {
        $this->actingAs($this->operator);
        $draf = $this->versi($this->ganjil, null, [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('terbitkan')->table($draf))
            ->assertSchemaStateSet(['berlaku_mulai' => '2026-12-07'])
            ->setActionData(['berlaku_mulai' => '2026-12-14'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Roster diterbitkan mulai 2026-12-14');

        $this->assertSame([StatusVersiRoster::Terbit, '2026-12-14'], [$draf->fresh()->status, $draf->fresh()->berlaku_mulai?->toDateString()]);
    }

    public function test_publishing_shows_the_errors_per_entry_and_refuses(): void
    {
        $this->actingAs($this->operator);
        $draf = $this->versi($this->ganjil, null, [
            [Hari::Selasa, 2, $this->penugasan($this->xa, jp: 1)],
            [Hari::Selasa, 2, $this->penugasan($this->xb, jp: 1)],
        ]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('terbitkan')->table($draf))
            ->setActionData(['berlaku_mulai' => '2026-12-14'])
            ->assertMountedActionModalSee('Selasa jam ke-2: Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.')
            ->callMountedAction()
            ->assertNotified('Selasa jam ke-2: Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.');

        $this->assertSame(StatusVersiRoster::Draf, $draf->fresh()->status);
    }

    public function test_a_refused_date_is_shown_on_its_field(): void
    {
        $this->actingAs($this->operator);
        $draf = $this->versi($this->ganjil, null, [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 1)]]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->callAction(TestAction::make('terbitkan')->table($draf), ['berlaku_mulai' => '2027-01-04'])
            ->assertHasFormErrors(['berlaku_mulai' => 'Tanggal berlaku harus di dalam semester (2026-07-13 sampai 2026-12-31).']);
    }

    public function test_hours_that_differ_from_the_jp_are_shown_and_must_be_confirmed(): void
    {
        $this->actingAs($this->operator);
        $draf = $this->versi($this->ganjil, null, [[Hari::Senin, 1, $this->penugasan($this->xa, jp: 2)]]);

        $halaman = Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('terbitkan')->table($draf))
            ->setActionData(['berlaku_mulai' => '2026-12-14'])
            ->assertMountedActionModalSee('X-A Matematika (Hafida): 1 jam di roster, JP 2.')
            ->callMountedAction()
            ->assertHasFormErrors(['konfirmasi']);

        $this->assertSame(StatusVersiRoster::Draf, $draf->fresh()->status);

        $halaman->setActionData(['konfirmasi' => true])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(StatusVersiRoster::Terbit, $draf->fresh()->status);
    }

    public function test_a_scheduled_version_is_cancelled_with_its_date_in_the_confirmation(): void
    {
        $this->actingAs($this->operator);
        $berlaku = $this->versi($this->ganjil, '2026-11-30', []);
        $terjadwal = $this->versi($this->ganjil, '2026-12-14', []);

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('batalkan')->table($terjadwal))
            ->assertMountedActionModalSee('Roster mulai 14 Des 2026 dibatalkan; roster yang berlaku sekarang tetap dipakai.')
            ->callMountedAction()
            ->assertNotified('Roster mulai 2026-12-14 dibatalkan');

        $this->assertSame([$berlaku->id], VersiRoster::query()->pluck('id')->all());
    }

    public function test_a_draft_is_deleted_with_its_hours_in_the_confirmation(): void
    {
        $this->actingAs($this->operator);
        $penugasan = $this->penugasan($this->xa);
        $draf = $this->versi($this->ganjil, null, [[Hari::Senin, 1, $penugasan], [Hari::Selasa, 1, $penugasan]]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('hapusDraf')->table($draf))
            ->assertMountedActionModalSee('Draf dan 2 jam isinya dihapus.')
            ->callMountedAction()
            ->assertNotified('Draf roster dihapus');

        $this->assertNull($draf->fresh());
    }

    public function test_the_content_of_a_version_is_shown_per_day(): void
    {
        $this->actingAs($this->operator);
        $versi = $this->versi($this->ganjil, '2026-11-30', [
            [Hari::Selasa, 2, $this->penugasan($this->xb)],
            [Hari::Senin, 1, $this->penugasan($this->xa)],
        ]);

        Livewire::test(KelolaRosterPelajaran::class)
            ->mountAction(TestAction::make('lihatIsi')->table($versi))
            ->assertMountedActionModalSee(['Senin', 'Jam ke-1: X-A Matematika (Hafida)', 'Selasa', 'Jam ke-2: X-B Matematika (Hafida)']);
    }

    /**
     * Pengaturan cetak lengkap (Hafida kepala sekolah, kode 3) dan masuk
     * sebagai operator.
     */
    private function aturCetak(): void
    {
        $this->hafida->update(['kode' => '3']);
        app(PengaturanSekolahService::class)->simpan(User::factory()->superAdmin()->create(), [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'jenjang' => Jenjang::Sma->value,
            'kepala_sekolah_ptk_id' => $this->hafida->id,
            'tempat_tanda_tangan' => 'Lasalimu',
        ]);
        $this->actingAs($this->operator);
    }

    /**
     * Menyusun dan mengajukan dokumen resmi sebuah versi Terbit (sebagai
     * operator), kertas F4 tegak.
     */
    private function ajukan(VersiRoster $versi): DokumenResmi
    {
        $service = app(DokumenResmiService::class);
        $dokumen = $service->susun($this->operator, 'roster-semester', $versi->id, ['kertas' => 'f4-tegak']);

        return $service->ajukan($this->operator, $dokumen);
    }

    private function setujui(DokumenResmi $dokumen): void
    {
        $service = app(DokumenResmiService::class);
        app(SidikDibuka::class)->catat($dokumen, $service->pratinjau($dokumen)->sidik);
        $service->setujui($this->hafida->user, $dokumen);
    }

    private function penugasan(Rombel $rombel, int $jp = 2): PenugasanMengajar
    {
        return PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $this->mtk->id,
            'ptk_id' => $this->hafida->id,
            'jp' => $jp,
        ]);
    }

    /**
     * Versi polos lewat factory (versi bertanggal lampau tidak bisa
     * diterbitkan lewat RosterService); berlaku_mulai null berarti draf.
     *
     * @param  list<array{Hari, int, PenugasanMengajar}>  $isi
     */
    private function versi(Semester $semester, ?string $berlakuMulai, array $isi, ?VersiRoster $disalinDari = null): VersiRoster
    {
        $factory = VersiRoster::factory();
        $versi = ($berlakuMulai === null ? $factory : $factory->terbit($berlakuMulai))->create([
            'semester_id' => $semester->id,
            'disalin_dari_id' => $disalinDari?->id,
        ]);

        foreach ($isi as [$hari, $jamKe, $penugasan]) {
            $versi->entri()->create(['hari' => $hari, 'jam_ke' => $jamKe, 'penugasan_mengajar_id' => $penugasan->id]);
        }

        return $versi;
    }
}
