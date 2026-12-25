<?php

use App\Http\Controllers\FormulirTamuController;
use Filament\Facades\Filament;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (): string => Filament::getPanel('admin')->getLoginUrl());
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Formulir publik buku tamu: sesi kedaluwarsa (419) kembali ke formulir dengan
        // pesan yang jelas dan isian teks dipertahankan, bukan halaman 419 mentah.
        $exceptions->render(function (HttpException $exception, Request $request) {
            if ($exception->getStatusCode() !== 419 || ! $request->is('tamu')) {
                return null;
            }

            return redirect()->route('tamu')
                ->withInput(FormulirTamuController::isianLama($request))
                ->withErrors(['formulir' => 'Halaman sudah terlalu lama terbuka. Silakan periksa isian lalu kirim sekali lagi.']);
        });
    })->create();
