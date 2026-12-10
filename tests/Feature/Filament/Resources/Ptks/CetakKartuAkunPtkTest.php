<?php

namespace Tests\Feature\Filament\Resources\Ptks;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use App\Domains\People\Models\Ptk;
use App\Filament\Resources\Ptks\Pages\ListPtks;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Text;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Aksi "Cetak kartu akun" di layar Guru dan Staf: pilihan bawaan, ringkasan
 * dan peringatan di dialog, unduhan PDF, dan hak akses.
 */
class CetakKartuAkunPtkTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PERINGATAN = '1 akun sudah aktif dipakai. Pemiliknya akan keluar dari semua perangkat dan tidak bisa masuk sampai menerima kartu baru.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', config('app.timezone')));
    }

    public function test_bawaan_yang_belum_pernah_masuk_tanpa_peringatan(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $this->ptkBaru('Ani');
        $this->ptkBaru('Budi', pernahMasuk: true);
        $this->ptkBaru('Citra', tendik: true);

        Livewire::test(ListPtks::class)
            ->mountAction('cetakKartuAkun')
            ->assertSchemaStateSet(['pilihan' => 'belum_pernah_masuk', 'kertas' => 'a4'])
            ->assertSchemaComponentExists('jumlah', checkComponentUsing: $this->berisi('1 akun akan diberi kartu.'))
            ->assertSchemaComponentExists('dilewati', checkComponentUsing: $this->berisi('Dilewati:<br>Citra: Belum punya panel untuk dibuka.'))
            ->assertSchemaComponentHidden('peringatan')
            ->assertSchemaComponentHidden('kartuMasihBerlaku');
    }

    /**
     * Pilihan yang memuat akun yang sudah pernah masuk menyebutnya terpisah
     * di dialog konfirmasi.
     */
    public function test_pilihan_semua_menampilkan_peringatan_akun_yang_sudah_aktif(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $this->ptkBaru('Ani');
        $this->ptkBaru('Budi', pernahMasuk: true);

        Livewire::test(ListPtks::class)
            ->mountAction('cetakKartuAkun')
            ->fillForm(['pilihan' => 'semua'])
            ->assertSchemaComponentExists('jumlah', checkComponentUsing: $this->berisi('2 akun akan diberi kartu.'))
            ->assertSchemaComponentVisible('peringatan')
            ->assertSchemaComponentExists('peringatan', checkComponentUsing: $this->berisi(self::PERINGATAN));
    }

    public function test_dialog_menyebut_kartu_yang_masih_berlaku(): void
    {
        $operator = User::factory()->operator()->create();
        $this->actingAs($operator);
        $ani = $this->ptkBaru('Ani');
        $this->travelTo(CarbonImmutable::parse('2026-12-08 13:00:00', config('app.timezone')));
        app(UserService::class)->buatKataSandiSementara($operator, $ani->user);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', config('app.timezone')));

        Livewire::test(ListPtks::class)
            ->mountAction('cetakKartuAkun')
            ->assertSchemaComponentVisible('kartuMasihBerlaku')
            ->assertSchemaComponentExists('kartuMasihBerlaku', checkComponentUsing: $this->berisi('1 akun punya kartu yang masih berlaku (dicetak 8 Desember). Kartu itu tidak bisa dipakai lagi.'))
            ->assertSchemaComponentHidden('peringatan');
    }

    public function test_cetak_mengunduh_pdf_dan_mengganti_kata_sandi(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $ani = $this->ptkBaru('Ani');
        $budi = $this->ptkBaru('Budi', pernahMasuk: true);

        Livewire::test(ListPtks::class)
            ->callAction('cetakKartuAkun', data: ['pilihan' => 'belum_pernah_masuk', 'kertas' => 'f4'])
            ->assertHasNoFormErrors()
            ->assertFileDownloaded('kartu-akun-2026-12-10-1000.pdf');

        $this->assertTrue($ani->user->fresh()->harus_ganti_kata_sandi);
        $this->assertFalse($budi->user->fresh()->harus_ganti_kata_sandi);
    }

    public function test_per_orang_wajib_memilih_orangnya(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $ani = $this->ptkBaru('Ani');

        Livewire::test(ListPtks::class)
            ->callAction('cetakKartuAkun', data: ['pilihan' => 'per_orang', 'ptk' => [], 'kertas' => 'a4'])
            ->assertHasFormErrors(['ptk' => 'required']);

        $this->assertFalse($ani->user->fresh()->harus_ganti_kata_sandi);
    }

    public function test_tanpa_akun_yang_bisa_diberi_kartu_menjadi_notifikasi(): void
    {
        $this->actingAs(User::factory()->operator()->create());
        $this->ptkBaru('Citra', tendik: true);

        Livewire::test(ListPtks::class)
            ->callAction('cetakKartuAkun', data: ['pilihan' => 'semua', 'kertas' => 'a4'])
            ->assertNotified('Tidak ada akun yang bisa diberi kartu.')
            ->assertNoFileDownloaded();
    }

    public function test_tanpa_izin_atur_ulang_massal_aksinya_tidak_ada(): void
    {
        Role::findByName(Peran::Operator->value, 'web')->revokePermissionTo('AturUlangMassal:User');
        $this->actingAs(User::factory()->operator()->create());

        Livewire::test(ListPtks::class)
            ->assertActionHidden('cetakKartuAkun');
    }

    /**
     * @return Closure(Text): bool
     */
    private function berisi(string $isi): Closure
    {
        return fn (Text $teks): bool => (string) $teks->getContent() === $isi;
    }

    private function ptkBaru(string $nama, bool $tendik = false, bool $pernahMasuk = false): Ptk
    {
        $factory = Ptk::factory()->for(User::factory()->state([
            'name' => $nama,
            'username' => strtolower($nama),
            'terakhir_masuk_pada' => $pernahMasuk ? '2026-12-01 07:00:00' : null,
        ]));

        return ($tendik ? $factory->tendik() : $factory)->create();
    }
}
