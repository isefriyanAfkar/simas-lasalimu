<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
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
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\KelolaRosterPelajaran;
use App\Filament\Pages\LihatJadwal;
use App\Filament\Pages\SusunRoster;
use App\Filament\Support\PesanPilihan;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Halaman Susun Roster: kisi draf semester per hari (yang punya pola di
 * jadwal mingguan) dan jam, kolom rombel per tingkat dan kolom Pilihan,
 * modal isi sel lewat RosterService::pilihanSel dan aturBlok, Kosongkan
 * lewat hapusEntri, sel bentrok, dan panel Belum terjadwal. Hari ini Senin
 * 7 Desember 2026 pukul 06.30 WIB, di dalam Ganjil 2026/2027. Senin sampai
 * Jumat memakai pola Reguler: upacara 06.30–07.00, jam ke-1 sampai ke-4,
 * istirahat 10.00–10.15, lalu jam ke-5 dan ke-6. Sabtu tanpa pola.
 */
class SusunRosterPageTest extends TestCase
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

    private PolaJam $reguler;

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
        $this->xa = $this->rombel(10, 'A');
        $this->xb = $this->rombel(10, 'B');
        $this->rombel(11, 'A');
        $this->mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->eng = MataPelajaran::factory()->create(['kode' => 'ENG', 'nama' => 'Bahasa Inggris']);
        $this->hafida = $this->guru('Hafida', '3');
        $this->darto = $this->guru('Darto', '5');
        $this->sari = $this->guru('Sari', '7');

        $this->reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'upacara', 'mulai' => '06:30', 'selesai' => '07:00'],
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'pelajaran', 'mulai' => '08:30', 'selesai' => '09:15'],
            ['jenis' => 'pelajaran', 'mulai' => '09:15', 'selesai' => '10:00'],
            ['jenis' => 'istirahat', 'mulai' => '10:00', 'selesai' => '10:15'],
            ['jenis' => 'pelajaran', 'mulai' => '10:15', 'selesai' => '11:00'],
            ['jenis' => 'pelajaran', 'mulai' => '11:00', 'selesai' => '11:45'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $this->reguler->id]);
        }
    }

    public function test_operator_membuka_kisi_dan_peran_lain_mendapat_403(): void
    {
        $this->actingAs($this->operator)->get(SusunRoster::getUrl())->assertOk()->assertSeeText('Susun Roster');

        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);
        $this->actingAs($petugas)->get(SusunRoster::getUrl())->assertForbidden();
        $this->assertContains(SusunRoster::class, config('filament-shield.pages.exclude'));
    }

    public function test_semester_tanpa_draf_menjelaskan_langkahnya(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(SusunRoster::class)
            ->assertSeeText('Belum ada draf roster Ganjil 2026/2027. Buat draf di halaman Roster Pelajaran.')
            ->assertSeeHtml('href="'.e(KelolaRosterPelajaran::getUrl()).'"')
            ->assertSeeText('Buka Roster Pelajaran');
    }

    /**
     * Tautan "Lihat jadwal draf ini" membuka Lihat Jadwal pada semester dan
     * versi draf itu; tanpa draf tautannya tidak ada.
     */
    public function test_tautan_lihat_jadwal_membuka_draf_ini(): void
    {
        $this->actingAs($this->operator);
        Livewire::test(SusunRoster::class)->assertActionHidden('lihatJadwalDraf');

        $draf = $this->draf([]);

        Livewire::test(SusunRoster::class)
            ->assertActionVisible('lihatJadwalDraf')
            ->assertActionHasLabel('lihatJadwalDraf', 'Lihat jadwal draf ini')
            ->assertActionHasUrl('lihatJadwalDraf', LihatJadwal::getUrl(['semester' => $this->ganjil->id, 'versi' => $draf->id]));
    }

    public function test_kisi_memuat_hari_berpola_baris_pemisah_dan_kolom_per_tingkat(): void
    {
        $this->draf([]);
        $this->kelompok('PJOK 1', $this->sari);

        $this->halaman()
            ->assertSeeInOrder(['Kelas X', 'Kelas XI', 'X-A', 'X-B', 'Pilihan X', 'XI-A'])
            ->assertSeeInOrder(['Senin', 'Upacara 06.30–07.00', '07.00', '09.15', 'Istirahat 10.00–10.15', '10.15', '11.00', 'Selasa', 'Rabu', 'Kamis', 'Jumat'])
            ->assertDontSeeText('Sabtu')
            ->assertDontSeeText('Pilihan XI')
            ->assertSeeHtml('wire:poll.60s');
    }

    /**
     * Hari kisi dibaca dari jadwal mingguan yang berlaku pada tanggal jadwal
     * jam acuan, bukan Senin sampai Sabtu tetap.
     */
    public function test_hari_kisi_mengikuti_jadwal_jam_acuan(): void
    {
        $this->draf([]);
        PolaJamMingguan::query()->create(['hari' => Hari::Sabtu, 'berlaku_mulai' => '2027-01-04', 'pola_jam_id' => $this->reguler->id]);

        $this->halaman()->assertDontSeeText('Sabtu')
            ->set('acuan', '2027-01-04')
            ->assertSeeText('Sabtu');
    }

    /**
     * Mengganti semester mengatur ulang tanggal jadwal jam acuan ke tanggal
     * terbit paling awal semester baru (Genap mulai 1 Januari 2027), jadi
     * kisi Genap memakai jadwal mingguan Genap.
     */
    public function test_mengganti_semester_mengatur_ulang_jadwal_jam_acuan(): void
    {
        $this->draf([]);
        $genap = $this->ganjil->tahunAjaran->semester()->where('jenis', 'genap')->sole();
        app(RosterService::class)->buatDraf($this->operator, $genap);
        PolaJamMingguan::query()->create(['hari' => Hari::Sabtu, 'berlaku_mulai' => '2027-01-01', 'pola_jam_id' => $this->reguler->id]);

        $this->halaman()
            ->assertDontSeeText('Sabtu')
            ->set('semester', (string) $genap->id)
            ->assertSet('acuan', '2027-01-01')
            ->assertSeeText('Sabtu');
    }

    public function test_sel_memuat_kode_mapel_dan_nomor_guru_kelompok_dan_moving_class(): void
    {
        $budi = $this->siswa('Budi', $this->xa);
        $ani = $this->siswa('Ani', $this->xa);
        $pjok1 = $this->kelompok('PJOK 1', $this->sari, anggota: [$budi]);
        $jer1 = $this->kelompok('JER 1', $this->darto, anggota: [$ani], mapel: MataPelajaran::factory()->pilihan()->create(['kode' => 'JER', 'nama' => 'Bahasa Jerman']));
        $this->draf([[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)], [Hari::Senin, 2, $pjok1], [Hari::Senin, 2, $jer1]]);

        $this->halaman()
            ->assertSeeText('MTK 3')
            ->assertSeeInOrder(['JER (5)', 'PJOK (7)'])
            ->assertSeeHtml('title="Moving class: JER (5), PJOK (7)"');
    }

    public function test_modal_sel_menawarkan_yang_tersedia_dan_menonaktifkan_yang_bentrok_dengan_alasan(): void
    {
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $engXa = $this->penugasan($this->xa, $this->eng, $this->darto);
        $this->draf([[Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->hafida)]]);

        $this->halaman()
            ->mountAction($this->isiSel(Hari::Senin, 1, "r{$this->xa->id}"))
            ->assertFormFieldExists('sumber', function (Radio $isian) use ($mtkXa, $engXa): bool {
                $this->assertSame([
                    "p{$engXa->id}" => 'X-A Bahasa Inggris (Darto) · 0 dari 2 jam',
                    "p{$mtkXa->id}" => 'X-A Matematika (Hafida) · 0 dari 2 jam',
                ], $isian->getOptions());
                $this->assertSame([true, false], [$isian->isOptionDisabled("p{$mtkXa->id}", ''), $isian->isOptionDisabled("p{$engXa->id}", '')]);
                $this->assertSame('Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.', $isian->getDescription("p{$mtkXa->id}"));

                return true;
            });
    }

    public function test_mengisi_blok_dari_layar_tersimpan_lewat_service(): void
    {
        $engXa = $this->penugasan($this->xa, $this->eng, $this->darto);
        $draf = $this->draf([]);

        $this->halaman()
            ->callAction($this->isiSel(Hari::Senin, 3, "r{$this->xa->id}"), ['sumber' => "p{$engXa->id}", 'jumlah' => 2])
            ->assertHasNoFormErrors()
            ->assertSeeText('ENG 5');

        $this->assertSame([[3, $engXa->id], [4, $engXa->id]], EntriRoster::query()->where('versi_roster_id', $draf->id)->orderBy('jam_ke')->get()
            ->map(fn (EntriRoster $entri): array => [$entri->jam_ke, $entri->penugasan_mengajar_id])->all());
    }

    /**
     * Notifikasi menyebut rentang jam yang diisi, seperti log aktivitas.
     */
    public function test_notifikasi_mengisi_menyebut_rentang_jam(): void
    {
        $engXa = $this->penugasan($this->xa, $this->eng, $this->darto);
        $mtkXb = $this->penugasan($this->xb, $this->mtk, $this->hafida);
        $this->draf([]);

        $this->halaman()
            ->callAction($this->isiSel(Hari::Senin, 3, "r{$this->xa->id}"), ['sumber' => "p{$engXa->id}", 'jumlah' => 3])
            ->assertNotified('Senin jam ke-3 sampai 5 diisi')
            ->callAction($this->isiSel(Hari::Selasa, 1, "r{$this->xb->id}"), ['sumber' => "p{$mtkXb->id}", 'jumlah' => 1])
            ->assertNotified('Selasa jam ke-1 diisi');
    }

    /**
     * Pengguna yang hanya boleh melihat roster tidak melihat tombol isi dan
     * kosongkan.
     */
    public function test_tombol_isi_dan_kosongkan_tidak_tampil_bagi_yang_hanya_boleh_melihat(): void
    {
        $this->draf([[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)]]);
        $pengamat = User::factory()->create();
        $pengamat->givePermissionTo('ViewAny:VersiRoster', 'View:VersiRoster');

        $this->halaman()->assertSeeHtml("mountAction('isiSel'")->assertSeeHtml("mountAction('kosongkanSel'");

        $this->actingAs($pengamat);
        Livewire::test(SusunRoster::class)
            ->assertSeeText('MTK 3')
            ->assertDontSeeHtml("mountAction('isiSel'")
            ->assertDontSeeHtml("mountAction('kosongkanSel'");
    }

    /**
     * Kode guru kosong ("" atau spasi) diperlakukan sama dengan tanpa kode.
     */
    public function test_kode_guru_kosong_tampil_sebagai_tanpa_kode(): void
    {
        $this->hafida->forceFill(['kode' => ''])->save();
        $this->draf([[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)]]);

        $this->halaman()->assertSeeText('MTK –');
    }

    public function test_pilihan_yang_bentrok_atau_blok_yang_kepanjangan_ditolak_di_isiannya(): void
    {
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $engXa = $this->penugasan($this->xa, $this->eng, $this->darto);
        $this->draf([[Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->hafida)]]);

        $halaman = $this->halaman()->callAction($this->isiSel(Hari::Senin, 1, "r{$this->xa->id}"), ['sumber' => "p{$mtkXa->id}", 'jumlah' => 1]);
        $this->assertSame([PesanPilihan::BAWAAN], $halaman->errors()->get('mountedActions.0.data.sumber'));

        $halaman = $this->halaman()->callAction($this->isiSel(Hari::Senin, 5, "r{$this->xa->id}"), ['sumber' => "p{$engXa->id}", 'jumlah' => 4]);
        $this->assertSame(['Senin hanya punya 6 jam pelajaran. Blok 4 jam mulai jam ke-5 melewatinya.'], $halaman->errors()->get('mountedActions.0.data.jumlah'));
        $this->assertSame(1, EntriRoster::query()->count());
    }

    public function test_bentrok_yang_terjadi_sesudah_modal_dibuka_ditolak_dengan_pesan_service(): void
    {
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $draf = $this->draf([]);
        $halaman = $this->halaman()->mountAction($this->isiSel(Hari::Senin, 1, "r{$this->xa->id}"));
        app(RosterService::class)->aturEntri($this->operator, $draf, Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->hafida));

        $halaman->fillForm(['sumber' => "p{$mtkXa->id}", 'jumlah' => 1])->callMountedAction();

        $this->assertSame([PesanPilihan::BAWAAN], $halaman->errors()->get('mountedActions.0.data.sumber'));
        $this->assertSame(1, EntriRoster::query()->count());
    }

    public function test_mengosongkan_jam_lewat_service_dan_pesan_kalau_sudah_dihapus_orang_lain(): void
    {
        $this->draf([[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)], [Hari::Senin, 2, $this->penugasan($this->xb, $this->mtk, $this->hafida)]]);
        [$pertama, $kedua] = EntriRoster::query()->orderBy('jam_ke')->get()->all();

        $this->halaman()
            ->callAction(TestAction::make('kosongkanSel')->arguments(['hari' => 1, 'jam' => 1, 'entri' => $pertama->id]))
            ->assertNotified('Senin jam ke-1 dikosongkan');
        $this->assertNull($pertama->fresh());

        $halaman = $this->halaman();
        $kedua->delete();
        $halaman->callAction(TestAction::make('kosongkanSel')->arguments(['hari' => 1, 'jam' => 2, 'entri' => $kedua->id]))
            ->assertNotified('Isi jam ini sudah dihapus atau diubah pengguna lain. Muat ulang kisi.');
    }

    public function test_sel_bentrok_tampil_dengan_alasan_dan_panel_belum_terjadwal(): void
    {
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $draf = $this->draf([[Hari::Senin, 1, $mtkXa]]);
        EntriRoster::query()->create(['versi_roster_id' => $draf->id, 'hari' => Hari::Senin, 'jam_ke' => 1, 'penugasan_mengajar_id' => $this->penugasan($this->xb, $this->mtk, $this->hafida)->id]);

        $this->halaman()
            ->assertSeeHtml('class="kisi-sel kisi-bentrok" title="Hafida mengajar X-A Matematika dan X-B Matematika sekaligus."')
            ->assertSeeInOrder(['Belum terjadwal', 'X-A', 'X-A Matematika (Hafida) 1 dari 2 jam', 'X-B', 'X-B Matematika (Hafida) 1 dari 2 jam']);
    }

    /**
     * Batas 45 dan 55 adalah hasil ukur saat kisi dibuat (43 dan 52)
     * ditambah sedikit ruang; rencana 12C memperkirakan 40 dan 50.
     */
    public function test_membuka_kisi_memakai_jumlah_query_yang_sama_untuk_3_dan_15_rombel(): void
    {
        $pjok1 = $this->kelompok('PJOK 1', $this->sari, anggota: [$this->siswa('Budi', $this->xa)]);
        $draf = $this->draf([[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)], [Hari::Selasa, 1, $pjok1]]);
        $this->halaman();
        $kecil = $this->hitungQuery(fn () => $this->halaman()->assertSeeText('MTK 3'));

        foreach (['C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'] as $nomor => $penanda) {
            $rombel = $this->rombel(10, $penanda);
            app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $pjok1, $this->siswa("Siswa {$penanda}", $rombel));
            app(RosterService::class)->aturEntri($this->operator, $draf, Hari::Rabu, 1 + $nomor % 6, $this->penugasan($rombel, $this->mtk, $this->guru("Guru {$penanda}", (string) (10 + $nomor))));
        }

        $this->halaman();
        $besar = $this->hitungQuery(fn () => $this->halaman()->assertSeeInOrder(['X-M', 'X-N', 'Pilihan X'])->assertSeeText('MTK 21'));

        $this->assertSame($kecil, $besar);
        $this->assertLessThanOrEqual(45, $besar);
    }

    public function test_mengisi_satu_sel_memakai_query_di_bawah_batas(): void
    {
        $engXa = $this->penugasan($this->xa, $this->eng, $this->darto);
        $this->draf([]);
        $halaman = $this->halaman()
            ->mountAction($this->isiSel(Hari::Senin, 1, "r{$this->xa->id}"))
            ->fillForm(['sumber' => "p{$engXa->id}", 'jumlah' => 1]);

        $jumlah = $this->hitungQuery(fn () => $halaman->callMountedAction()->assertHasNoFormErrors());

        $this->assertSame(1, EntriRoster::query()->count());
        $this->assertLessThanOrEqual(55, $jumlah);
    }

    private function hitungQuery(callable $operasi): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $operasi();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function halaman(): Testable
    {
        $this->actingAs($this->operator);

        return Livewire::test(SusunRoster::class);
    }

    private function isiSel(Hari $hari, int $jamKe, string $kolom): TestAction
    {
        return TestAction::make('isiSel')->arguments(['hari' => $hari->value, 'jam' => $jamKe, 'kolom' => $kolom]);
    }

    /**
     * Draf Ganjil, diisi lewat aturEntri.
     *
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function draf(array $isi): VersiRoster
    {
        $draf = app(RosterService::class)->buatDraf($this->operator, $this->ganjil);

        foreach ($isi as [$hari, $jamKe, $sumber]) {
            app(RosterService::class)->aturEntri($this->operator, $draf, $hari, $jamKe, $sumber);
        }

        return $draf;
    }

    private function rombel(int $tingkat, string $penanda): Rombel
    {
        return app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => $tingkat, 'penanda' => $penanda]);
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

    /**
     * @param  list<Siswa>  $anggota
     */
    private function kelompok(string $nama, Ptk $ptk, array $anggota = [], ?MataPelajaran $mapel = null): KelompokMapelPilihan
    {
        $kelompok = KelompokMapelPilihan::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tingkat' => Tingkat::X,
            'mata_pelajaran_id' => ($mapel ?? MataPelajaran::query()->where('kode', 'PJOK')->first() ?? MataPelajaran::factory()->pilihan()->create(['kode' => 'PJOK', 'nama' => 'Pendidikan Jasmani']))->id,
            'nama' => $nama,
            'ptk_id' => $ptk->id,
            'jp' => 2,
        ]);

        foreach ($anggota as $siswa) {
            app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $kelompok, $siswa);
        }

        return $kelompok;
    }

    private function siswa(string $nama, Rombel $rombel): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        app(PenempatanRombelService::class)->tempatkan($this->operator, $siswa, $rombel);

        return $siswa;
    }

    private function guru(string $nama, string $kode): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create(['kode' => $kode]);
    }
}
