<?php

namespace Tests\Feature\Filament\Resources\PengecualianWaktuPresensis;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PengecualianWaktuPresensis\Pages\CreatePengecualianWaktuPresensi;
use App\Filament\Resources\PengecualianWaktuPresensis\Pages\EditPengecualianWaktuPresensi;
use App\Filament\Resources\PengecualianWaktuPresensis\Pages\ListPengecualianWaktuPresensis;
use App\Filament\Resources\PengecualianWaktuPresensis\PengecualianWaktuPresensiResource;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PengecualianWaktuPresensiResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
    }

    public function test_operator_opens_the_list(): void
    {
        $pengecualian = PengecualianWaktuPresensi::factory()->create();

        $this->actingAs(User::factory()->operator()->create())
            ->get(PengecualianWaktuPresensiResource::getUrl('index'))
            ->assertOk()
            ->assertSeeText('Pengecualian Jam');

        Livewire::test(ListPengecualianWaktuPresensis::class)
            ->assertCanSeeTableRecords([$pengecualian]);
    }

    public function test_a_user_without_role_cannot_open_any_page(): void
    {
        $pengecualian = PengecualianWaktuPresensi::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->get(PengecualianWaktuPresensiResource::getUrl('index'))->assertForbidden();
        $this->get(PengecualianWaktuPresensiResource::getUrl('create'))->assertForbidden();
        $this->get(PengecualianWaktuPresensiResource::getUrl('edit', ['record' => $pengecualian]))->assertForbidden();
    }

    public function test_operator_creates_an_exception_through_the_form(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(CreatePengecualianWaktuPresensi::class)
            ->fillForm($this->dataSah())
            ->call('create')
            ->assertHasNoFormErrors();

        $pengecualian = PengecualianWaktuPresensi::query()->sole();
        $this->assertSame(['2026-12-02', '10:00:00', 'Rapat guru'], [$pengecualian->tanggal->toDateString(), $pengecualian->mulai_pulang, $pengecualian->keterangan]);
    }

    public function test_a_duplicate_date_shows_on_the_date_field(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-02', 'kelompok' => KelompokPresensi::Siswa]);

        Livewire::test(CreatePengecualianWaktuPresensi::class)
            ->fillForm($this->dataSah())
            ->call('create')
            ->assertHasFormErrors(['tanggal']);
    }

    public function test_operator_changes_and_deletes_an_exception(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $pengecualian = PengecualianWaktuPresensi::factory()->create(['tanggal' => '2026-12-02', 'kelompok' => KelompokPresensi::Siswa]);

        Livewire::test(EditPengecualianWaktuPresensi::class, ['record' => $pengecualian->getRouteKey()])
            ->fillForm(['keterangan' => 'Ujian'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Ujian', $pengecualian->refresh()->keterangan);

        Livewire::test(ListPengecualianWaktuPresensis::class)
            ->callAction(TestAction::make('hapus')->table($pengecualian));

        $this->assertSame(0, PengecualianWaktuPresensi::query()->count());
    }

    public function test_an_exception_refused_for_a_closed_day_shows_as_a_notification(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        PenutupanPresensi::query()->create(['tanggal' => '2026-12-05', 'kelompok' => 'siswa', 'hari_sekolah' => false, 'jumlah_alpa' => 0, 'jumlah_tanpa_pulang' => 0, 'ditutup_pada' => '2026-12-07 06:00:00']);

        Livewire::test(CreatePengecualianWaktuPresensi::class)
            ->fillForm([...$this->dataSah(), 'tanggal' => '2026-12-05', 'kelompok' => 'siswa'])
            ->call('create')
            ->assertNotified('Presensi Siswa tanggal 2026-12-05 sudah ditutup sebagai hari tanpa sekolah, jadi tidak bisa dijadikan hari sekolah lagi. Kalau memang ada sekolah pada tanggal itu, isi presensi manual.');

        $this->assertSame(0, PengecualianWaktuPresensi::query()->count());
    }

    /**
     * @return array<string, string>
     */
    private function dataSah(): array
    {
        return [
            'tanggal' => '2026-12-02', 'kelompok' => 'siswa',
            'mulai_masuk' => '06:00', 'batas_masuk' => '07:15', 'mulai_pulang' => '10:00', 'batas_pulang' => '12:00',
            'keterangan' => 'Rapat guru',
        ];
    }
}
