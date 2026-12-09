<?php

namespace Tests\Feature\Filament;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Filament\Pages\KiosPresensi;
use App\Filament\Resources\KartuPresensis\KartuPresensiResource;
use App\Filament\Resources\PenggantianGurus\PenggantianGuruResource;
use App\Filament\Resources\PertemuanKelas\PertemuanKelasResource;
use App\Filament\Resources\PresensiHarians\PresensiHarianResource;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Who the two attendance roles let into the admin panel, and what they see
 * there. A device opens only the kiosk.
 */
class AksesPanelPresensiTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
    }

    public function test_a_device_account_opens_the_kiosk_and_no_other_resource_or_page_of_the_panel(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        $this->actingAs($perangkat);

        foreach ($this->semuaUrl() as $url) {
            $this->get($url)->assertStatus($url === KiosPresensi::getUrl() ? 200 : 403);
        }
    }

    public function test_a_device_account_cannot_open_its_profile(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);

        $this->actingAs($perangkat)
            ->get(Filament::getPanel('admin')->getProfileUrl())
            ->assertForbidden();
    }

    /**
     * The attendance screens a Petugas Presensi works in; every other
     * resource stays closed.
     *
     * @var list<class-string>
     */
    private const array RESOURCE_PETUGAS = [
        KartuPresensiResource::class,
        PresensiHarianResource::class,
        PenggantianGuruResource::class,
        PertemuanKelasResource::class,
    ];

    public function test_a_petugas_opens_the_dashboard_the_profile_and_the_attendance_screens_but_no_master_data(): void
    {
        $guru = Ptk::factory()->create()->user;
        $guru->assignRole(Peran::PetugasPresensi->value);
        $this->actingAs($guru);

        $this->get(Filament::getPanel('admin')->getUrl())->assertOk();
        $this->get(Filament::getPanel('admin')->getProfileUrl())->assertOk();

        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $this->get($resource::getUrl('index'))->assertStatus(in_array($resource, self::RESOURCE_PETUGAS, true) ? 200 : 403);
        }
    }

    public function test_an_operator_still_opens_the_dashboard(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get(Filament::getPanel('admin')->getUrl())
            ->assertOk();
    }

    /**
     * The index of every resource and every page of the panel.
     *
     * @return list<string>
     */
    private function semuaUrl(): array
    {
        $panel = Filament::getPanel('admin');
        $urls = [];

        foreach ($panel->getResources() as $resource) {
            $urls[] = $resource::getUrl('index');
        }

        foreach ($panel->getPages() as $page) {
            $urls[] = $page::getUrl();
        }

        $this->assertNotEmpty($urls);

        return $urls;
    }
}
