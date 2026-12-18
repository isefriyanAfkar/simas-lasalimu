<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Services\AlamatVerifikasi;
use Tests\TestCase;

/**
 * Alamat dasar QR verifikasi dibaca dari APP_URL (config app.url), bukan
 * dari host permintaan, dan diperiksa kelayakannya.
 */
class AlamatVerifikasiTest extends TestCase
{
    public function test_alamat_dasar_dan_url_verifikasi_dari_app_url(): void
    {
        config(['app.url' => 'https://simas.sekolah.id/']);

        $alamat = new AlamatVerifikasi;

        $this->assertSame('https://simas.sekolah.id', $alamat->dasar());
        $this->assertSame('https://simas.sekolah.id/verifikasi/abcdefghijklmnopqrstuvwxyz234567', $alamat->urlUntuk('abcdefghijklmnopqrstuvwxyz234567'));
        $this->assertNull($alamat->masalah());
    }

    public function test_http_dilaporkan_bermasalah(): void
    {
        config(['app.url' => 'http://simas.sekolah.id']);

        $this->assertStringContainsString('https', (string) (new AlamatVerifikasi)->masalah());
    }

    public function test_localhost_dan_127_0_0_1_dilaporkan_bermasalah(): void
    {
        foreach (['https://localhost', 'https://localhost:8000', 'https://127.0.0.1', 'https://LOCALHOST', 'https://[::1]'] as $url) {
            config(['app.url' => $url]);

            $this->assertNotNull((new AlamatVerifikasi)->masalah(), $url);
        }
    }

    public function test_alamat_kosong_atau_tanpa_host_dilaporkan_bermasalah(): void
    {
        foreach ([null, '', 'simas', 'https://'] as $url) {
            config(['app.url' => $url]);

            $this->assertNotNull((new AlamatVerifikasi)->masalah(), var_export($url, true));
        }
    }
}
