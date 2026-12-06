<?php

namespace App\Filament\Pages;

use App\Domains\Attendance\Enums\HasilScan;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\URL;
use UnitEnum;

/**
 * The gate kiosk: full screen, without the panel's menu. A card reader or a
 * USB QR scanner types the code into the always-focused field and Enter
 * sends it to PresensiGerbangService::pindai(); the result (name, photo,
 * time, status) shows in large type with a sound per kind of result. The
 * browser side (queue, hiding the previous result, sounds, errors, focus)
 * is in resources/views/filament/pages/kios-presensi/skrip.blade.php and is
 * tested by hand with docs/uji-manual-kios.md.
 *
 * Open to whoever holds Pindai:PresensiHarian (the device account, Petugas
 * Presensi, operator); excluded from Shield's page permissions. The device
 * account lands here after signing in (App\Filament\Support\ResponsLogin).
 *
 * Staying signed in all day: the page calls tetapHidup() every five
 * minutes, also while hidden (keep-alive), and at once when it is seen
 * again, so the session (SESSION_LIFETIME) never runs out while it is
 * open; after a laptop sleeps past it, the 419 answer reloads the page
 * (the "remember me" cookie signs the device in again) and asks for the
 * scan once more. On HTTPS a same-origin request passes Laravel's request
 * forgery check by its Sec-Fetch-Site header, so a lost session is simply
 * renewed by the "remember me" cookie without any 419. Deactivating the
 * account or resetting its password ends it at once.
 *
 * The photo comes through a signed link to the presensi.foto route, valid
 * for two minutes, so the device never needs the right to view students.
 */
class KiosPresensi extends Page
{
    protected static string $layout = 'filament-panels::components.layout.base';

    protected string $view = 'filament.pages.kios-presensi';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Kios Presensi';

    protected static ?string $title = 'Kios Presensi';

    protected static ?string $slug = 'kios-presensi';

    /**
     * The last scan, as shown: diterima, hasil, pesan, status, jam, nama,
     * keterangan and foto (a signed URL or null). Null before the first scan.
     *
     * @var array{diterima: bool, hasil: string, pesan: string, status: string, jam: string, nama: string|null, keterangan: string|null, foto: string|null}|null
     */
    public ?array $hasil = null;

    public string $jamServer = '';

    /**
     * The server time of the last tetapHidup() in milliseconds since the
     * epoch, and the school's time zone, for the browser clock.
     */
    public int $waktuServerMs = 0;

    public string $zonaWaktu = '';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('Pindai:PresensiHarian');
    }

    public function mount(): void
    {
        $this->tetapHidup();
    }

    /**
     * The kind of result, for the sound: diterima (arrival or leaving
     * recorded), ganda (already recorded, nothing changed) or ditolak; null
     * for an empty reading, which is ignored.
     */
    public function pindai(string $kode): ?string
    {
        if (trim($kode) === '') {
            return null;
        }

        $hasil = app(PresensiGerbangService::class)->pindai($this->pelaku(), $kode);
        $foto = $hasil->userId === null ? null : User::query()->whereKey($hasil->userId)->whereNotNull('foto')->exists();

        $this->hasil = [
            'diterima' => $hasil->diterima,
            'hasil' => $hasil->hasil->value,
            'pesan' => $hasil->pesan,
            'status' => $hasil->status,
            'jam' => $hasil->jam,
            'nama' => $hasil->nama,
            'keterangan' => $hasil->keterangan,
            'foto' => $foto ? URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $hasil->userId]) : null,
        ];
        $this->tetapHidup();

        return match (true) {
            ! $hasil->diterima => 'ditolak',
            $hasil->hasil === HasilScan::Ganda => 'ganda',
            default => 'diterima',
        };
    }

    /**
     * Called every five minutes by the page (also while it is hidden), and at
     * once when it is seen again: keeps the session alive and gives the
     * school's clock. The browser shows the time from the server time and
     * the school's time zone returned here, plus the time passed on the
     * device since, so a clock held back while hidden is right again.
     *
     * @return array{ms: int, zona: string}
     */
    public function tetapHidup(): array
    {
        $sekarang = app(WaktuSekolah::class)->sekarang();
        $this->jamServer = str_replace(':', '.', $sekarang->format('H:i'));
        $this->waktuServerMs = (int) $sekarang->getTimestampMs();
        $this->zonaWaktu = $sekarang->getTimezone()->getName();

        return ['ms' => $this->waktuServerMs, 'zona' => $this->zonaWaktu];
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
