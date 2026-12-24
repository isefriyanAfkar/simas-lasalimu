<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\TujuanKunjungan;
use App\Domains\Perpustakaan\Models\Kunjungan;
use App\Filament\Guru\Pages\Perpustakaan\Kunjungan as HalamanKunjungan;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Layar Kunjungan di panel guru (/guru/kunjungan): petugas memilih tujuan
 * lalu menempel kartu atau mencari nama; hasilnya tampil besar, tujuan tetap
 * terpilih, dan kunjungan hari ini bisa dibatalkan. Aturannya (jeda 30
 * menit, rombel, log) diuji di KunjunganServiceTest. Hari ini dibekukan pada
 * 21 Desember 2026 pukul 08.00.
 */
class KunjunganPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $petugas;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');
        Filament::setCurrentPanel('guru');

        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $tahunAjaran->getKey()]);

        $this->petugas = Ptk::factory()->tendik()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $this->petugas->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
    }

    private function halaman(): Testable
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($this->petugas->user);

        return Livewire::test(HalamanKunjungan::class);
    }

    private function siswaDenganKartu(string $nama): array
    {
        $siswa = Siswa::factory()->create();
        $siswa->user->update(['name' => $nama]);
        $siswa->penempatanRombel()->create(['rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->rombel->tahun_ajaran_id]);

        return [$siswa, KartuPresensi::factory()->create(['siswa_id' => $siswa->getKey()])];
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(HalamanKunjungan::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(HalamanKunjungan::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_tendik_membuka_dan_yang_lain_mendapat_403(): void
    {
        $this->actingAs($this->petugas->user);
        $this->assertTrue(HalamanKunjungan::canAccess());
        $this->get(HalamanKunjungan::getUrl(panel: 'guru'))->assertOk()->assertSeeText('Kunjungan');

        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        foreach ([Ptk::factory()->create()->user, $petugasSurat->user, User::factory()->operator()->create()] as $akun) {
            $this->actingAs($akun);
            $this->assertFalse(HalamanKunjungan::canAccess());
            $this->assertFalse(HalamanKunjungan::shouldRegisterNavigation());
            $this->get(HalamanKunjungan::getUrl(panel: 'guru'))->assertForbidden();
        }
    }

    public function test_tujuan_bawaan_membaca_buku(): void
    {
        $this->halaman()->assertSet('tujuan', TujuanKunjungan::MembacaBuku->value);
    }

    public function test_tap_kartu_mencatat_dengan_tujuan_terpilih_menampilkan_nama_besar_dan_mengosongkan_kolom(): void
    {
        [$siswa, $kartu] = $this->siswaDenganKartu('Budi Santoso');

        $this->halaman()
            ->call('catat', $kartu->kode, TujuanKunjungan::Belajar->value)
            ->assertSet('tujuan', TujuanKunjungan::Belajar->value)
            ->assertDispatched('fokus-kartu')
            ->assertSeeText('Budi Santoso')
            ->assertSeeText('Tercatat pukul 08.00');

        $kunjungan = Kunjungan::query()->firstOrFail();
        $this->assertSame($siswa->getKey(), $kunjungan->siswa_id);
        $this->assertSame(TujuanKunjungan::Belajar, $kunjungan->tujuan);
        $this->assertSame($this->petugas->user->getKey(), $kunjungan->dicatat_oleh);
    }

    public function test_tujuan_tetap_terpilih_untuk_kartu_berikutnya(): void
    {
        [, $kartuA] = $this->siswaDenganKartu('Siswa A');
        [, $kartuB] = $this->siswaDenganKartu('Siswa B');

        $this->halaman()
            ->call('catat', $kartuA->kode, TujuanKunjungan::PinjamKembali->value)
            ->call('catat', $kartuB->kode, TujuanKunjungan::PinjamKembali->value);

        $this->assertSame(2, Kunjungan::query()->count());
        $this->assertSame(0, Kunjungan::query()->where('tujuan', '!=', TujuanKunjungan::PinjamKembali->value)->count());
    }

    public function test_tap_ulang_dalam_30_menit_tidak_dicatat_dan_menampilkan_pukul_pertama(): void
    {
        [, $kartu] = $this->siswaDenganKartu('Budi Santoso');
        $halaman = $this->halaman();
        $halaman->call('catat', $kartu->kode, 'membaca_buku');

        $this->travelTo('2026-12-21 08:10:00');
        $halaman->call('catat', $kartu->kode, 'membaca_buku')
            ->assertSeeText('Sudah tercatat pukul 08.00');

        $this->assertSame(1, Kunjungan::query()->count());
    }

    public function test_kartu_tidak_dikenal_dan_nonaktif_ditolak_dengan_pesan_sederhana(): void
    {
        $nonaktif = KartuPresensi::factory()->nonaktif()->create();

        $this->halaman()
            ->call('catat', '0000000001', 'membaca_buku')
            ->assertSeeText('Kartu tidak dikenal.')
            ->call('catat', $nonaktif->kode, 'membaca_buku')
            ->assertSeeText('Kartu ini sudah dinonaktifkan.');

        $this->assertSame(0, Kunjungan::query()->count());
    }

    public function test_kartu_guru_atau_staf_dicatat(): void
    {
        $ptk = Ptk::factory()->create();
        $ptk->user->update(['name' => 'Bu Rahma']);
        $kartu = KartuPresensi::factory()->create(['siswa_id' => null, 'ptk_id' => $ptk->getKey()]);

        $this->halaman()->call('catat', $kartu->kode, 'membaca_buku')->assertSeeText('Tercatat pukul 08.00');

        $this->assertSame($ptk->getKey(), Kunjungan::query()->firstOrFail()->ptk_id);
    }

    public function test_tanpa_kartu_petugas_mencari_nama_dan_memilihnya(): void
    {
        [$siswa] = $this->siswaDenganKartu('Dewi Lestari');

        $this->halaman()
            ->set('cari', 'Dewi')
            ->assertSeeText('Dewi Lestari')
            ->call('pilihNama', 'siswa:'.$siswa->getKey(), TujuanKunjungan::Lainnya->value)
            ->assertSet('cari', '')
            ->assertSet('tujuan', TujuanKunjungan::Lainnya->value)
            ->assertSeeText('Tercatat pukul 08.00');

        $kunjungan = Kunjungan::query()->firstOrFail();
        $this->assertSame($siswa->getKey(), $kunjungan->siswa_id);
        $this->assertSame(TujuanKunjungan::Lainnya, $kunjungan->tujuan);
    }

    public function test_kartu_dan_tujuan_dikirim_bersama_sehingga_tujuan_baru_dipakai_kartu_yang_ditempel_segera(): void
    {
        [, $kartu] = $this->siswaDenganKartu('Budi Santoso');

        $this->halaman()
            ->assertSet('tujuan', TujuanKunjungan::MembacaBuku->value)
            ->call('catat', $kartu->kode, TujuanKunjungan::Belajar->value);

        $this->assertSame(TujuanKunjungan::Belajar, Kunjungan::query()->firstOrFail()->tujuan);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function tujuanTidakSah(): array
    {
        return [
            'kosong' => [''],
            'tidak dikenal' => ['sembarang'],
            'huruf besar' => ['BELAJAR'],
            'dengan spasi' => [' belajar'],
        ];
    }

    #[DataProvider('tujuanTidakSah')]
    public function test_tap_dengan_tujuan_kosong_atau_tidak_dikenal_ditolak_dengan_pesan_dan_tidak_dicatat(string $tujuan): void
    {
        [, $kartu] = $this->siswaDenganKartu('Budi Santoso');

        $this->halaman()
            ->call('catat', $kartu->kode, $tujuan)
            ->assertSet('tujuan', TujuanKunjungan::MembacaBuku->value)
            ->assertSeeText('Tujuan kunjungan tidak dikenal. Pilih salah satu tujuan.')
            ->assertDispatched('fokus-kartu');

        $this->assertSame(0, Kunjungan::query()->count());
    }

    #[DataProvider('tujuanTidakSah')]
    public function test_pilih_nama_dengan_tujuan_kosong_atau_tidak_dikenal_ditolak_dan_pencarian_dibiarkan(string $tujuan): void
    {
        [$siswa] = $this->siswaDenganKartu('Dewi Lestari');

        $this->halaman()
            ->set('cari', 'Dewi')
            ->call('pilihNama', 'siswa:'.$siswa->getKey(), $tujuan)
            ->assertSet('cari', 'Dewi')
            ->assertSeeText('Tujuan kunjungan tidak dikenal. Pilih salah satu tujuan.');

        $this->assertSame(0, Kunjungan::query()->count());
    }

    public function test_pilih_nama_tanpa_tujuan_memakai_tujuan_yang_sedang_terpilih_di_halaman(): void
    {
        [$siswa] = $this->siswaDenganKartu('Dewi Lestari');

        $this->halaman()
            ->set('tujuan', TujuanKunjungan::Belajar->value)
            ->call('pilihNama', 'siswa:'.$siswa->getKey())
            ->assertSeeText('Tercatat pukul 08.00');

        $this->assertSame(TujuanKunjungan::Belajar, Kunjungan::query()->firstOrFail()->tujuan);
    }

    public function test_pilih_nama_tanpa_tujuan_ditolak_bila_tujuan_halaman_dirusak_dari_browser(): void
    {
        [$siswa] = $this->siswaDenganKartu('Dewi Lestari');

        $this->halaman()
            ->set('tujuan', 'sembarang')
            ->call('pilihNama', 'siswa:'.$siswa->getKey())
            ->assertSeeText('Tujuan kunjungan tidak dikenal. Pilih salah satu tujuan.');

        $this->assertSame(0, Kunjungan::query()->count());
    }

    public function test_tap_dengan_kode_kosong_hanya_memulihkan_fokus_walau_tujuan_tidak_sah(): void
    {
        $this->halaman()
            ->call('catat', '   ', 'sembarang')
            ->assertDispatched('fokus-kartu')
            ->assertDontSeeText('Tujuan kunjungan tidak dikenal');

        $this->assertSame(0, Kunjungan::query()->count());
    }

    public function test_kotak_hasil_milik_kunjungan_yang_dibatalkan_hilang(): void
    {
        [, $kartu] = $this->siswaDenganKartu('Budi Santoso');
        $halaman = $this->halaman()->call('catat', $kartu->kode, 'membaca_buku')->assertSeeText('Tercatat pukul 08.00');
        $kunjungan = Kunjungan::query()->firstOrFail();

        $halaman
            ->callAction(TestAction::make('batal')->table($kunjungan))
            ->assertSet('hasil', null)
            ->assertDontSeeText('Tercatat pukul 08.00');
    }

    public function test_kotak_sudah_tercatat_hilang_bila_kunjungan_yang_dirujuknya_dibatalkan(): void
    {
        [, $kartu] = $this->siswaDenganKartu('Budi Santoso');
        $halaman = $this->halaman();
        $halaman->call('catat', $kartu->kode, 'membaca_buku');
        $this->travelTo('2026-12-21 08:10:00');
        $halaman->call('catat', $kartu->kode, 'membaca_buku')->assertSeeText('Sudah tercatat pukul 08.00');

        $halaman
            ->callAction(TestAction::make('batal')->table(Kunjungan::query()->firstOrFail()))
            ->assertSet('hasil', null)
            ->assertDontSeeText('Sudah tercatat pukul 08.00');
    }

    public function test_kotak_hasil_orang_lain_dibiarkan_saat_kunjungan_lain_dibatalkan(): void
    {
        [, $kartuA] = $this->siswaDenganKartu('Siswa A');
        [, $kartuB] = $this->siswaDenganKartu('Siswa B');
        $halaman = $this->halaman();
        $halaman->call('catat', $kartuA->kode, 'membaca_buku');
        $halaman->call('catat', $kartuB->kode, 'membaca_buku');
        $kunjunganA = Kunjungan::query()->whereHas('siswa.user', fn ($user) => $user->where('name', 'Siswa A'))->firstOrFail();

        $halaman
            ->callAction(TestAction::make('batal')->table($kunjunganA))
            ->assertSeeText('Siswa B')
            ->assertSeeText('Tercatat pukul 08.00');

        $this->assertNotNull($kunjunganA->refresh()->dibatalkan_pada);
    }

    public function test_konfirmasi_pembatalan_menyebut_nama_dan_jam_kunjungan_di_zona_waktu_sekolah(): void
    {
        config(['app.timezone' => 'Asia/Makassar']);
        $this->travelTo(CarbonImmutable::parse('2026-12-21 01:05:00', 'UTC'));
        [, $kartu] = $this->siswaDenganKartu('Budi Santoso');
        $halaman = $this->halaman()->call('catat', $kartu->kode, 'membaca_buku');
        $kunjungan = Kunjungan::query()->firstOrFail();

        $halaman
            ->mountAction(TestAction::make('batal')->table($kunjungan))
            ->assertMountedActionModalSee('Batalkan kunjungan Budi Santoso?')
            ->assertMountedActionModalSee('Kunjungan pukul 09.05 WITA.');
    }

    public function test_daftar_hari_ini_dan_pembatalan_oleh_petugas(): void
    {
        $hariIni = Kunjungan::factory()->create(['rombel_id' => $this->rombel->getKey()]);
        $kemarin = Kunjungan::factory()->create(['rombel_id' => $this->rombel->getKey(), 'tanggal' => '2026-12-20', 'waktu' => '2026-12-20 08:00:00']);

        $this->halaman()
            ->assertCanSeeTableRecords([$hariIni])
            ->assertCanNotSeeTableRecords([$kemarin])
            ->callAction(TestAction::make('batal')->table($hariIni))
            ->assertCanNotSeeTableRecords([$hariIni]);

        $this->assertNotNull($hariIni->refresh()->dibatalkan_pada);
        $this->assertNull($kemarin->refresh()->dibatalkan_pada);
    }
}
