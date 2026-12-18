<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KonfirmasiKataSandi;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Konfirmasi kata sandi 15 menit (Foundation): penanda waktu di sesi,
 * penolakan kata sandi salah, dan batas 5 percobaan gagal per menit per
 * akun.
 */
class KonfirmasiKataSandiTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $kepsek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', config('app.timezone')));
        $this->kepsek = User::factory()->create(['password' => Hash::make('rahasia-benar')]);
        session()->flush();
    }

    public function test_belum_pernah_konfirmasi_tidak_berlaku(): void
    {
        $this->assertFalse($this->service()->masihBerlaku());
    }

    public function test_konfirmasi_benar_berlaku(): void
    {
        $this->service()->konfirmasi($this->kepsek, 'rahasia-benar');

        $this->assertTrue($this->service()->masihBerlaku());
    }

    public function test_masih_berlaku_tepat_lima_belas_menit_lalu_habis_sedetik_kemudian(): void
    {
        $this->service()->konfirmasi($this->kepsek, 'rahasia-benar');

        $this->travel(15)->minutes();
        $this->assertTrue($this->service()->masihBerlaku());

        $this->travel(1)->seconds();
        $this->assertFalse($this->service()->masihBerlaku());
    }

    public function test_kata_sandi_salah_ditolak_dan_tidak_menandai(): void
    {
        try {
            $this->service()->konfirmasi($this->kepsek, 'salah');
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $galat) {
            $this->assertSame('Kata sandi salah.', $galat->errors()['kata_sandi'][0]);
        }

        $this->assertFalse($this->service()->masihBerlaku());
    }

    public function test_percobaan_keenam_dalam_semenit_terkunci_walau_kata_sandi_benar(): void
    {
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->service()->konfirmasi($this->kepsek, 'salah');
            } catch (ValidationException) {
            }
        }

        try {
            $this->service()->konfirmasi($this->kepsek, 'rahasia-benar');
            $this->fail('Seharusnya terkunci.');
        } catch (ValidationException $galat) {
            $this->assertMatchesRegularExpression('/^Terlalu banyak percobaan\. Coba lagi dalam \d+ detik\.$/', $galat->errors()['kata_sandi'][0]);
        }

        $this->assertFalse($this->service()->masihBerlaku());
    }

    public function test_kata_sandi_kosong_adalah_galat_validasi_dan_tidak_dihitung_percobaan_gagal(): void
    {
        for ($i = 0; $i < 6; $i++) {
            try {
                $this->service()->konfirmasi($this->kepsek, '');
                $this->fail('Seharusnya ditolak.');
            } catch (ValidationException $galat) {
                $this->assertSame('Masukkan kata sandi Anda untuk melanjutkan.', $galat->errors()['kata_sandi'][0]);
            }
        }

        $this->assertFalse($this->service()->masihBerlaku());
        $this->assertSame(0, RateLimiter::attempts('konfirmasi-sandi:'.$this->kepsek->getKey()));

        $this->service()->konfirmasi($this->kepsek, 'rahasia-benar');

        $this->assertTrue($this->service()->masihBerlaku());
    }

    public function test_kunci_hilang_sesudah_semenit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->service()->konfirmasi($this->kepsek, 'salah');
            } catch (ValidationException) {
            }
        }

        $this->travel(61)->seconds();
        $this->service()->konfirmasi($this->kepsek, 'rahasia-benar');

        $this->assertTrue($this->service()->masihBerlaku());
    }

    public function test_akun_lain_tidak_ikut_terkunci(): void
    {
        $lain = User::factory()->create(['password' => Hash::make('sandi-lain')]);

        for ($i = 0; $i < 6; $i++) {
            try {
                $this->service()->konfirmasi($this->kepsek, 'salah');
            } catch (ValidationException) {
            }
        }

        $this->service()->konfirmasi($lain, 'sandi-lain');

        $this->assertTrue($this->service()->masihBerlaku());
    }

    public function test_kata_sandi_tidak_masuk_log(): void
    {
        Log::spy();

        try {
            $this->service()->konfirmasi($this->kepsek, 'salah-rahasia-xyz');
        } catch (ValidationException) {
        }

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
        $this->assertSame(0, Activity::query()->count());
    }

    private function service(): KonfirmasiKataSandi
    {
        return app(KonfirmasiKataSandi::class);
    }
}
