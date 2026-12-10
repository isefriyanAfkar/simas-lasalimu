<?php

namespace App\Filament\Support;

use App\Domains\Foundation\Enums\KertasKartuAkun;
use App\Domains\Foundation\Services\PelanggaranAturanPengguna;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Bagian bersama aksi kartu akun (Guru dan Staf, Kelola Pengguna): pilihan
 * kertas, dan unduhan PDF dari KartuAkunService. Aturan yang ditolak
 * Service menjadi notifikasi. Galat lain dicatat ke log galat dan menjadi
 * notifikasi PESAN_GAGAL; karena kata sandi dan PDF dibuat dalam satu
 * transaksi, kata sandi lama tetap berlaku.
 */
final class UnduhKartuAkun
{
    public const string PESAN_GAGAL = 'Kartu akun belum bisa dibuat. Kata sandi tidak diubah. Coba lagi; kalau tetap gagal, hubungi admin.';

    public const string KETERANGAN = 'Kata sandi sementara berlaku 7 hari dan hanya ada di PDF ini; sesudah diunduh, kata sandinya tidak bisa dilihat lagi. Saat pertama masuk, pemilik akun diminta membuat kata sandi sendiri.';

    /**
     * Peringatan di dialog kartu satu akun kalau akun itu sudah pernah masuk.
     */
    public const string PERINGATAN_SATU_AKUN = 'Akun ini sudah aktif dipakai. Pemiliknya akan keluar dari semua perangkat dan tidak bisa masuk sampai menerima kartu baru.';

    public static function pilihanKertas(): Select
    {
        return Select::make('kertas')
            ->label('Kertas')
            ->options(KertasKartuAkun::options())
            ->default(KertasKartuAkun::A4->value)
            ->selectablePlaceholder(false)
            ->required();
    }

    /**
     * @param  Closure(): string  $buatPdf
     */
    public static function unduh(Closure $buatPdf, string $namaFile): ?StreamedResponse
    {
        try {
            $pdf = $buatPdf();
        } catch (PelanggaranAturanPengguna $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return null;
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title(self::PESAN_GAGAL)->send();

            return null;
        }

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, $namaFile, ['Content-Type' => 'application/pdf']);
    }
}
