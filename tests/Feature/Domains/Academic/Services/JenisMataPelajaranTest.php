<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Services\MataPelajaranService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\MataPelajarans\Pages\CreateMataPelajaran;
use App\Filament\Resources\MataPelajarans\Pages\EditMataPelajaran;
use App\Filament\Resources\MataPelajarans\Pages\ListMataPelajarans;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * The kind of a subject (jenis): umum, pilihan, muatan lokal or layanan.
 * A subject stores no JP.
 */
class JenisMataPelajaranTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_a_subject_is_umum_unless_another_kind_is_chosen(): void
    {
        $mataPelajaran = $this->service()->create(['kode' => 'MTK', 'nama' => 'Matematika']);

        $this->assertSame(JenisMapel::Umum, $mataPelajaran->fresh()->jenis);
    }

    /**
     * @return array<string, array{string, JenisMapel}>
     */
    public static function jenis(): array
    {
        return [
            'umum' => ['umum', JenisMapel::Umum],
            'pilihan' => ['pilihan', JenisMapel::Pilihan],
            'muatan lokal' => ['muatan_lokal', JenisMapel::MuatanLokal],
            'layanan' => ['layanan', JenisMapel::Layanan],
            'kegiatan' => ['kegiatan', JenisMapel::Kegiatan],
        ];
    }

    #[DataProvider('jenis')]
    public function test_every_kind_can_be_saved(string $nilai, JenisMapel $jenis): void
    {
        $mataPelajaran = $this->service()->create(['kode' => 'BIO', 'nama' => 'Biologi', 'jenis' => $nilai]);

        $this->assertSame($jenis, $mataPelajaran->fresh()->jenis);
    }

    public function test_an_unknown_kind_is_refused(): void
    {
        try {
            $this->service()->create(['kode' => 'BIO', 'nama' => 'Biologi', 'jenis' => 'wajib']);
            $this->fail('An unknown kind was saved.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Jenis mata pelajaran tidak dikenal.'], $exception->errors()['jenis']);
        }

        $this->assertSame(0, MataPelajaran::query()->count());
    }

    public function test_update_changes_the_kind_and_keeps_it_when_none_is_given(): void
    {
        $mataPelajaran = $this->service()->create(['kode' => 'BIO', 'nama' => 'Biologi']);

        $this->service()->update($mataPelajaran, ['kode' => 'BIO', 'nama' => 'Biologi', 'jenis' => 'pilihan']);
        $this->assertSame(JenisMapel::Pilihan, $mataPelajaran->fresh()->jenis);

        $this->service()->update($mataPelajaran, ['kode' => 'BIO', 'nama' => 'Biologi Lanjut']);
        $this->assertSame(JenisMapel::Pilihan, $mataPelajaran->fresh()->jenis);
    }

    public function test_the_kind_kegiatan_is_offered_with_its_label(): void
    {
        $this->assertSame('Kegiatan', JenisMapel::options()['kegiatan']);
    }

    public function test_a_change_of_kind_is_logged(): void
    {
        $mataPelajaran = $this->service()->create(['kode' => 'BIO', 'nama' => 'Biologi']);
        $this->service()->update($mataPelajaran, ['kode' => 'BIO', 'nama' => 'Biologi', 'jenis' => 'pilihan']);

        $updated = Activity::query()->where('event', 'updated')->where('subject_type', $mataPelajaran->getMorphClass())->sole();
        $this->assertSame(['jenis' => 'pilihan'], $updated->attribute_changes['attributes']);
    }

    public function test_operator_chooses_the_kind_in_the_form_and_sees_it_in_the_list(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(CreateMataPelajaran::class)
            ->assertFormFieldExists('jenis')
            ->assertSchemaStateSet(['jenis' => 'umum'])
            ->fillForm(['kode' => 'bio', 'nama' => 'Biologi', 'jenis' => 'pilihan'])
            ->call('create')
            ->assertHasNoFormErrors();

        $biologi = MataPelajaran::query()->sole();
        $this->assertSame(JenisMapel::Pilihan, $biologi->jenis);

        $matematika = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);

        Livewire::test(ListMataPelajarans::class)
            ->assertTableColumnFormattedStateSet('jenis', 'Pilihan', $biologi)
            ->filterTable('jenis', 'pilihan')
            ->assertCanSeeTableRecords([$biologi])
            ->assertCanNotSeeTableRecords([$matematika]);

        Livewire::test(EditMataPelajaran::class, ['record' => $biologi->getRouteKey()])
            ->assertSchemaStateSet(['jenis' => 'pilihan']);
    }

    public function test_a_layanan_subject_stores_its_service_and_the_change_is_logged(): void
    {
        $bk = $this->service()->create(['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'jenis' => 'layanan', 'layanan' => 'bk']);

        $this->assertSame(LayananMapel::Bk, $bk->fresh()->layanan);

        $this->service()->update($bk, ['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'layanan' => 'perpustakaan']);

        $this->assertSame(LayananMapel::Perpustakaan, $bk->fresh()->layanan);
        $diubah = Activity::query()->where('event', 'updated')->where('subject_type', $bk->getMorphClass())->sole();
        $this->assertSame(['layanan' => 'perpustakaan'], $diubah->attribute_changes['attributes']);
    }

    public function test_an_update_without_a_service_keeps_it(): void
    {
        $bk = $this->service()->create(['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'jenis' => 'layanan', 'layanan' => 'bk']);

        $this->service()->update($bk, ['kode' => 'BK', 'nama' => 'Bimbingan dan Konseling']);

        $this->assertSame(LayananMapel::Bk, $bk->fresh()->layanan);
    }

    public function test_a_service_on_a_subject_of_another_kind_is_refused(): void
    {
        try {
            $this->service()->create(['kode' => 'MTK', 'nama' => 'Matematika', 'jenis' => 'umum', 'layanan' => 'bk']);
            $this->fail('Layanan tersimpan pada mapel berjenis umum.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Layanan hanya untuk mata pelajaran berjenis Layanan.'], $exception->errors()['layanan']);
        }

        $this->assertSame(0, MataPelajaran::query()->count());
    }

    public function test_an_unknown_service_is_refused(): void
    {
        try {
            $this->service()->create(['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'jenis' => 'layanan', 'layanan' => 'uks']);
            $this->fail('Layanan yang tidak dikenal tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Layanan tidak dikenal.'], $exception->errors()['layanan']);
        }
    }

    public function test_changing_the_kind_away_from_layanan_clears_the_service(): void
    {
        $bk = $this->service()->create(['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'jenis' => 'layanan', 'layanan' => 'bk']);

        $this->service()->update($bk, ['kode' => 'BK', 'nama' => 'Bimbingan Konseling', 'jenis' => 'kegiatan']);

        $this->assertSame(JenisMapel::Kegiatan, $bk->fresh()->jenis);
        $this->assertNull($bk->fresh()->layanan);
    }

    public function test_the_service_field_shows_only_for_the_kind_layanan(): void
    {
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(CreateMataPelajaran::class)
            ->assertFormFieldHidden('layanan')
            ->fillForm(['kode' => 'bk', 'nama' => 'Bimbingan Konseling', 'jenis' => 'layanan'])
            ->assertFormFieldVisible('layanan')
            ->fillForm(['layanan' => 'bk'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(LayananMapel::Bk, MataPelajaran::query()->sole()->layanan);
    }

    private function service(): MataPelajaranService
    {
        return app(MataPelajaranService::class);
    }
}
