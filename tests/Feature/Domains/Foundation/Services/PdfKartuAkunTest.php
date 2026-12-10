<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\KertasKartuAkun;
use App\Domains\Foundation\Services\KartuAkun;
use App\Domains\Foundation\Services\PdfKartuAkun;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Kartu akun cetak: isi tiap kartu dan jumlah kartu per lembar.
 */
class PdfKartuAkunTest extends TestCase
{
    public function test_kartu_memuat_nama_username_kata_sandi_alamat_qr_dan_batas(): void
    {
        $html = app(PdfKartuAkun::class)->html([
            $this->kartu('Dra. Hafida, S.Pd.', 'hafida', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login'),
            $this->kartu('Budi <b>Santoso</b>', 'budi', 'awan-laut-tebu-29', 'https://simas.sch.id/admin/login'),
        ], KertasKartuAkun::A4);

        foreach (['Dra. Hafida, S.Pd.', 'hafida', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login', 'awan-laut-tebu-29', 'https://simas.sch.id/admin/login', 'Budi &lt;b&gt;Santoso&lt;/b&gt;'] as $isi) {
            $this->assertStringContainsString($isi, $html);
        }

        $this->assertStringNotContainsString('<b>Santoso</b>', $html);
        $this->assertSame(2, substr_count($html, 'Berlaku sampai Kamis, 17 Desember 2026 pukul 10.00'));
        $this->assertSame(2, substr_count($html, 'src="data:image/png;base64,'));
        $this->assertSame(2, substr_count($html, 'Saat pertama masuk, Anda diminta membuat kata sandi sendiri.'));
    }

    public function test_jumlah_lembar_mengikuti_kertas(): void
    {
        $sembilan = array_fill(0, 9, $this->kartu('Guru', 'guru', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login'));

        $this->assertSame(2, substr_count(app(PdfKartuAkun::class)->html($sembilan, KertasKartuAkun::A4), 'data-lembar'));
        $this->assertSame(1, substr_count(app(PdfKartuAkun::class)->html($sembilan, KertasKartuAkun::F4), 'data-lembar'));
        $this->assertSame(1, substr_count(app(PdfKartuAkun::class)->html(array_slice($sembilan, 0, 8), KertasKartuAkun::A4), 'data-lembar'));
    }

    public function test_menghasilkan_pdf(): void
    {
        $pdf = app(PdfKartuAkun::class)->buat([$this->kartu('Guru', 'guru', 'kopi-meja-padi-47', 'https://simas.sch.id/guru/login')], KertasKartuAkun::F4);

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    private function kartu(string $nama, string $username, string $kataSandi, string $alamat): KartuAkun
    {
        return new KartuAkun($nama, $username, $kataSandi, $alamat, CarbonImmutable::parse('2026-12-17 10:00:00'));
    }
}
