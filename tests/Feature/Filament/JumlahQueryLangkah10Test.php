<?php

namespace Tests\Feature\Filament;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Resources\KelompokMapelPilihans\Pages\EditKelompokMapelPilihan;
use App\Filament\Resources\KelompokMapelPilihans\Pages\ListKelompokMapelPilihans;
use App\Filament\Resources\KelompokMapelPilihans\RelationManagers\AnggotaKelompokRelationManager;
use App\Filament\Resources\PenugasanMengajars\Pages\ListPenugasanMengajars;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The lists of Langkah 10 run the same number of queries whatever the
 * number of rows: no per-row query for the open-semester check, the member
 * counts, a student's rombel or the number of groups a student is in.
 */
class JumlahQueryLangkah10Test extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private Semester $ganjil;

    private Rombel $xia;

    private MataPelajaran $biologi;

    private Ptk $guru;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();
        $this->operator = User::factory()->operator()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->xia = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 11, 'penanda' => 'A']);
        $this->biologi = MataPelajaran::factory()->pilihan()->create(['kode' => 'BIO', 'nama' => 'Biologi']);
        $this->guru = Ptk::factory()->create();
        $this->actingAs($this->operator);
    }

    public function test_the_assignment_list(): void
    {
        $this->penugasan(1);
        $sedikit = $this->hitung(fn () => Livewire::test(ListPenugasanMengajars::class));
        $this->penugasan(4);
        $banyak = $this->hitung(fn () => Livewire::test(ListPenugasanMengajars::class));

        $this->assertSame($sedikit, $banyak);
    }

    public function test_the_group_list(): void
    {
        $this->kelompok(1);
        $sedikit = $this->hitung(fn () => Livewire::test(ListKelompokMapelPilihans::class));
        $this->kelompok(4);
        $banyak = $this->hitung(fn () => Livewire::test(ListKelompokMapelPilihans::class));

        $this->assertSame($sedikit, $banyak);
    }

    public function test_the_member_list(): void
    {
        $kelompok = $this->kelompok(1)[0];
        $this->anggota($kelompok, 1);
        $sedikit = $this->hitung(fn () => Livewire::test(AnggotaKelompokRelationManager::class, ['ownerRecord' => $kelompok, 'pageClass' => EditKelompokMapelPilihan::class]));
        $this->anggota($kelompok, 4);
        $banyak = $this->hitung(fn () => Livewire::test(AnggotaKelompokRelationManager::class, ['ownerRecord' => $kelompok, 'pageClass' => EditKelompokMapelPilihan::class]));

        $this->assertSame($sedikit, $banyak);
    }

    public function test_the_students_offered_to_a_group(): void
    {
        $kelompok = $this->kelompok(1)[0];
        $this->siswa(1);
        $sedikit = $this->hitung(fn () => app(KelompokMapelPilihanService::class)->opsiSiswa($kelompok));
        $this->siswa(4);
        $banyak = $this->hitung(fn () => app(KelompokMapelPilihanService::class)->opsiSiswa($kelompok));

        $this->assertSame($sedikit, $banyak);
    }

    /**
     * Counts the queries of the second run of $aksi: the first one fills
     * the caches (permissions, roles) that every later request reuses.
     */
    private function hitung(Closure $aksi): int
    {
        $aksi();
        $jumlah = 0;
        DB::listen(function () use (&$jumlah): void {
            $jumlah++;
        });
        $aksi();
        $hasil = $jumlah;
        $jumlah = PHP_INT_MIN;

        return $hasil;
    }

    private function penugasan(int $jumlah): void
    {
        PenugasanMengajar::factory()->count($jumlah)->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $this->xia->id, 'ptk_id' => $this->guru->id]);
    }

    /**
     * @return list<KelompokMapelPilihan>
     */
    private function kelompok(int $jumlah): array
    {
        $terakhir = (int) KelompokMapelPilihan::query()->max('nomor');

        return KelompokMapelPilihan::factory()
            ->count($jumlah)
            ->sequence(fn (Sequence $urutan): array => ['nomor' => $terakhir + $urutan->index + 1])
            ->create(['semester_id' => $this->ganjil->id, 'mata_pelajaran_id' => $this->biologi->id, 'ptk_id' => $this->guru->id, 'kapasitas' => 30])
            ->all();
    }

    /**
     * @return list<Siswa>
     */
    private function siswa(int $jumlah): array
    {
        $hasil = [];

        for ($i = 0; $i < $jumlah; $i++) {
            $siswa = Siswa::factory()->create();
            app(PenempatanRombelService::class)->tempatkan($this->operator, $siswa, $this->xia);
            $hasil[] = $siswa;
        }

        return $hasil;
    }

    private function anggota(KelompokMapelPilihan $kelompok, int $jumlah): void
    {
        foreach ($this->siswa($jumlah) as $siswa) {
            app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $kelompok, $siswa);
        }
    }
}
