<?php

namespace App\Filament\Support;

use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\DokumenRoster;
use App\Domains\Academic\Services\PdfRoster;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Foundation\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Aksi "Cetak PDF" sebuah versi roster, dipakai di daftar versi Roster
 * Pelajaran (versi baris itu) dan di Lihat Jadwal (versi yang sedang
 * dilihat). Pengguna memilih kertas; kertas yang tidak muat menurut
 * PdfRoster::alasanTidakMuat tampil nonaktif dengan alasannya, dan
 * bawaannya kertas pertama yang muat (urutan KertasCetak). Isi disusun
 * DokumenRoster, digambar PdfRoster, lalu diunduh sebagai stream. Cetak
 * yang ditolak (guru tanpa
 * kode, pengaturan tanda tangan belum lengkap, atau waktu dan memori
 * membuat PDF habis) menjadi notifikasi. Galat lain saat PdfRoster
 * membuat PDF dicatat ke log galat dan menjadi notifikasi PESAN_GAGAL,
 * tanpa unduhan.
 * Akses mengikuti VersiRosterPolicy (view).
 */
final class AksiCetakRoster
{
    /**
     * Pesan untuk galat lain saat PdfRoster membuat PDF; galatnya sendiri
     * dicatat ke log galat.
     */
    public const string PESAN_GAGAL = 'Roster belum bisa dicetak karena PDF gagal dibuat. Coba lagi; kalau tetap gagal, hubungi admin.';

    /**
     * @param  (Closure(): ?VersiRoster)|null  $versiHalaman  versi untuk aksi halaman; null untuk aksi baris tabel
     */
    public static function make(?Closure $versiHalaman = null): Action
    {
        $versi = fn (?VersiRoster $record): ?VersiRoster => $versiHalaman === null ? $record : $versiHalaman();
        /** @var array<int, array<string, string>> $alasanPerVersi */
        $alasanPerVersi = [];

        return Action::make('cetakPdf')
            ->label('Cetak PDF')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->authorize(function (?VersiRoster $record) use ($versi): bool {
                $user = Filament::auth()->user();
                $dicetak = $versi($record);

                return $user instanceof User && $dicetak !== null && $user->can('view', $dicetak);
            })
            ->modalHeading('Cetak roster')
            ->modalSubmitActionLabel('Unduh PDF')
            ->schema(function (?VersiRoster $record) use ($versi, &$alasanPerVersi): array {
                $dicetak = $versi($record);
                $kunci = $dicetak?->getKey() ?? 0;
                $alasan = $alasanPerVersi[$kunci] ??= self::alasanTidakMuat($dicetak);
                $pilihan = [];

                foreach (KertasCetak::cases() as $kertas) {
                    $pilihan[$kertas->value] = $alasan[$kertas->value] ?? $kertas->label();
                }

                $bawaan = array_key_first(array_diff_key($pilihan, $alasan)) ?? KertasCetak::F4Tegak->value;

                return [
                    Select::make('kertas')
                        ->label('Kertas')
                        ->options($pilihan)
                        ->disableOptionWhen(fn (string $value): bool => isset($alasan[$value]))
                        ->default($bawaan)
                        ->selectablePlaceholder(false)
                        ->required(),
                ];
            })
            ->action(function (?VersiRoster $record, array $data) use ($versi): ?StreamedResponse {
                $dicetak = $versi($record);

                if ($dicetak === null) {
                    return null;
                }

                try {
                    $isi = app(DokumenRoster::class)->untuk($dicetak);
                } catch (PelanggaranAturanAkademik $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return null;
                }

                try {
                    $hasil = app(PdfRoster::class)->buat($isi, KertasCetak::from($data['kertas']));
                } catch (PelanggaranAturanAkademik $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return null;
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title(self::PESAN_GAGAL)->send();

                    return null;
                }

                return response()->streamDownload(function () use ($hasil): void {
                    echo $hasil->isi;
                }, app(DokumenRoster::class)->namaFile($dicetak), ['Content-Type' => 'application/pdf']);
            });
    }

    /**
     * Kertas yang tidak muat untuk versi ini menurut PdfRoster (dihitung
     * dengan metrik, tanpa menggambar). Kalau isi cetaknya belum bisa
     * disusun, tidak ada kertas yang dinonaktifkan; penolakannya muncul
     * saat mengunduh.
     *
     * @return array<string, string> nilai kertas => alasan
     */
    private static function alasanTidakMuat(?VersiRoster $versi): array
    {
        if ($versi === null) {
            return [];
        }

        try {
            return app(PdfRoster::class)->alasanTidakMuat(app(DokumenRoster::class)->untuk($versi));
        } catch (PelanggaranAturanAkademik) {
            return [];
        }
    }
}
