<?php

namespace Tests\Feature\Filament\Support;

use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Services\MataPelajaranService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\MataPelajarans\Pages\CreateMataPelajaran;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A refusal from a service is never silent: an error whose key matches no
 * field of the form still shows, as a notification; an error that sits on
 * a field shows there only.
 */
class GalatTanpaFieldTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->operator()->create());
    }

    public function test_an_error_on_no_field_shows_as_a_notification(): void
    {
        $this->mock(MataPelajaranService::class)
            ->shouldReceive('create')
            ->andThrow(ValidationException::withMessages(['baris.0.kode' => 'Kode di baris pertama sudah dipakai.']));

        Livewire::test(CreateMataPelajaran::class)
            ->fillForm(['kode' => 'MTK', 'nama' => 'Matematika'])
            ->call('create')
            ->assertNotified('Kode di baris pertama sudah dipakai.');

        $this->assertSame(0, MataPelajaran::query()->count());
    }

    public function test_an_error_on_a_field_shows_on_the_field_only(): void
    {
        MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);

        Livewire::test(CreateMataPelajaran::class)
            ->fillForm(['kode' => 'MTK', 'nama' => 'Matematika Wajib'])
            ->call('create')
            ->assertHasFormErrors(['kode'])
            ->assertNotNotified();
    }
}
