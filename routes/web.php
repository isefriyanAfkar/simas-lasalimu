<?php

use App\Http\Controllers\FotoPenggunaController;
use App\Http\Controllers\FotoPresensiController;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect(Filament::getPanel('admin')->getLoginUrl()));

Route::get('/presensi/foto/{user}', FotoPresensiController::class)
    ->middleware(['auth', 'signed'])
    ->name('presensi.foto');

Route::get('/foto-pengguna/{user}', FotoPenggunaController::class)
    ->middleware('auth')
    ->name('pengguna.foto');
