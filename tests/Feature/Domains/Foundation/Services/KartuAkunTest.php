<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KataSandiSementara;
use App\Domains\Foundation\Services\PelanggaranAturanPengguna;
use App\Domains\Foundation\Services\UserService;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Kata sandi sementara untuk kartu akun (UserService::buatKataSandiSementara).
 * Sekarang Kamis 10 Desember 2026 pukul 10.00 waktu sekolah.
 */
class KartuAkunTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', config('app.timezone')));
    }

    /**
     * Tiga kata huruf kecil dan dua angka 2–9 (tanpa 0 dan 1, tanpa huruf
     * besar), acak setiap kali.
     */
    public function test_kata_sandi_sementara_tiga_kata_dan_dua_angka(): void
    {
        $semua = [];

        for ($i = 0; $i < 30; $i++) {
            $kataSandi = KataSandiSementara::buat();
            $this->assertMatchesRegularExpression('/^[a-z]{3,8}-[a-z]{3,8}-[a-z]{3,8}-[2-9]{2}$/', $kataSandi);
            $semua[] = $kataSandi;
        }

        $this->assertCount(30, array_unique($semua));
    }

    /**
     * Kata sandi diganti, akun wajib ganti sampai 7 hari lagi, sesi "ingat
     * saya" lama tidak berlaku, dan log tidak memuat kata sandinya.
     */
    public function test_kartu_akun_mengganti_kata_sandi_dan_mencatat_tanpa_kata_sandi(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $operator = User::factory()->operator()->create(['name' => 'Rina', 'username' => 'rina', 'remember_token' => 'token-lama']);

        $kartu = $this->service()->buatKataSandiSementara($superAdmin, $operator);

        $operator->refresh();
        $this->assertSame(['Rina', 'rina', route('filament.admin.auth.login'), '2026-12-17 10:00'], [$kartu->nama, $kartu->username, $kartu->alamatMasuk, $kartu->berlakuSampai->format('Y-m-d H:i')]);
        $this->assertTrue(Hash::check($kartu->kataSandi, $operator->password));
        $this->assertTrue($operator->harus_ganti_kata_sandi);
        $this->assertSame('2026-12-17 10:00:00', $operator->kata_sandi_sementara_sampai->format('Y-m-d H:i:s'));
        $this->assertNotSame('token-lama', $operator->getRememberToken());

        $log = Activity::query()->where('event', 'kata_sandi_sementara_dibuat')->sole();
        $this->assertSame(['berlaku_sampai' => '2026-12-17 10:00'], $log->attribute_changes['attributes']);
        $this->assertTrue($log->causer->is($superAdmin));
        $this->assertStringNotContainsString($kartu->kataSandi, (string) json_encode(Activity::query()->get()->toArray()));
    }

    /**
     * Guru aktif tanpa peran panel masuk lewat panel guru, dengan nama
     * lengkap bergelar di kartunya.
     */
    public function test_kartu_guru_menunjuk_panel_guru_dengan_nama_bergelar(): void
    {
        $ptk = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida', 'username' => 'hafida']))->create(['gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.']);
        $ptk->user->assignRole(Peran::Guru->value);

        $kartu = $this->service()->buatKataSandiSementara(User::factory()->operator()->create(), $ptk->user);

        $this->assertSame(['Dra. Hafida, S.Pd.', route('filament.guru.auth.login')], [$kartu->nama, $kartu->alamatMasuk]);
    }

    public function test_akun_perangkat_presensi_tidak_pernah_diberi_kartu(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $perangkat = User::factory()->create(['password' => 'sandi-kios-lama']);
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        $guru = Ptk::factory()->create();
        $guru->user->assignRole([Peran::Guru->value, Peran::PerangkatPresensi->value]);

        foreach ([$perangkat, $guru->user] as $akun) {
            $this->assertSame('Akun perangkat presensi tidak memakai kartu akun.', $this->service()->alasanTanpaKartu($superAdmin, $akun));
            $this->assertDitolak('Akun perangkat presensi tidak memakai kartu akun.', fn () => $this->service()->buatKataSandiSementara($superAdmin, $akun));
            $this->assertFalse($akun->fresh()->harus_ganti_kata_sandi);
        }

        $this->assertTrue(Hash::check('sandi-kios-lama', $perangkat->fresh()->password));
    }

    public function test_alasan_akun_lain_dilewati(): void
    {
        $operator = User::factory()->operator()->create();
        $operatorLain = User::factory()->operator()->create();
        $nonaktif = User::factory()->nonaktif()->create();
        $nonaktif->assignRole(Peran::PetugasPresensi->value);
        $tendik = Ptk::factory()->tendik()->create();
        $tendik->user->assignRole(Peran::Tendik->value);
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        $this->assertSame('Akun Anda sendiri; ganti kata sandi lewat Profil.', $this->service()->alasanTanpaKartu($operator, $operator));
        $this->assertSame('Anda tidak boleh mengatur ulang akun ini.', $this->service()->alasanTanpaKartu($operator, $operatorLain));
        $this->assertSame('Akun nonaktif.', $this->service()->alasanTanpaKartu($operator, $nonaktif));
        $this->assertSame('Belum punya panel untuk dibuka.', $this->service()->alasanTanpaKartu($operator, $tendik->user));
        $this->assertNull($this->service()->alasanTanpaKartu($operator, $petugas));
    }

    public function test_kata_sandi_sementara_kedaluwarsa_sesudah_batasnya(): void
    {
        $akun = User::factory()->operator()->create();
        $this->service()->buatKataSandiSementara(User::factory()->superAdmin()->create(), $akun);

        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00', config('app.timezone')));
        $this->assertFalse($this->service()->kataSandiSementaraKedaluwarsa($akun->fresh()));

        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:59', config('app.timezone')));
        $this->assertFalse($this->service()->kataSandiSementaraKedaluwarsa($akun->fresh()), 'Menit yang tertulis di kartu masih berlaku sampai detik terakhirnya.');

        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:01:00', config('app.timezone')));
        $this->assertTrue($this->service()->kataSandiSementaraKedaluwarsa($akun->fresh()));
    }

    /**
     * Operator tidak pernah mengetik kata sandi orang lain: kata sandi yang
     * diketik hanya untuk akun perangkat presensi, dijaga Service sendiri.
     */
    public function test_atur_ulang_kata_sandi_diketik_hanya_untuk_akun_perangkat_presensi(): void
    {
        $operator = User::factory()->operator()->create();

        $this->assertDitolak(
            'Kata sandi yang diketik hanya untuk akun perangkat presensi. Akun lain memakai kartu akun.',
            fn () => $this->service()->resetPassword(User::factory()->superAdmin()->create(), $operator, 'kata-sandi-baru-123'),
        );
        $this->assertTrue(Hash::check('password', $operator->fresh()->password));
    }

    /**
     * Akun yang pernah diberi kartu lalu dijadikan perangkat presensi tidak
     * terkunci: atur ulang kata sandinya menghapus penanda kartu.
     */
    public function test_atur_ulang_akun_perangkat_menghapus_penanda_kartu(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $akun = User::factory()->operator()->create();
        $this->service()->buatKataSandiSementara($superAdmin, $akun);
        $akun->syncRoles([Peran::PerangkatPresensi->value]);

        $this->service()->resetPassword($superAdmin, $akun->fresh(), 'kata-sandi-kios-99');

        $akun->refresh();
        $this->assertTrue(Hash::check('kata-sandi-kios-99', $akun->password));
        $this->assertFalse($akun->harus_ganti_kata_sandi);
        $this->assertNull($akun->kata_sandi_sementara_sampai);
    }

    /**
     * Kartu yang masih berlaku disebut di dialog beserta tanggal cetaknya
     * (batas berlaku dikurangi 7 hari); kartu yang sudah lewat tidak.
     */
    public function test_peringatan_kartu_yang_masih_berlaku(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $akun = User::factory()->operator()->create();
        $this->assertNull($this->service()->peringatanKartuMasihBerlaku($akun));

        $this->travelTo(CarbonImmutable::parse('2026-12-08 13:20:00', config('app.timezone')));
        $this->service()->buatKataSandiSementara($superAdmin, $akun);

        $this->travelTo(CarbonImmutable::parse('2026-12-15 13:20:00', config('app.timezone')));
        $this->assertSame('Akun ini punya kartu yang masih berlaku (dicetak 8 Desember). Kartu itu tidak bisa dipakai lagi.', $this->service()->peringatanKartuMasihBerlaku($akun->fresh()));

        $this->travelTo(CarbonImmutable::parse('2026-12-15 13:21:00', config('app.timezone')));
        $this->assertNull($this->service()->peringatanKartuMasihBerlaku($akun->fresh()));
    }

    /**
     * Pilihan "yang belum pernah masuk" diperiksa ulang pada baris yang
     * dikunci: akun yang masuk sesudah daftar disusun tidak diatur ulang.
     */
    public function test_syarat_belum_pernah_masuk_diperiksa_ulang_saat_baris_dikunci(): void
    {
        $akun = User::factory()->operator()->create(['name' => 'Rina']);
        User::query()->whereKey($akun->id)->update(['terakhir_masuk_pada' => '2026-12-10 09:59:00']);

        $this->assertDitolak(
            'Rina baru saja masuk sesudah daftar disusun. Buka lagi Cetak kartu akun.',
            fn () => $this->service()->buatKataSandiSementara(User::factory()->superAdmin()->create(), $akun, hanyaBelumPernahMasuk: true),
        );
        $this->assertFalse($akun->fresh()->harus_ganti_kata_sandi);
    }

    public function test_catat_masuk_mengisi_terakhir_masuk_pada(): void
    {
        $akun = User::factory()->operator()->create();

        $this->service()->catatMasuk($akun);

        $this->assertSame('2026-12-10 10:00:00', $akun->fresh()->terakhir_masuk_pada->format('Y-m-d H:i:s'));
    }

    private function assertDitolak(string $pesan, callable $operasi): void
    {
        try {
            $operasi();
            $this->fail('Seharusnya ditolak.');
        } catch (PelanggaranAturanPengguna $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    private function service(): UserService
    {
        return app(UserService::class);
    }
}
