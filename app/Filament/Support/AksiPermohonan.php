<?php

namespace App\Filament\Support;

use App\Domains\Attendance\Enums\JenisPermohonan;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\RencanaHariBatal;
use App\Domains\Foundation\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Aksi baris permohonan izin dan sakit yang dipakai layar wali kelas (/guru)
 * dan operator (/admin): lihat bukti, batalkan, dan pratinjau hasil
 * pembatalan. Aksi hanya memanggil PermohonanPresensiService, yang menjaga
 * haknya.
 */
final class AksiPermohonan
{
    public static function bukti(): Action
    {
        return Action::make('bukti')
            ->label('Lihat bukti')
            ->icon(Heroicon::OutlinedPaperClip)
            ->visible(fn (PermohonanPresensi $record): bool => $record->bukti_path !== null)
            ->url(fn (PermohonanPresensi $record): string => route('permohonan.bukti', $record))
            ->openUrlInNewTab();
    }

    /**
     * $adaMasukLebihCepat: layar pemanggil menyediakan aksi Masuk lebih cepat
     * untuk baris yang sama, sehingga dialognya boleh menyarankannya.
     */
    public static function batalkan(bool $adaMasukLebihCepat = false): Action
    {
        return Action::make('batalkan')
            ->label('Batalkan')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (PermohonanPresensi $record): bool => $record->dibatalkan_pada === null)
            ->requiresConfirmation()
            ->modalHeading(fn (PermohonanPresensi $record): string => 'Batalkan '.self::sebutan($record).'?')
            ->modalDescription(fn (PermohonanPresensi $record): string|HtmlString => self::pratinjau($record, sarankanMasukLebihCepat: $adaMasukLebihCepat))
            ->modalSubmitActionLabel('Ya, batalkan')
            ->action(function (PermohonanPresensi $record, Action $action): void {
                self::jalankanPembatalan(
                    fn (): array => app(PermohonanPresensiService::class)->batalkan(self::pelaku(), $record),
                    $record->jenis,
                    "{$record->jenis->label()} dibatalkan",
                    $action,
                );
            });
    }

    /**
     * "izin Andi" atau "sakit Andi", untuk judul dialog.
     */
    public static function sebutan(PermohonanPresensi $permohonan): string
    {
        return mb_strtolower($permohonan->jenis->label())." {$permohonan->siswa?->user->name}";
    }

    /**
     * Hasil tiap tanggal bila dibatalkan (atau dipendekkan mulai
     * $tanggalMasuk), atau pesan penolakan Service. Bila ada tanggal yang
     * tetap berlaku, ringkasannya didahulukan ($denganRingkasan), dan bila
     * $sarankanMasukLebihCepat, disarankan aksi Masuk lebih cepat.
     */
    public static function pratinjau(PermohonanPresensi $permohonan, ?string $tanggalMasuk = null, bool $denganRingkasan = true, bool $sarankanMasukLebihCepat = false): string|HtmlString
    {
        try {
            $rencana = app(PermohonanPresensiService::class)->rencanaPembatalan(self::pelaku(), $permohonan, $tanggalMasuk);
        } catch (ValidationException $exception) {
            return self::pesanPertama($exception);
        } catch (AuthorizationException $exception) {
            return $exception->getMessage();
        }

        if ($rencana === []) {
            return 'Tidak ada tanggal yang masih berlaku.';
        }

        $ringkasan = $denganRingkasan ? TampilanPermohonan::ringkasanPembatalan($permohonan->jenis, $rencana, $sarankanMasukLebihCepat) : [];

        return self::susun($ringkasan, $rencana);
    }

    /**
     * Menjalankan pembatalan, lalu memberi tahu hasil tiap tanggalnya. Galat
     * kolom tanggal masuk tampil di formulir; penolakan lain sebagai
     * notifikasi.
     *
     * @param  Closure(): list<RencanaHariBatal>  $kerja
     */
    public static function jalankanPembatalan(Closure $kerja, JenisPermohonan $jenis, string $judul, Action $action): void
    {
        try {
            $hasil = $kerja();
        } catch (ValidationException $exception) {
            if (array_key_exists('tanggal_masuk', $exception->errors())) {
                throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
            }

            self::beritahuPenolakan(self::pesanPertama($exception));

            return;
        } catch (AuthorizationException $exception) {
            self::beritahuPenolakan($exception->getMessage());

            return;
        }

        self::beritahuHasil($jenis, $judul, $hasil);
    }

    /**
     * Notifikasi tetap berisi tanggal yang tetap berlaku (bila ada) dan hasil
     * tiap tanggal.
     *
     * @param  list<RencanaHariBatal>  $hasil
     */
    public static function beritahuHasil(JenisPermohonan $jenis, string $judul, array $hasil): void
    {
        Notification::make()
            ->success()
            ->persistent()
            ->title($judul)
            ->body(self::susun(TampilanPermohonan::ringkasanPembatalan($jenis, $hasil), $hasil)->toHtml())
            ->send();
    }

    /**
     * @param  list<string>  $ringkasan
     * @param  list<RencanaHariBatal>  $rencana
     */
    private static function susun(array $ringkasan, array $rencana): HtmlString
    {
        $rinci = TampilanPermohonan::barisRencana($rencana);

        return TampilanPermohonan::gabung($ringkasan === [] ? $rinci : [...$ringkasan, '', ...$rinci]);
    }

    public static function beritahuPenolakan(string $pesan): void
    {
        Notification::make()->danger()->persistent()->title($pesan)->send();
    }

    public static function pesanPertama(ValidationException $exception): string
    {
        return (string) collect($exception->errors())->flatten()->first();
    }

    public static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
