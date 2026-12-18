<?php

use App\Http\Controllers\DokumenPdfController;
use App\Http\Controllers\FotoJurnalController;
use App\Http\Controllers\FotoPenggunaController;
use App\Http\Controllers\FotoPresensiController;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect(Filament::getPanel('admin')->getLoginUrl()));

Route::get('/presensi/foto/{user}', FotoPresensiController::class)
    ->middleware(['auth', 'signed'])
    ->name('presensi.foto');

Route::get('/jurnal/foto/{pertemuanKelas}', FotoJurnalController::class)
    ->middleware(['auth', 'signed'])
    ->name('jurnal.foto');

Route::get('/dokumen/{dokumenResmi}/pdf', DokumenPdfController::class)
    ->middleware('auth')
    ->name('dokumen.pdf');

Route::get('/foto-pengguna/{user}', FotoPenggunaController::class)
    ->middleware('auth')
    ->name('pengguna.foto');
