<?php

namespace Tests\Feature\Domains\People\Services;

use App\Domains\Foundation\Enums\KertasKartuAkun;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\PilihanAkunPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Services\AkunPtkService;
use App\Domains\People\Services\RencanaKartuAkun;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Kartu akun massal guru dan staf. Data: Ani (guru, belum pernah masuk),
 * Budi (guru, sudah pernah masuk), Citra (tendik tanpa peran panel), Dedi
 * (guru, sudah pensiun), Eka (guru yang juga akun perangkat presensi, belum
 * pernah masuk), Fani (tendik petugas presensi, belum pernah masuk).
 */
class AkunPtkServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    /**
     * @var array<string, Ptk>
     */
    private array $ptk = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', config('app.timezone')));
        $this->operator = User::factory()->operator()->create();
        $this->ptk['ani'] = $this->ptkBaru('Ani');
        $this->ptk['budi'] = $this->ptkBaru('Budi');
        $this->ptk['budi']->user->forceFill(['terakhir_masuk_pada' => '2026-12-01 07:00:00'])->save();
        $this->ptk['citra'] = $this->ptkBaru('Citra', tendik: true);
        $this->ptk['dedi'] = $this->ptkBaru('Dedi');
        $this->ptk['dedi']->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-01', 'keterangan_keluar' => 'Pensiun']);
        $this->ptk['eka'] = $this->ptkBaru('Eka');
        $this->ptk['eka']->user->assignRole(Peran::PerangkatPresensi->value);
        $this->ptk['fani'] = $this->ptkBaru('Fani', tendik: true);
        $this->ptk['fani']->user->assignRole(Peran::PetugasPresensi->value);
    }

    public function test_bawaan_yang_belum_pernah_masuk_tanpa_peringatan(): void
    {
        $rencana = $this->service()->rencana($this->operator, PilihanAkunPtk::BelumPernahMasuk);

        $this->assertSame(['ani', 'fani'], $this->username($rencana));
        $this->assertSame([
            ['nama' => 'Citra', 'alasan' => 'Belum punya panel untuk dibuka.'],
            ['nama' => 'Eka', 'alasan' => 'Akun perangkat presensi tidak memakai kartu akun.'],
        ], $rencana->dilewati);
        $this->assertSame(0, $rencana->sudahPernahMasuk);
        $this->assertNull($rencana->peringatan());
    }

    /**
     * Pilihan yang memuat akun yang sudah pernah masuk menyebutnya terpisah.
     */
    public function test_semua_menyebut_akun_yang_sudah_aktif_dipakai(): void
    {
        $rencana = $this->service()->rencana($this->operator, PilihanAkunPtk::Semua);

        $this->assertSame(['ani', 'budi', 'fani'], $this->username($rencana));
        $this->assertSame(1, $rencana->sudahPernahMasuk);
        $this->assertSame('1 akun sudah aktif dipakai. Pemiliknya akan keluar dari semua perangkat dan tidak bisa masuk sampai menerima kartu baru.', $rencana->peringatan());
    }

    public function test_per_orang_hanya_yang_dipilih_dan_tetap_melewati_perangkat_presensi(): void
    {
        $rencana = $this->service()->rencana($this->operator, PilihanAkunPtk::PerOrang, [$this->ptk['budi']->id, $this->ptk['eka']->id, $this->ptk['dedi']->id]);

        $this->assertSame(['budi'], $this->username($rencana));
        $this->assertSame([['nama' => 'Eka', 'alasan' => 'Akun perangkat presensi tidak memakai kartu akun.']], $rencana->dilewati);
        $this->assertSame('1 akun sudah aktif dipakai. Pemiliknya akan keluar dari semua perangkat dan tidak bisa masuk sampai menerima kartu baru.', $rencana->peringatan());
    }

    public function test_cetak_mengganti_kata_sandi_yang_diberi_kartu_saja(): void
    {
        $pdf = $this->service()->cetak($this->operator, PilihanAkunPtk::Semua, [], KertasKartuAkun::A4);

        $this->assertStringStartsWith('%PDF-', $pdf);

        foreach (['ani' => true, 'budi' => true, 'fani' => true, 'citra' => false, 'dedi' => false, 'eka' => false] as $nama => $diganti) {
            $user = $this->ptk[$nama]->user->fresh();
            $this->assertSame($diganti, $user->harus_ganti_kata_sandi, $nama);
            $this->assertSame(! $diganti, Hash::check('password', $user->password), $nama);
        }

        $log = Activity::query()->where('event', 'kartu_akun_dicetak')->sole();
        $this->assertSame(['pilihan' => 'Semua guru dan staf aktif', 'dilewati' => 2, 'jumlah' => 3, 'kertas' => 'A4'], $log->attribute_changes['attributes']);
    }

    public function test_cetak_tanpa_izin_ditolak_service(): void
    {
        $this->expectException(AuthorizationException::class);

        try {
            $this->service()->cetak($this->ptk['fani']->user, PilihanAkunPtk::Semua, [], KertasKartuAkun::A4);
        } finally {
            $this->assertSame(0, User::query()->where('harus_ganti_kata_sandi', true)->count());
        }
    }

    public function test_pilihan_per_orang_berisi_guru_dan_staf_aktif(): void
    {
        $this->assertSame([
            $this->ptk['ani']->id => 'Ani (ani)',
            $this->ptk['budi']->id => 'Budi (budi)',
            $this->ptk['citra']->id => 'Citra (citra)',
            $this->ptk['eka']->id => 'Eka (eka)',
            $this->ptk['fani']->id => 'Fani (fani)',
        ], $this->service()->pilihanPtk());
    }

    /**
     * @return list<string>
     */
    private function username(RencanaKartuAkun $rencana): array
    {
        return array_map(fn (User $user): string => (string) $user->username, $rencana->akun);
    }

    private function ptkBaru(string $nama, bool $tendik = false): Ptk
    {
        $factory = Ptk::factory()->for(User::factory()->state(['name' => $nama, 'username' => strtolower($nama)]));

        return ($tendik ? $factory->tendik() : $factory)->create();
    }

    private function service(): AkunPtkService
    {
        return app(AkunPtkService::class);
    }
}
