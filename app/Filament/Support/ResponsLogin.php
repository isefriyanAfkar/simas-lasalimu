<?php

namespace App\Filament\Support;

use App\Domains\Foundation\Models\User;
use App\Filament\Pages\KiosPresensi;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Where the panel sends a user after signing in: a device account
 * (perangkat_presensi) always to the attendance kiosk, the one page it
 * opens; everyone else where Filament would (the page they asked for, or
 * the dashboard). Bound in AppServiceProvider in place of Filament's own.
 */
class ResponsLogin implements LoginResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $user = Filament::auth()->user();

        if ($user instanceof User && $user->adalahPerangkatPresensi()) {
            return redirect(KiosPresensi::getUrl());
        }

        return redirect()->intended(Filament::getUrl());
    }
}
