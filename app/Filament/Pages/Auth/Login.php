<?php

namespace App\Filament\Pages\Auth;

use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Signing in by username. An attendance device account (Perangkat Presensi)
 * is always remembered, whatever the "Ingat saya" box says, so the gate
 * kiosk signs itself in again after its session runs out. The look-up is
 * one query, run the same way whatever the username (empty, unknown,
 * known), so this look-up adds no difference between them; the rest of the
 * sign-in is Filament's own.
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

        return parent::authenticate();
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
