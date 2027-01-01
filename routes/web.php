<?php

use App\Http\Controllers\BuktiPermohonanController;
use App\Http\Controllers\DokumenPdfController;
use App\Http\Controllers\FormulirTamuController;
use App\Http\Controllers\FotoJurnalController;
use App\Http\Controllers\FotoPenggunaController;
use App\Http\Controllers\FotoPresensiController;
use App\Http\Controllers\PindaianSuratMasukController;
use App\Http\Controllers\PosterBukuTamuController;
use App\Http\Controllers\RekapBukuTamuPdfController;
use App\Http\Controllers\RekapPerpustakaanPdfController;
use App\Http\Controllers\VerifikasiDokumenController;
use App\Http\Controllers\VerifikasiLaporanLamaController;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', fn () => redirect(Filament::getPanel('admin')->getLoginUrl()));

// Buku tamu publik (tanpa login). Dua alamat lama tetap berfungsi.
Route::get('/tamu', [FormulirTamuController::class, 'tampil'])->name('tamu');
Route::post('/tamu', [FormulirTamuController::class, 'kirim'])->name('tamu.kirim');
Route::get('/tamu/terima-kasih', [FormulirTamuController::class, 'terimaKasih'])->name('tamu.terima-kasih');
Route::redirect('/tamu/umum', '/tamu');
Route::redirect('/tamu/khusus', '/tamu?sebagai=dinas');

Route::get('/buku-tamu/rekap/{bulan}/pdf', RekapBukuTamuPdfController::class)
    ->where('bulan', '[0-9]{4}-[0-9]{2}')
    ->middleware('auth')
    ->name('buku-tamu.rekap.pdf');

Route::get('/buku-tamu/poster/pdf', PosterBukuTamuController::class)
    ->middleware('auth')
    ->name('buku-tamu.poster');

Route::get('/presensi/foto/{user}', FotoPresensiController::class)
    ->middleware(['auth', 'signed'])
    ->name('presensi.foto');

Route::get('/jurnal/foto/{pertemuanKelas}', FotoJurnalController::class)
    ->middleware(['auth', 'signed'])
    ->name('jurnal.foto');

Route::get('/verifikasi/laporan/{uuid}', VerifikasiLaporanLamaController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('verifikasi.laporan-lama');

Route::get('/verifikasi/{kode}', VerifikasiDokumenController::class)
    ->middleware('throttle:verifikasi')
    ->name('verifikasi');

Route::get('/dokumen/{dokumenResmi}/pdf', DokumenPdfController::class)
    ->middleware('auth')
    ->name('dokumen.pdf');

Route::get('/surat-masuk/{suratMasuk}/pindaian', PindaianSuratMasukController::class)
    ->middleware('auth')
    ->name('surat-masuk.pindaian');

Route::get('/permohonan/{permohonanPresensi}/bukti', BuktiPermohonanController::class)
    ->middleware('auth')
    ->name('permohonan.bukti');

Route::get('/perpustakaan/rekap/{bulan}/pdf', RekapPerpustakaanPdfController::class)
    ->where('bulan', '[0-9]{4}-[0-9]{2}')
    ->middleware('auth')
    ->name('perpustakaan.rekap.pdf');

Route::get('/foto-pengguna/{user}', FotoPenggunaController::class)
    ->middleware('auth')
    ->name('pengguna.foto');
