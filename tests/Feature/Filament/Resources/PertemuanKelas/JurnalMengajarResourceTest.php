<?php

namespace Tests\Feature\Filament\Resources\PertemuanKelas;

use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PertemuanKelas\Pages\ListPertemuanKelas;
use App\Filament\Resources\PertemuanKelas\PertemuanKelasResource;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Layar Jurnal Mengajar di panel admin, dengan jadwal contoh
 * JadwalMengajarContoh. Sekarang Selasa 8 Desember 2026 pukul 09.00; Senin
 * sudah lewat: jam ke-3 X-B (Hafida) tidak terisi, jam ke-1–2 X-A
 * terlaksana. Ada juga jurnal hari ini.
 */
class JurnalMengajarResourceTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private User $piket;

    private PertemuanKelas $tidakTerisi;

    private PertemuanKelas $terlaksana;

    private PertemuanKelas $hariIni;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJadwalMengajar();
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        $this->piket = User::factory()->create();
        $this->piket->assignRole(Peran::PetugasPresensi->value);
        $this->tidakTerisi = $this->jurnal(['jam_mulai_ke' => 3, 'jam_selesai_ke' => 3, 'mulai' => '08:30:00', 'selesai' => '09:15:00', 'rombel_id' => $this->xb->id, 'status' => 'tidak_terisi', 'materi' => null]);
        $this->terlaksana = $this->jurnal(['jam_mulai_ke' => 1, 'jam_selesai_ke' => 2, 'selesai' => '08:30:00', 'rombel_id' => $this->xa->id]);
        $this->hariIni = $this->jurnal(['tanggal' => '2026-12-08', 'jam_mulai_ke' => 2, 'jam_selesai_ke' => 2, 'rombel_id' => $this->xb->id, 'status' => 'tidak_terisi', 'materi' => null]);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
    }

    public function test_piket_dan_operator_membuka_layar_tetapi_guru_ditolak(): void
    {
        $this->actingAs($this->piket)
            ->get(PertemuanKelasResource::getUrl('index'))
            ->assertOk()
            ->assertSeeText(['Jurnal Mengajar', 'Jam ke-3', 'X-B · Matematika', 'Hafida', 'Tidak terisi']);

        $this->actingAs($this->operator)
            ->get(PertemuanKelasResource::getUrl('index'))
            ->assertOk();

        $this->actingAs($this->hafida->user)
            ->get(PertemuanKelasResource::getUrl('index'))
            ->assertForbidden();
    }

    public function test_bawaannya_jam_tidak_terisi_dari_hari_yang_sudah_lewat(): void
    {
        $this->actingAs($this->piket);

        Livewire::test(ListPertemuanKelas::class)
            ->assertCanSeeTableRecords([$this->tidakTerisi])
            ->assertCanNotSeeTableRecords([$this->terlaksana, $this->hariIni])
            ->filterTable('status', 'terlaksana')
            ->assertCanSeeTableRecords([$this->terlaksana])
            ->assertCanNotSeeTableRecords([$this->tidakTerisi, $this->hariIni]);
    }

    public function test_piket_mengisi_alasan_jam_tidak_terisi(): void
    {
        $this->actingAs($this->piket);

        Livewire::test(ListPertemuanKelas::class)
            ->callAction(TestAction::make('isiAlasan')->table($this->tidakTerisi), ['alasan' => 'lainnya'])
            ->assertHasFormErrors(['keterangan_alasan' => 'Tulis keterangan alasannya.']);

        Livewire::test(ListPertemuanKelas::class)
            ->callAction(TestAction::make('isiAlasan')->table($this->tidakTerisi), ['alasan' => 'rapat'])
            ->assertHasNoFormErrors()
            ->assertNotified('Alasan disimpan');

        $this->assertSame('rapat', $this->tidakTerisi->refresh()->alasan?->value);

        Livewire::test(ListPertemuanKelas::class)
            ->filterTable('status', 'terlaksana')
            ->assertActionHidden(TestAction::make('isiAlasan')->table($this->terlaksana));
    }

    public function test_operator_membuka_kunci_dan_piket_tidak_melihat_aksinya(): void
    {
        $this->actingAs($this->piket);
        Livewire::test(ListPertemuanKelas::class)
            ->assertActionHidden(TestAction::make('bukaKunci')->table($this->tidakTerisi));

        $this->actingAs($this->operator);
        Livewire::test(ListPertemuanKelas::class)
            ->callAction(TestAction::make('bukaKunci')->table($this->tidakTerisi), ['alasan' => ''])
            ->assertHasFormErrors(['alasan' => 'Tulis alasan membuka kunci.']);

        Livewire::test(ListPertemuanKelas::class)
            ->callAction(TestAction::make('bukaKunci')->table($this->tidakTerisi), ['alasan' => 'Guru lupa mengisi'])
            ->assertHasNoFormErrors()
            ->assertNotified('Kunci jurnal dibuka sampai Rabu, 9 Desember 2026 pukul 09.00');

        $this->assertSame('2026-12-09 09:00:00', $this->tidakTerisi->refresh()->dibuka_sampai?->format('Y-m-d H:i:s'));

        Livewire::test(ListPertemuanKelas::class)
            ->assertSeeText('Dibuka sampai Rabu, 9 Desember 2026 pukul 09.00');
    }

    /**
     * Jurnal Senin Hafida untuk Matematika, kecuali $isi menyebut lain.
     *
     * @param  array<string, mixed>  $isi
     */
    private function jurnal(array $isi): PertemuanKelas
    {
        return PertemuanKelas::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tanggal' => '2026-12-07',
            'mata_pelajaran_id' => $this->mtk->id,
            'ptk_id' => $this->hafida->id,
            ...$isi,
        ]);
    }
}
