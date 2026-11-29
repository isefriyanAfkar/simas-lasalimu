<?php

namespace App\Filament\Pages;

use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Attendance\Services\WaktuSekolah;
use App\Domains\Foundation\Models\User;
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
 * time, status) shows in large type with a sound for accepted and refused.
 *
 * Open to whoever holds Pindai:PresensiHarian (the device account, Petugas
 * Presensi, operator); excluded from Shield's page permissions. The device
 * account lands here after signing in (App\Filament\Support\ResponsLogin).
 *
 * Staying signed in all day: the page calls tetapHidup() every five
 * minutes, so the session (SESSION_LIFETIME) never runs out while it is
 * open; after a laptop sleeps past it, the 419 answer reloads the page
 * (the "remember me" cookie signs the device in again) and asks for the
 * scan once more. Deactivating the account or resetting its password ends
 * it at once.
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
     * Whether the scan was accepted, for the sound; null for an empty
     * reading, which is ignored.
     */
    public function pindai(string $kode): ?bool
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

        return $hasil->diterima;
    }

    /**
     * Called every five minutes by the page: keeps the session alive and
     * shows the school's clock.
     */
    public function tetapHidup(): void
    {
        $this->jamServer = str_replace(':', '.', app(WaktuSekolah::class)->sekarang()->format('H:i'));
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
