<?php

namespace App\Filament\Pages\Auth;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PembatasPercobaanMasuk;
use App\Domains\Foundation\Services\PercobaanMasukDitolak;
use App\Domains\Foundation\Services\UserService;
use App\Filament\Support\ArahkanKePanel;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use SensitiveParameter;

/**
 * Masuk dengan nama pengguna, dipakai panel admin dan panel guru.
 *
 * - Akun Perangkat Presensi selalu diingat, apa pun isi kotak "Ingat saya",
 *   supaya kios gerbang masuk lagi sendiri sesudah sesinya habis.
 *   Pencariannya satu query yang dijalankan sama untuk nama pengguna apa
 *   pun (kosong, tidak dikenal, dikenal), jadi tidak menambah perbedaan di
 *   antara ketiganya.
 * - Akun yang tidak boleh membuka panel tempat ia masuk, tetapi boleh
 *   membuka panel lain, tetap masuk dan dibawa ke panel itu (guru yang
 *   masuk lewat /admin ke /guru, operator yang masuk lewat /guru ke
 *   /admin). Akun yang tidak boleh membuka panel mana pun ditolak dengan
 *   pesan login biasa.
 * - Kata sandi sementara dari kartu akun yang sudah lewat batas
 *   berlakunya ditolak dengan pesan khusus, sesudah melewati pembatas
 *   percobaan masuk.
 *
 * - Percobaan masuk dibatasi PembatasPercobaanMasuk (per nama pengguna
 *   dan IP, bukan per IP saja seperti bawaan Filament), supaya guru yang
 *   berbagi satu IP WiFi tidak saling mengunci. Saat ditolak, pesannya
 *   menghitung mundur di browser dan tombol Masuk mati selama nama
 *   pengguna yang ditolak masih terisi (login/hitung-mundur.blade.php dan
 *   login/skrip.blade.php).
 *
 * Selebihnya alur masuk milik Filament.
 */
class Login extends BaseLogin
{
    #[Locked]
    public ?int $sisaDetikTerkunci = null;

    #[Locked]
    public ?string $namaPenggunaTerkunci = null;

    public function authenticate(): ?LoginResponse
    {
        $username = User::normalizeUsername((string) ($this->data['username'] ?? ''));
        $akunPerangkat = User::query()
            ->where('username', $username)
            ->whereHas('roles', fn (Builder $query): Builder => $query->where('name', Peran::PerangkatPresensi->value))
            ->exists();

        if ($akunPerangkat) {
            $this->data['remember'] = true;
        }

        $respons = $this->authenticateDenganPembatas($username);
        $pengguna = Filament::auth()->user();

        if ($respons === null || ! $pengguna instanceof User) {
            return $respons;
        }

        $this->tolakKataSandiSementaraKedaluwarsa($pengguna);

        $panel = $this->panelYangBolehDibuka($pengguna);

        return $panel === null || $panel->getId() === Filament::getCurrentOrDefaultPanel()->getId()
            ? $respons
            : new ArahkanKePanel($panel->getUrl());
    }

    /**
     * Menjalankan alur masuk Filament di dalam PembatasPercobaanMasuk.
     * Pengiriman tantangan MFA bukan percobaan masuk baru (Filament
     * membatasinya sendiri per pengguna), jadi dilewatkan. Hanya galat
     * validasi yang dihitung gagal; nilai kosong (tantangan MFA diminta
     * atau notifikasi dibatasi MFA) tidak dihitung dan tidak mengosongkan.
     *
     * Sisa detik dan nama pengguna yang ditolak pembatas disimpan di
     * sisaDetikTerkunci dan namaPenggunaTerkunci untuk hitung mundur di
     * browser, dan dikosongkan di awal setiap percobaan.
     */
    private function authenticateDenganPembatas(string $username): ?LoginResponse
    {
        $this->sisaDetikTerkunci = null;
        $this->namaPenggunaTerkunci = null;

        if ($this->isSubmittingMultiFactorChallenge()) {
            return parent::authenticate();
        }

        $ip = (string) request()->ip();
        $pembatas = app(PembatasPercobaanMasuk::class);

        try {
            $pembatas->periksa($username, $ip);
        } catch (PercobaanMasukDitolak $ditolak) {
            $this->sisaDetikTerkunci = $ditolak->sisaDetik;
            $this->namaPenggunaTerkunci = $username;

            throw $ditolak;
        }

        try {
            $respons = parent::authenticate();
        } catch (ValidationException $galat) {
            $pembatas->catatGagal($username, $ip);

            throw $galat;
        }

        if ($respons !== null) {
            $pembatas->catatBerhasil($username, $ip);
        }

        return $respons;
    }

    /**
     * Pembatas bawaan Filament (5 percobaan per menit per IP, semuanya
     * dihitung) dimatikan, diganti PembatasPercobaanMasuk di
     * authenticateDenganPembatas. Hanya authenticate yang memanggilnya.
     *
     * @param  mixed  $maxAttempts
     * @param  mixed  $decaySeconds
     * @param  mixed  $method
     * @param  mixed  $component
     */
    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null): void {}

    /**
     * Masuk dengan kata sandi sementara yang sudah lewat batas berlakunya
     * dibatalkan dengan pesan khusus. Diperiksa sesudah Filament menerima
     * kata sandinya, supaya tetap melewati pembatas percobaan masuk; kata
     * sandi yang salah mendapat pesan login biasa.
     */
    private function tolakKataSandiSementaraKedaluwarsa(User $pengguna): void
    {
        if (! app(UserService::class)->kataSandiSementaraKedaluwarsa($pengguna)) {
            return;
        }

        Filament::auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        throw ValidationException::withMessages([
            'data.username' => UserService::PESAN_KARTU_KEDALUWARSA,
        ]);
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        return $user instanceof User && $this->panelYangBolehDibuka($user) !== null;
    }

    /**
     * Panel yang boleh dibuka akun itu: panel halaman login ini lebih dulu,
     * lalu panel lain menurut urutan pendaftarannya.
     */
    private function panelYangBolehDibuka(User $user): ?Panel
    {
        $sekarang = Filament::getCurrentOrDefaultPanel();

        foreach ([$sekarang, ...Filament::getPanels()] as $panel) {
            if ($user->canAccessPanel($panel)) {
                return $panel;
            }
        }

        return null;
    }

    /**
     * Isi halaman login Filament, ditambah penghubung hitung mundur
     * penolakan masuk sesudah form.
     */
    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return parent::content($schema)
            ->components([
                ...$schema->getComponents(withActions: false, withHidden: true),
                View::make('filament.pages.auth.login.hitung-mundur')
                    ->liberatedFromContainerGrid()
                    ->viewData(fn (): array => [
                        'sisaDetik' => $this->sisaDetikTerkunci,
                        'namaPengguna' => $this->namaPenggunaTerkunci,
                    ]),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getUsernameFormComponent(),
                $this->getPasswordFormComponent(),
                $this->getRememberFormComponent(),
            ]);
    }

    protected function getUsernameFormComponent(): Component
    {
        return TextInput::make('username')
            ->label('Nama pengguna')
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{username: string, password: string}
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return [
            'username' => User::normalizeUsername((string) $data['username']),
            'password' => $data['password'],
        ];
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.username' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }
}
