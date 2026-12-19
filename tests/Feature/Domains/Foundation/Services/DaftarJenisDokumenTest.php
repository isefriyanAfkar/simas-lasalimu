<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Services\DaftarJenisDokumen;
use InvalidArgumentException;
use Tests\Support\JenisDokumenPalsu;
use Tests\TestCase;

/**
 * Registry jenis dokumen resmi: singleton, berisi jenis bawaan aplikasi
 * (roster semester) ditambah yang didaftarkan test.
 */
class DaftarJenisDokumenTest extends TestCase
{
    public function test_daftar_awalnya_hanya_berisi_jenis_bawaan_dan_diikat_sebagai_singleton(): void
    {
        $this->assertSame(['roster-semester', 'surat-tindak-lanjut', 'surat-keluar-umum'], array_keys(app(DaftarJenisDokumen::class)->semua()));
        $this->assertSame(app(DaftarJenisDokumen::class), app(DaftarJenisDokumen::class));
    }

    public function test_jenis_terdaftar_bisa_diambil_menurut_kunci(): void
    {
        $jenis = new JenisDokumenPalsu;
        $daftar = app(DaftarJenisDokumen::class);

        $daftar->daftarkan($jenis);

        $this->assertTrue($daftar->ada('jenis-uji'));
        $this->assertSame($jenis, $daftar->ambil('jenis-uji'));
        $this->assertSame(['roster-semester', 'surat-tindak-lanjut', 'surat-keluar-umum', 'jenis-uji'], array_keys($daftar->semua()));
    }

    public function test_kunci_tidak_dikenal_ditolak(): void
    {
        $daftar = app(DaftarJenisDokumen::class);

        $this->assertFalse($daftar->ada('tidak-ada'));

        $this->expectException(InvalidArgumentException::class);
        $daftar->ambil('tidak-ada');
    }

    public function test_kunci_ganda_ditolak(): void
    {
        $daftar = app(DaftarJenisDokumen::class);
        $daftar->daftarkan(new JenisDokumenPalsu);

        $this->expectException(InvalidArgumentException::class);
        $daftar->daftarkan(new JenisDokumenPalsu);
    }
}
