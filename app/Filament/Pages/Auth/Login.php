<?php

namespace App\Filament\Pages\Auth;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use App\Filament\Support\ArahkanKePanel;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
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
 * Selebihnya alur masuk milik Filament.
 */
class Login extends BaseLogin
{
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

        $respons = parent::authenticate();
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
            'data.username' => 'Kata sandi sementara sudah tidak berlaku. Minta operator membuat kartu akun baru.',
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
