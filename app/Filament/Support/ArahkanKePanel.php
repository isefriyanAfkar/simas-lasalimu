<?php

namespace App\Filament\Support;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Respons login yang membawa pengguna ke panel lain, dipakai kalau akun itu
 * tidak boleh membuka panel tempat ia masuk tetapi boleh membuka panel lain
 * (misalnya guru yang masuk lewat /admin dibawa ke /guru).
 */
class ArahkanKePanel implements LoginResponse
{
    public function __construct(private string $url) {}

    public function toResponse($request): RedirectResponse|Redirector
    {
        return redirect()->to($this->url);
    }
}
