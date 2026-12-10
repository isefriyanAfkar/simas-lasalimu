<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\KertasKartuAkun;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KartuAkunService;
use App\Domains\Foundation\Services\PdfKartuAkun;
use App\Domains\Foundation\Services\PelanggaranAturanPengguna;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Kartu akun satu orang (Kelola Pengguna) dan banyak orang (cetak massal):
 * kata sandi diganti dan PDF dibuat dalam satu transaksi.
 */
class KartuAkunServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', config('app.timezone')));
    }

    public function test_kartu_satu_akun_mengganti_kata_sandi_dan_menghasilkan_pdf(): void
    {
        $petugas = $this->petugas('petugas1');

        $pdf = $this->service()->cetakSatu(User::factory()->operator()->create(), $petugas, KertasKartuAkun::A4);

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertTrue($petugas->fresh()->harus_ganti_kata_sandi);
        $this->assertFalse(Hash::check('password', $petugas->fresh()->password));
    }

    public function test_pengguna_tanpa_izin_ubah_pengguna_ditolak_service(): void
    {
        $petugas = $this->petugas('petugas1');

        $this->expectException(AuthorizationException::class);

        try {
            $this->service()->cetakSatu($this->petugas('petugas2'), $petugas, KertasKartuAkun::A4);
        } finally {
            $this->assertFalse($petugas->fresh()->harus_ganti_kata_sandi);
        }
    }

    /**
     * Kalau PDF gagal dibuat, kata sandi tidak jadi diganti, supaya tidak
     * ada akun terkunci tanpa kartu.
     */
    public function test_pdf_gagal_membatalkan_penggantian_kata_sandi(): void
    {
        $petugas = $this->petugas('petugas1');
        $this->mock(PdfKartuAkun::class)->shouldReceive('buat')->andThrow(new RuntimeException('dompdf gagal'));

        try {
            $this->service()->cetakBanyak(User::factory()->superAdmin()->create(), [$petugas], KertasKartuAkun::A4, ['pilihan' => 'Semua']);
            $this->fail('Seharusnya gagal.');
        } catch (RuntimeException $exception) {
            $this->assertSame('dompdf gagal', $exception->getMessage());
        }

        $this->assertTrue(Hash::check('password', $petugas->fresh()->password));
        $this->assertFalse($petugas->fresh()->harus_ganti_kata_sandi);
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_kartu_banyak_akun_dicatat_sekali_dengan_ringkasannya(): void
    {
        $operator = User::factory()->operator()->create();
        $akun = [$this->petugas('petugas1'), $this->petugas('petugas2')];

        $pdf = $this->service()->cetakBanyak($operator, $akun, KertasKartuAkun::F4, ['pilihan' => 'Yang belum pernah masuk', 'dilewati' => 1]);

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(2, User::query()->where('harus_ganti_kata_sandi', true)->count());
        $log = Activity::query()->where('event', 'kartu_akun_dicetak')->sole();
        $this->assertTrue($log->causer->is($operator));
        $this->assertSame(['pilihan' => 'Yang belum pernah masuk', 'dilewati' => 1, 'jumlah' => 2, 'kertas' => 'F4'], $log->attribute_changes['attributes']);
        $this->assertSame(2, Activity::query()->where('event', 'kata_sandi_sementara_dibuat')->count());
    }

    /**
     * Pilihan "yang belum pernah masuk" diperiksa ulang pada baris yang
     * dikunci: kalau satu akun ternyata sudah masuk, seluruh cetak batal.
     */
    public function test_kartu_banyak_memeriksa_ulang_yang_belum_pernah_masuk(): void
    {
        $akun = [$this->petugas('petugas1'), $this->petugas('petugas2')];
        User::query()->whereKey($akun[1]->id)->update(['terakhir_masuk_pada' => '2026-12-10 09:59:00']);

        try {
            $this->service()->cetakBanyak(User::factory()->superAdmin()->create(), $akun, KertasKartuAkun::A4, [], hanyaBelumPernahMasuk: true);
            $this->fail('Seharusnya ditolak.');
        } catch (PelanggaranAturanPengguna $exception) {
            $this->assertStringEndsWith('baru saja masuk sesudah daftar disusun. Buka lagi Cetak kartu akun.', $exception->getMessage());
        }

        $this->assertSame(0, User::query()->where('harus_ganti_kata_sandi', true)->count());
    }

    /**
     * Semua akun dikunci dan dimuat (beserta peran dan data guru) dalam satu
     * query, sehingga setiap akun tambahan hanya menambah penyimpanan kata
     * sandinya dan lognya (2 query).
     */
    public function test_kartu_banyak_mengunci_semua_akun_sekaligus(): void
    {
        $pelaku = User::factory()->superAdmin()->create();
        $satu = $this->jumlahQueryCetak($pelaku, [$this->petugas('petugas1')]);
        $empat = $this->jumlahQueryCetak($pelaku, [$this->petugas('petugas2'), $this->petugas('petugas3'), $this->petugas('petugas4'), $this->petugas('petugas5')]);

        $this->assertLessThanOrEqual(2 * 3, $empat - $satu, "1 akun: {$satu} query, 4 akun: {$empat} query.");
    }

    public function test_kartu_banyak_tanpa_izin_atur_ulang_massal_ditolak(): void
    {
        $operator = User::factory()->operator()->create();
        $operator->roles()->first()?->revokePermissionTo('AturUlangMassal:User');

        $this->expectException(AuthorizationException::class);

        $this->service()->cetakBanyak($operator->fresh(), [$this->petugas('petugas1')], KertasKartuAkun::A4, []);
    }

    public function test_kartu_banyak_tanpa_akun_ditolak(): void
    {
        $this->expectException(PelanggaranAturanPengguna::class);
        $this->expectExceptionMessage('Tidak ada akun yang bisa diberi kartu.');

        $this->service()->cetakBanyak(User::factory()->operator()->create(), [], KertasKartuAkun::A4, []);
    }

    /**
     * @param  list<User>  $akun
     */
    private function jumlahQueryCetak(User $pelaku, array $akun): int
    {
        $pelaku = $pelaku->fresh();
        $akun = array_map(fn (User $satu): User => $satu->fresh(), $akun);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->service()->cetakBanyak($pelaku, $akun, KertasKartuAkun::A4, []);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function petugas(string $username): User
    {
        $user = User::factory()->create(['username' => $username]);
        $user->assignRole(Peran::PetugasPresensi->value);

        return $user;
    }

    private function service(): KartuAkunService
    {
        return app(KartuAkunService::class);
    }
}
