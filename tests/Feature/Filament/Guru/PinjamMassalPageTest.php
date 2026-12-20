<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use App\Domains\Perpustakaan\Services\PeminjamanService;
use App\Filament\Guru\Pages\Perpustakaan\PinjamMassal;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Layar Pinjam Massal di panel guru (/guru/pinjam-massal): siapa yang
 * membukanya, aksi Pinjam massal (judul, rombel, siswa tercentang), daftar
 * kelompok dengan jumlah yang belum kembali, dan aksi Kembalikan dengan
 * pengecualian. Aturannya diuji di PinjamMassalTest. Hari ini dibekukan
 * pada 21 Desember 2026.
 */
class PinjamMassalPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $petugas;

    private TahunAjaran $tahunAjaran;

    private Rombel $rombel;

    /**
     * @var Collection<int, Siswa>
     */
    private Collection $anggota;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2026-12-21 08:00:00');
        Filament::setCurrentPanel('guru');

        $this->tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $this->tahunAjaran);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
        $this->anggota = new Collection;

        foreach (range(1, 3) as $urutan) {
            $siswa = Siswa::factory()->create();
            $siswa->penempatanRombel()->create(['rombel_id' => $this->rombel->getKey(), 'tahun_ajaran_id' => $this->tahunAjaran->getKey()]);
            $this->anggota->push($siswa);
        }

        $this->petugas = Ptk::factory()->create();
        $pengaturan = app(PengaturanPerpustakaan::class);
        $pengaturan->petugas_ptk_ids = [(int) $this->petugas->getKey()];
        $pengaturan->save();
        app()->forgetInstance(PengaturanPerpustakaan::class);
    }

    private function halaman(): Testable
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($this->petugas->user);

        return Livewire::test(PinjamMassal::class);
    }

    /**
     * @return list<int>
     */
    private function idAnggota(int $jumlah = 3): array
    {
        return $this->anggota->take($jumlah)->map(fn (Siswa $siswa): int => (int) $siswa->getKey())->values()->all();
    }

    public function test_halaman_bertanda_perpustakaan_saja(): void
    {
        $this->assertTrue(is_subclass_of(PinjamMassal::class, TerbukaBagiPetugasPerpustakaan::class));
        $this->assertFalse(is_subclass_of(PinjamMassal::class, TerbukaBagiPetugasPersuratan::class));
    }

    public function test_petugas_membuka_dan_guru_biasa_serta_petugas_persuratan_ditolak(): void
    {
        $this->actingAs($this->petugas->user);
        $this->assertTrue(PinjamMassal::canAccess());
        $this->get(PinjamMassal::getUrl(panel: 'guru'))->assertOk();

        $this->actingAs(Ptk::factory()->create()->user);
        $this->assertFalse(PinjamMassal::canAccess());
        $this->get(PinjamMassal::getUrl(panel: 'guru'))->assertForbidden();

        $petugasSurat = Ptk::factory()->tendik()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->petugas_persuratan_ptk_ids = [(int) $petugasSurat->getKey()];
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->actingAs($petugasSurat->user);
        $this->assertFalse(PinjamMassal::canAccess());
        $this->assertFalse(PinjamMassal::shouldRegisterNavigation());
        $this->get(PinjamMassal::getUrl(panel: 'guru'))->assertForbidden();
    }

    public function test_aksi_pinjam_massal_membuat_kelompok_dan_pinjaman_per_siswa_tercentang(): void
    {
        $buku = Buku::factory()->paketSiswa()->create();

        $this->halaman()
            ->callAction('pinjamMassal', [
                'buku_id' => $buku->getKey(),
                'rombel_id' => $this->rombel->getKey(),
                'siswa' => $this->idAnggota(2),
                'jatuh_tempo' => null,
                'keterangan' => 'IPA jam 3',
            ])
            ->assertHasNoFormErrors();

        $kelompok = KelompokPinjaman::query()->firstOrFail();
        $this->assertSame('IPA jam 3', $kelompok->keterangan);
        $this->assertSame(2, Pinjaman::query()->where('kelompok_pinjaman_id', $kelompok->getKey())->count());
    }

    public function test_siswa_nonaktif_dilewati_dan_nama_serta_alasannya_tampil_di_pemberitahuan(): void
    {
        $buku = Buku::factory()->paketSiswa()->create();
        $nonaktif = $this->anggota->get(2);
        $nonaktif->user->update(['status_aktif' => false]);

        $this->halaman()
            ->callAction('pinjamMassal', [
                'buku_id' => $buku->getKey(),
                'rombel_id' => $this->rombel->getKey(),
                'siswa' => $this->idAnggota(3),
                'jatuh_tempo' => null,
            ])
            ->assertHasNoFormErrors()
            ->assertNotified(
                Notification::make()
                    ->success()
                    ->title('2 siswa dicatat meminjam')
                    ->body("Tidak dipinjami: {$nonaktif->user->name} (Siswa tidak berstatus aktif.).")
            );

        $this->assertSame(2, Pinjaman::query()->count());
    }

    public function test_tanpa_siswa_tercentang_ditolak_di_kolom_siswa(): void
    {
        $buku = Buku::factory()->create();

        $this->halaman()
            ->callAction('pinjamMassal', ['buku_id' => $buku->getKey(), 'rombel_id' => $this->rombel->getKey(), 'siswa' => [], 'jatuh_tempo' => null])
            ->assertHasFormErrors(['siswa']);

        $this->assertSame(0, KelompokPinjaman::query()->count());
    }

    public function test_klik_ganda_ditolak_di_kolom_rombel(): void
    {
        $buku = Buku::factory()->create();
        $isian = ['buku_id' => $buku->getKey(), 'rombel_id' => $this->rombel->getKey(), 'siswa' => $this->idAnggota(2), 'jatuh_tempo' => null];

        $this->halaman()->callAction('pinjamMassal', $isian)->assertHasNoFormErrors();
        $this->halaman()->callAction('pinjamMassal', [...$isian, 'siswa' => $this->idAnggota(3)])->assertHasFormErrors(['rombel_id']);

        $this->assertSame(1, KelompokPinjaman::query()->count());
    }

    public function test_jatuh_tempo_melebihi_akhir_semester_genap_ditolak_di_kolom_jatuh_tempo(): void
    {
        $buku = Buku::factory()->create();

        $this->halaman()
            ->callAction('pinjamMassal', ['buku_id' => $buku->getKey(), 'rombel_id' => $this->rombel->getKey(), 'siswa' => $this->idAnggota(1), 'jatuh_tempo' => '2027-07-01'])
            ->assertHasFormErrors(['jatuh_tempo']);

        $this->assertSame(0, KelompokPinjaman::query()->count());
    }

    public function test_daftar_kelompok_memuat_jumlah_yang_belum_kembali(): void
    {
        $kelompok = app(PeminjamanService::class)->pinjamMassal(
            $this->petugas->user,
            Buku::factory()->create(),
            $this->rombel,
            $this->idAnggota(3),
        )->kelompok;

        $this->halaman()
            ->assertCanSeeTableRecords([$kelompok])
            ->assertTableColumnStateSet('belum_kembali', 3, $kelompok);
    }

    public function test_aksi_kembalikan_dengan_pengecualian_menyisakan_siswa_itu(): void
    {
        $kelompok = app(PeminjamanService::class)->pinjamMassal(
            $this->petugas->user,
            Buku::factory()->create(),
            $this->rombel,
            $this->idAnggota(3),
        )->kelompok;
        $tertinggal = $this->idAnggota(3)[1];

        $this->halaman()
            ->callAction(TestAction::make('kembalikan')->table($kelompok), ['pengecualian' => [$tertinggal]])
            ->assertHasNoFormErrors();

        $sisa = Pinjaman::query()->where('status', StatusPinjaman::Dipinjam->value)->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->all();
        $this->assertSame([$tertinggal], $sisa);
        $this->assertSame(2, Pinjaman::query()->where('status', StatusPinjaman::Kembali->value)->count());
    }

    public function test_aksi_kembalikan_tersembunyi_bila_semua_sudah_selesai(): void
    {
        $kelompok = app(PeminjamanService::class)->pinjamMassal(
            $this->petugas->user,
            Buku::factory()->create(),
            $this->rombel,
            $this->idAnggota(2),
        )->kelompok;
        Pinjaman::query()->where('kelompok_pinjaman_id', $kelompok->getKey())->update(['status' => StatusPinjaman::Kembali->value, 'tanggal_kembali' => '2026-12-21']);

        $this->halaman()->assertActionHidden(TestAction::make('kembalikan')->table($kelompok));
    }
}
