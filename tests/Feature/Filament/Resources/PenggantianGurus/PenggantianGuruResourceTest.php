<?php

namespace Tests\Feature\Filament\Resources\PenggantianGurus;

use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Filament\Resources\PenggantianGurus\Pages\CreatePenggantianGuru;
use App\Filament\Resources\PenggantianGurus\Pages\ListPenggantianGurus;
use App\Filament\Resources\PenggantianGurus\PenggantianGuruResource;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Layar Guru Pengganti di panel admin, dengan jadwal contoh
 * JadwalMengajarContoh (Senin 7 Desember 2026, 07.10).
 */
class PenggantianGuruResourceTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private User $piket;

    private Ptk $yusuf;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        $this->piket = User::factory()->create();
        $this->piket->assignRole(Peran::PetugasPresensi->value);
        $this->yusuf = $this->guruContoh('Yusuf');
    }

    public function test_piket_dan_operator_membuka_daftar_tetapi_guru_ditolak(): void
    {
        $this->tunjuk(3, $this->sari);

        $this->actingAs($this->piket)
            ->get(PenggantianGuruResource::getUrl('index'))
            ->assertOk()
            ->assertSeeText(['Guru Pengganti', 'Jam ke-3', 'X-B · Matematika', 'Hafida', 'Sari', 'Guru sakit']);
        $this->get(PenggantianGuruResource::getUrl('create'))->assertOk();

        $this->actingAs(User::factory()->operator()->create())
            ->get(PenggantianGuruResource::getUrl('index'))
            ->assertOk();

        $this->actingAs($this->hafida->user);
        $this->get(PenggantianGuruResource::getUrl('index'))->assertForbidden();
        $this->get(PenggantianGuruResource::getUrl('create'))->assertForbidden();
    }

    public function test_daftar_terbaru_lebih_dulu(): void
    {
        $hariIni = $this->tunjuk(3, $this->sari);
        $nanti = $this->tunjuk(3, $this->sari, ['tanggal' => '2026-12-14']);
        $this->actingAs($this->piket);

        Livewire::test(ListPenggantianGurus::class)
            ->assertCanSeeTableRecords([$nanti, $hariIni], inOrder: true);
    }

    public function test_pilihan_form_mengikuti_jadwal_dan_guru_yang_sedang_mengajar(): void
    {
        $this->tunjuk(1, $this->yusuf);
        $this->actingAs($this->piket);

        Livewire::test(CreatePenggantianGuru::class)
            ->fillForm(['tanggal' => '2026-12-07'])
            ->assertFormFieldExists('ptk_asal_id', fn (Select $isian): bool => $this->assertPilihan([$this->darto->id => 'Darto', $this->hafida->id => 'Hafida', $this->sari->id => 'Sari'], $isian))
            ->fillForm(['ptk_asal_id' => $this->hafida->id])
            ->assertFormFieldExists('blok', fn (Select $isian): bool => $this->assertPilihan([$this->blokContoh($this->hafida, 3)->kunci() => 'Jam ke-3 · 08.30–09.15 · X-B · Matematika'], $isian))
            ->fillForm(['blok' => $this->blokContoh($this->hafida, 3)->kunci()])
            ->assertFormFieldExists('ptk_pengganti_id', fn (Select $isian): bool => $this->assertPilihan([$this->darto->id => 'Darto', $this->sari->id => 'Sari', $this->yusuf->id => 'Yusuf'], $isian));
    }

    public function test_piket_menunjuk_lewat_form(): void
    {
        $this->actingAs($this->piket);

        Livewire::test(CreatePenggantianGuru::class)
            ->fillForm($this->isian())
            ->call('create')
            ->assertHasNoFormErrors();

        $penggantian = PenggantianGuru::query()->sole();
        $this->assertSame(
            ['2026-12-07', 3, $this->hafida->id, $this->sari->id, 'sakit', $this->piket->id],
            [$penggantian->tanggal->toDateString(), $penggantian->jam_mulai_ke, $penggantian->ptk_asal_id, $penggantian->ptk_pengganti_id, $penggantian->alasan->value, $penggantian->ditunjuk_oleh],
        );
    }

    public function test_galat_service_tampil_di_fieldnya(): void
    {
        $this->actingAs($this->piket);

        Livewire::test(CreatePenggantianGuru::class)
            ->fillForm($this->isian(['alasan' => 'lainnya']))
            ->call('create')
            ->assertHasFormErrors(['keterangan_alasan' => 'Tulis keterangan alasannya.']);

        $this->assertSame(0, PenggantianGuru::query()->count());
    }

    public function test_batalkan_penunjukan_dan_penolakannya_tampil_sebagai_notifikasi(): void
    {
        $penggantian = $this->tunjuk(3, $this->sari);
        $this->actingAs($this->piket);

        Livewire::test(ListPenggantianGurus::class)
            ->callAction(TestAction::make('batalkan')->table($penggantian))
            ->assertNotified('Penunjukan guru pengganti dibatalkan');
        $this->assertSame(0, PenggantianGuru::query()->count());

        $lagi = $this->tunjuk(3, $this->sari);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        $blok = $this->blokContoh($this->sari, 3);
        app(JurnalMengajarService::class)->isi($this->sari->user, [
            'tanggal' => '2026-12-07',
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
        ], UploadedFile::fake()->createWithContent('bukti.jpg', $this->jpeg()));

        Livewire::test(ListPenggantianGurus::class)
            ->callAction(TestAction::make('batalkan')->table($lagi))
            ->assertNotified('Guru pengganti sudah mengisi jurnal jam ini, jadi penunjukannya tidak bisa dibatalkan.');
        $this->assertSame(1, PenggantianGuru::query()->count());
    }

    public function test_penunjukan_tidak_bisa_diubah(): void
    {
        $this->actingAs($this->piket);

        $this->assertArrayNotHasKey('edit', PenggantianGuruResource::getPages());
    }

    /**
     * @param  array<string, mixed>  $ubah
     * @return array<string, mixed>
     */
    private function isian(array $ubah = []): array
    {
        return [
            'tanggal' => '2026-12-07',
            'ptk_asal_id' => $this->hafida->id,
            'blok' => $this->blokContoh($this->hafida, 3)->kunci(),
            'ptk_pengganti_id' => $this->sari->id,
            'alasan' => 'sakit',
            ...$ubah,
        ];
    }

    /**
     * @param  array<int|string, string>  $harapan
     */
    private function assertPilihan(array $harapan, Select $isian): bool
    {
        $this->assertSame($harapan, $isian->getOptions());

        return true;
    }

    /**
     * @param  array<string, mixed>  $ubah
     */
    private function tunjuk(int $jamKe, Ptk $pengganti, array $ubah = []): PenggantianGuru
    {
        return app(JurnalMengajarService::class)->tunjukPengganti($this->piket, [
            'tanggal' => '2026-12-07',
            'ptk_asal_id' => $this->hafida->id,
            'blok' => $this->blokContoh($this->hafida, $jamKe)->kunci(),
            'ptk_pengganti_id' => $pengganti->id,
            'alasan' => 'sakit',
            ...$ubah,
        ]);
    }

    private function jpeg(): string
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return (string) ob_get_clean();
    }
}
