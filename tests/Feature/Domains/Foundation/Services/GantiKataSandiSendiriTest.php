<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Pemilik akun membuat kata sandinya sendiri sesudah masuk dengan kata
 * sandi sementara (UserService::gantiKataSandiSendiri), dengan aturan yang
 * ramah orang awam.
 */
class GantiKataSandiSendiriTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $akun;

    private string $sementara;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->akun = User::factory()->operator()->create(['name' => 'Rina Wati', 'username' => 'rinawati', 'remember_token' => 'token-lama']);
        $this->sementara = app(UserService::class)->buatKataSandiSementara(User::factory()->superAdmin()->create(), $this->akun)->kataSandi;
        $this->akun->refresh();
    }

    public function test_kata_sandi_baru_menghapus_penanda_dan_dicatat_tanpa_isinya(): void
    {
        $token = $this->akun->getRememberToken();

        app(UserService::class)->gantiKataSandiSendiri($this->akun, ['password' => 'melati-pagi-27', 'password_confirmation' => 'melati-pagi-27']);

        $this->akun->refresh();
        $this->assertTrue(Hash::check('melati-pagi-27', $this->akun->password));
        $this->assertFalse($this->akun->harus_ganti_kata_sandi);
        $this->assertNull($this->akun->kata_sandi_sementara_sampai);
        $this->assertNotSame($token, $this->akun->getRememberToken());

        $log = Activity::query()->where('event', 'kata_sandi_diubah_sendiri')->sole();
        $this->assertTrue($log->causer->is($this->akun));
        $this->assertTrue($log->subject->is($this->akun));
        $this->assertStringNotContainsString('melati-pagi-27', (string) json_encode($log->toArray()));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function kataSandiDitolak(): array
    {
        return [
            'kurang dari 8 karakter' => ['mawar7', 'Kata sandi minimal 8 karakter.'],
            'sama dengan nama pengguna' => ['RinaWati', 'Kata sandi tidak boleh sama dengan nama pengguna atau nama Anda.'],
            'sama dengan nama' => ['rina wati', 'Kata sandi tidak boleh sama dengan nama pengguna atau nama Anda.'],
            'terlalu umum' => ['12345678', 'Kata sandi terlalu mudah ditebak. Pakai gabungan dua kata dan angka, misalnya: melati-pagi-27.'],
            'terlalu umum huruf besar' => ['Password', 'Kata sandi terlalu mudah ditebak. Pakai gabungan dua kata dan angka, misalnya: melati-pagi-27.'],
        ];
    }

    #[DataProvider('kataSandiDitolak')]
    public function test_kata_sandi_yang_ditolak(string $kataSandi, string $pesan): void
    {
        $this->assertGalat($pesan, ['password' => $kataSandi, 'password_confirmation' => $kataSandi]);
    }

    public function test_kata_sandi_sementara_tidak_boleh_dipakai_lagi(): void
    {
        $this->assertGalat('Kata sandi baru tidak boleh sama dengan kata sandi dari kartu akun.', ['password' => $this->sementara, 'password_confirmation' => $this->sementara]);
    }

    public function test_ulangi_kata_sandi_harus_sama(): void
    {
        $this->assertGalat('Ulangi kata sandi belum sama.', ['password' => 'melati-pagi-27', 'password_confirmation' => 'melati-pagi-28']);
    }

    /**
     * @param  array<string, string>  $data
     */
    private function assertGalat(string $pesan, array $data): void
    {
        try {
            app(UserService::class)->gantiKataSandiSendiri($this->akun, $data);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame([$pesan], $exception->errors()['password']);
        }

        $this->assertTrue($this->akun->fresh()->harus_ganti_kata_sandi);
        $this->assertTrue(Hash::check($this->sementara, $this->akun->fresh()->password));
    }
}
