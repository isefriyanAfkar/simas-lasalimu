<?php

namespace App\Domains\Foundation\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Pengaturan Buku Tamu. Ditulis hanya lewat
 * App\Domains\BukuTamu\Services\PengaturanBukuTamuService.
 *
 * - formulir_dibuka: selama false, formulir publik /tamu hanya menampilkan
 *   pesan penutupan dan tidak menyimpan apa pun.
 */
class PengaturanBukuTamu extends Settings
{
    public bool $formulir_dibuka;

    public static function group(): string
    {
        return 'bukutamu';
    }
}
