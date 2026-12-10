<?php

namespace App\Filament\Support;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use App\Filament\Pages\Auth\BuatKataSandi;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * Penjaga panel admin dan panel guru (authMiddleware persisten, sehingga
 * berlaku juga untuk permintaan Livewire) bagi akun yang masuk dengan kata
 * sandi sementara (harus_ganti_kata_sandi):
 * - kalau kata sandi sementaranya sudah kedaluwarsa, sesi ini (termasuk
 *   yang masuk lewat "Ingat saya") dikeluarkan dan dibawa ke halaman masuk;
 * - selain itu dialihkan ke halaman Buat kata sandi panel itu dari halaman
 *   mana pun, kecuali halaman itu sendiri dan Keluar.
 */
class WajibGantiKataSandi
{
    public function __construct(private readonly UserService $userService) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $pengguna = Filament::auth()->user();

        if (! $pengguna instanceof User || ! $pengguna->harus_ganti_kata_sandi) {
            return $next($request);
        }

        if ($this->userService->kataSandiSementaraKedaluwarsa($pengguna)) {
            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->to(Filament::getLoginUrl() ?? '/');
        }

        if ($request->routeIs('filament.*.pages.buat-kata-sandi', 'filament.*.auth.logout')) {
            return $next($request);
        }

        return redirect()->to(BuatKataSandi::getUrl());
    }
}
