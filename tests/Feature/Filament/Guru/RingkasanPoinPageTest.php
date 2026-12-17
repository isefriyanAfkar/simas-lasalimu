<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Filament\Guru\Pages\RingkasanPoin as HalamanRingkasanPoin;
use App\Filament\Guru\Pages\Skorsing;
use App\Filament\Guru\Pages\TindakLanjut;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Halaman Ringkasan Poin di panel guru (/guru/ringkasan-poin): hanya angka,
 * untuk guru BK dan kepala sekolah. Hari ini 26 November 2026. Siswa contoh
 * punya satu pelanggaran 30 poin, jadi ada satu tindak lanjut tahap 25
 * menunggu dan satu siswa di tahap 25. Ditambah dua siswa di tahap 50 dan dua
 * skorsing yang berlaku hari ini.
 */
class RingkasanPoinPageTest extends TestCase
{
    use KesiswaanGuruContoh;
    use LazilyRefreshDatabase;

    private User $bk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanKesiswaanGuru();
        $this->aturan('I.A.1')->update(['poin' => 30]);
        $this->bk = $this->akunGuruBk();
        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'Pemicu');
        foreach ([1, 2] as $urutan) {
            $siswa = $this->siswaBaru();
            RingkasanPoin::query()->create(['siswa_id' => $siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'total_pelanggaran' => 0, 'total_prestasi' => 0, 'tahap' => TahapPoin::Tahap50]);
            app(SkorsingService::class)->catat($this->bk, ['siswa_id' => $siswa->id, 'tanggal_mulai' => '2026-11-25', 'tanggal_selesai' => '2026-11-27']);
        }
    }

    public function test_bk_and_the_principal_open_the_page_and_see_the_menu(): void
    {
        foreach ([$this->bk, $this->akunKepalaSekolah()] as $akun) {
            $this->actingAs($akun)->get('/guru/ringkasan-poin')->assertOk()->assertSeeText('Ringkasan Poin');
            $this->assertTrue(HalamanRingkasanPoin::shouldRegisterNavigation());
        }
    }

    public function test_nobody_else_opens_the_page_or_sees_the_menu(): void
    {
        foreach ([$this->akunGuru(), $this->akunPembina(), $this->akunWaliKelas($this->rombel), User::factory()->operator()->create(), User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get('/guru/ringkasan-poin')->assertForbidden();
            $this->assertFalse(HalamanRingkasanPoin::shouldRegisterNavigation());
            Livewire::test(HalamanRingkasanPoin::class)->assertForbidden();
        }
    }

    public function test_the_page_shows_the_right_numbers_and_labels(): void
    {
        $this->actingAs($this->bk);

        Livewire::test(HalamanRingkasanPoin::class)
            ->assertViewHas('angka', ['menunggu' => 1, 'per_tahap' => [25 => 1, 50 => 2, 70 => 0, 80 => 0, 100 => 0], 'skorsing_hari_ini' => 2])
            ->assertViewHas('daftarTahap', [
                ['label' => 'Tahap 25 poin', 'jumlah' => 1],
                ['label' => 'Tahap 50 poin', 'jumlah' => 2],
                ['label' => 'Tahap 70 poin', 'jumlah' => 0],
                ['label' => 'Tahap 80 poin', 'jumlah' => 0],
                ['label' => 'Tahap 100 poin', 'jumlah' => 0],
            ])
            ->assertSee('Menunggu penanganan BK')
            ->assertSee('Tahap 25 poin')
            ->assertSee('Tahap 100 poin')
            ->assertSee('Berlaku hari ini');
    }

    public function test_the_page_never_shows_student_names(): void
    {
        $this->actingAs($this->bk);

        Livewire::test(HalamanRingkasanPoin::class)->assertDontSee($this->siswa->user->name);
    }

    public function test_the_follow_up_link_only_shows_for_a_viewer_who_may_open_that_page(): void
    {
        $kepala = $this->akunKepalaSekolah();

        foreach ([$this->bk, $kepala] as $akun) {
            $this->actingAs($akun);
            $this->assertSame($akun->is($this->bk), TindakLanjut::canAccess());
            $this->assertTrue(Skorsing::canAccess());
            $halaman = Livewire::test(HalamanRingkasanPoin::class)->assertSee(Skorsing::getUrl(), false);

            if (TindakLanjut::canAccess()) {
                $halaman->assertSee(TindakLanjut::getUrl(), false)->assertSee('Buka Tindak Lanjut');
            } else {
                $halaman->assertDontSee(TindakLanjut::getUrl(), false)->assertDontSee('Buka Tindak Lanjut');
            }
        }
    }
}
