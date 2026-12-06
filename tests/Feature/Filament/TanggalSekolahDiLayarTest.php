<?php

namespace Tests\Feature\Filament;

use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Resources\Ptks\Pages\CreatePtk;
use App\Filament\Resources\Ptks\Pages\ListPtks;
use App\Filament\Resources\Siswas\Pages\CreateSiswa;
use App\Filament\Resources\Siswas\Pages\ListSiswas;
use App\Filament\Resources\Users\Pages\CreateUser;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Batas tanggal di layar memakai tanggal sekolah (WaktuSekolah), bukan
 * tanggal zona PHP. Pukul 06.30 WITA tanggal 7 masih tanggal 6 di UTC.
 */
class TanggalSekolahDiLayarTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_batas_tanggal_di_form_ptk_memakai_tanggal_sekolah(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        $this->diJamSekolahWita('2026-12-07 06:30:00', fn () => Livewire::test(CreatePtk::class)
            ->assertFormFieldExists('tanggal_lahir', $this->batasTanggal('2026-12-06 23:59:59')));
    }

    public function test_batas_tahun_sertifikasi_memakai_tahun_sekolah(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        $this->diJamSekolahWita('2027-01-01 06:30:00', fn () => Livewire::test(CreatePtk::class)
            ->assertFormFieldExists('tahun_sertifikasi', function (TextInput $isian): bool {
                $this->assertSame(2027, $isian->getMaxValue());

                return true;
            }));
    }

    public function test_batas_tanggal_ubah_status_ptk_memakai_tanggal_sekolah(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $ptk = Ptk::factory()->create();

        $this->diJamSekolahWita('2026-12-07 06:30:00', fn () => Livewire::test(ListPtks::class)
            ->mountAction(TestAction::make('ubahStatus')->table($ptk))
            ->assertFormFieldExists('tanggal_keluar', $this->batasTanggal('2026-12-07 23:59:59')));
    }

    public function test_batas_tanggal_di_form_siswa_memakai_tanggal_sekolah(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        $this->diJamSekolahWita('2026-12-07 06:30:00', fn () => Livewire::test(CreateSiswa::class)
            ->assertFormFieldExists('tanggal_lahir', $this->batasTanggal('2026-12-06 23:59:59'))
            ->assertFormFieldExists('tanggal_masuk', $this->batasTanggal('2026-12-07 23:59:59')));
    }

    public function test_batas_tanggal_ubah_status_siswa_memakai_tanggal_sekolah(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $siswa = Siswa::factory()->create();

        $this->diJamSekolahWita('2026-12-07 06:30:00', fn () => Livewire::test(ListSiswas::class)
            ->mountAction(TestAction::make('ubahStatus')->table($siswa))
            ->assertFormFieldExists('tanggal_keluar', $this->batasTanggal('2026-12-07 23:59:59')));
    }

    public function test_batas_tanggal_lahir_di_form_pengguna_memakai_tanggal_sekolah(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->diJamSekolahWita('2026-12-07 06:30:00', fn () => Livewire::test(CreateUser::class)
            ->assertFormFieldExists('tanggal_lahir', $this->batasTanggal('2026-12-06 23:59:59')));
    }

    /**
     * Pemeriksa isian tanggal: batas atasnya harus $harapan (Filament
     * menambahkan 23:59:59 pada isian tanggal tanpa jam).
     */
    private function batasTanggal(string $harapan): Closure
    {
        return function (DatePicker $isian) use ($harapan): bool {
            $this->assertSame($harapan, $isian->getMaxDate());

            return true;
        };
    }
}
