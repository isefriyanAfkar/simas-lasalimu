<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Services\GambarQr;
use Tests\TestCase;

/**
 * Gambar QR untuk dokumen resmi: PNG sebagai data URI.
 */
class GambarQrTest extends TestCase
{
    public function test_menghasilkan_data_uri_png_yang_sah(): void
    {
        $uri = app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/abcdefghijklmnopqrstuvwxyz234567');

        $this->assertStringStartsWith('data:image/png;base64,', $uri);

        $biner = base64_decode(substr($uri, strlen('data:image/png;base64,')), true);

        $this->assertIsString($biner);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $biner);
        $ukuran = getimagesizefromstring($biner);
        $this->assertIsArray($ukuran);
        $this->assertGreaterThan(40, $ukuran[0]);
    }

    public function test_alamat_berbeda_menghasilkan_gambar_berbeda(): void
    {
        $this->assertNotSame(
            app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'),
            app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'),
        );
    }
}
