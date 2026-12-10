<?php

namespace App\Domains\Foundation\Services;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Isi satu kartu akun cetak: nama (bergelar untuk guru dan staf), nama
 * pengguna, kata sandi sementara, alamat masuk panelnya, dan batas berlaku
 * kata sandi sementara. Kata sandinya hanya ada di objek ini dan di PDF
 * yang dibuat darinya; yang tersimpan di database hanya hash-nya.
 */
final readonly class KartuAkun
{
    public function __construct(
        public string $nama,
        public string $username,
        #[SensitiveParameter] public string $kataSandi,
        public string $alamatMasuk,
        public CarbonImmutable $berlakuSampai,
    ) {}
}
