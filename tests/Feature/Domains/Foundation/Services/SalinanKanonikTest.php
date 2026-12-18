<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Services\SalinanKanonik;
use InvalidArgumentException;
use stdClass;
use Tests\TestCase;

/**
 * Bentuk JSON kanonik salinan dokumen resmi dan sidik sha256-nya. Nilai
 * yang diharapkan ditulis sebagai literal.
 */
class SalinanKanonikTest extends TestCase
{
    public function test_urutan_kunci_tidak_memengaruhi_hasil_dan_kunci_bersarang_diurutkan(): void
    {
        $kanonik = new SalinanKanonik;

        $satu = $kanonik->keJson(['b' => 1, 'a' => ['y' => 'é/x', 'x' => true], 'c' => [3, 1, 2], 'd' => null]);
        $dua = $kanonik->keJson(['d' => null, 'c' => [3, 1, 2], 'a' => ['x' => true, 'y' => 'é/x'], 'b' => 1]);

        $this->assertSame('{"a":{"x":true,"y":"é/x"},"b":1,"c":[3,1,2],"d":null}', $satu);
        $this->assertSame($satu, $dua);
    }

    public function test_daftar_tetap_urut_dan_kunci_di_dalam_elemennya_diurutkan(): void
    {
        $json = (new SalinanKanonik)->keJson(['baris' => [['z' => 1, 'a' => 2], ['m' => 3]]]);

        $this->assertSame('{"baris":[{"a":2,"z":1},{"m":3}]}', $json);
    }

    public function test_larik_kosong_menjadi_larik_json(): void
    {
        $this->assertSame('{"kosong":[]}', (new SalinanKanonik)->keJson(['kosong' => []]));
    }

    public function test_float_ditolak_termasuk_yang_bersarang(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SalinanKanonik)->keJson(['isi' => ['total' => 1.5]]);
    }

    public function test_objek_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SalinanKanonik)->keJson(['isi' => new stdClass]);
    }

    public function test_sidik_json_kanonik_adalah_sha256_literal(): void
    {
        $kanonik = new SalinanKanonik;
        $json = $kanonik->keJson(['b' => 1, 'a' => ['y' => 'é/x', 'x' => true], 'c' => [3, 1, 2], 'd' => null]);

        $this->assertSame('d3f5d669e84bf198772c1de319d543ff84a467b0869667b860a549687054ed9c', $kanonik->sidik($json));
        $this->assertSame('ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad', $kanonik->sidik('abc'));
    }
}
