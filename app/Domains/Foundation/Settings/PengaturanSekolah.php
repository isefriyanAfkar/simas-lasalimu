<?php

namespace App\Domains\Foundation\Settings;

use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\ZonaWaktu;
use Spatie\LaravelSettings\Settings;

/**
 * School identity. Written only through PengaturanSekolahService.
 * Every property but zona_waktu is null until the settings are saved for
 * the first time; zona_waktu starts as WITA and is applied as the
 * application's time zone at boot (PengaturanSekolahService::terapkanZonaWaktu).
 *
 * A property docblock would stop spatie/laravel-settings from casting by the
 * property type (it reads only the docblock's @var), so notes go here.
 */
class PengaturanSekolah extends Settings
{
    public ZonaWaktu $zona_waktu;

    public ?string $nama_sekolah;

    public ?string $npsn;

    public ?Jenjang $jenjang;

    public ?string $alamat;

    public ?string $telepon;

    public ?string $email;

    /**
     * Path of the logo on the public disk.
     */
    public ?string $logo;

    public static function group(): string
    {
        return 'sekolah';
    }
}
