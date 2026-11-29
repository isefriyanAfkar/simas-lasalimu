<?php

namespace Tests\Feature\Routes;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The kiosk shows the photo of the person just scanned through a signed
 * link that lasts two minutes, so a device account sees that photo without
 * any right to view students or staff.
 */
class FotoPresensiTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $perangkat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('foto-pengguna/budi.png', UploadedFile::fake()->image('budi.png')->getContent());
        $this->perangkat = User::factory()->create();
        $this->perangkat->assignRole(Peran::PerangkatPresensi->value);
    }

    public function test_a_device_sees_the_photo_through_a_signed_link(): void
    {
        $budi = User::factory()->create(['foto' => 'foto-pengguna/budi.png']);

        $this->actingAs($this->perangkat)
            ->get(URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $budi]))
            ->assertOk();
    }

    public function test_an_unsigned_a_tampered_or_an_expired_link_is_refused(): void
    {
        $budi = User::factory()->create(['foto' => 'foto-pengguna/budi.png']);
        $ani = User::factory()->create(['foto' => 'foto-pengguna/budi.png']);
        $this->actingAs($this->perangkat);

        $this->get(route('presensi.foto', ['user' => $budi]))->assertForbidden();
        $this->get(str_replace('/'.$budi->id.'?', '/'.$ani->id.'?', URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $budi])))->assertForbidden();

        $kedaluwarsa = URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $budi]);
        $this->travel(3)->minutes();
        $this->get($kedaluwarsa)->assertForbidden();
    }

    public function test_a_user_without_the_scan_permission_is_refused_even_with_a_signed_link(): void
    {
        $budi = User::factory()->create(['foto' => 'foto-pengguna/budi.png']);

        $this->actingAs(User::factory()->create())
            ->get(URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $budi]))
            ->assertForbidden();
    }

    public function test_a_photo_outside_the_photo_folder_is_never_served(): void
    {
        Storage::disk('local')->put('rahasia.png', 'x');
        $budi = User::factory()->create(['foto' => 'foto-pengguna/../rahasia.png']);

        $this->actingAs($this->perangkat)
            ->get(URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $budi]))
            ->assertNotFound();
    }

    public function test_signing_out_closes_the_link(): void
    {
        $budi = User::factory()->create(['foto' => 'foto-pengguna/budi.png']);

        $this->get(URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $budi]))
            ->assertRedirect('/admin/login');
    }
}
