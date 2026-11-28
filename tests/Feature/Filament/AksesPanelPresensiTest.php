<?php

namespace Tests\Feature\Filament;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Who the two attendance roles let into the admin panel, and what they see
 * there. The kiosk (the one page a device opens) follows in its own step.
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

    public function test_a_device_account_opens_no_resource_and_no_page_of_the_panel(): void
    {
        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        $this->actingAs($perangkat);

        foreach ($this->semuaUrl() as $url) {
            $this->get($url)->assertForbidden();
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

    public function test_a_petugas_opens_the_dashboard_and_the_profile_but_no_master_data(): void
    {
        $guru = Ptk::factory()->create()->user;
        $guru->assignRole(Peran::PetugasPresensi->value);
        $this->actingAs($guru);

        $this->get(Filament::getPanel('admin')->getUrl())->assertOk();
        $this->get(Filament::getPanel('admin')->getProfileUrl())->assertOk();

        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $this->get($resource::getUrl('index'))->assertForbidden();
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
