<?php

namespace App\Domains\Foundation\Services;

use InvalidArgumentException;

/**
 * Daftar jenis dokumen resmi yang dikenal aplikasi. Diikat sebagai
 * singleton di AppServiceProvider; domain pemilik jenis mendaftarkan
 * jenisnya di sana. Kosong sampai ada jenis yang didaftarkan.
 */
class DaftarJenisDokumen
{
    /**
     * @var array<string, JenisDokumen>
     */
    private array $jenis = [];

    /**
     * @throws InvalidArgumentException bila kunci jenis itu sudah terdaftar
     */
    public function daftarkan(JenisDokumen $jenis): void
    {
        if ($this->ada($jenis->kunci())) {
            throw new InvalidArgumentException("Jenis dokumen \"{$jenis->kunci()}\" sudah terdaftar.");
        }

        $this->jenis[$jenis->kunci()] = $jenis;
    }

    public function ada(string $kunci): bool
    {
        return isset($this->jenis[$kunci]);
    }

    /**
     * @throws InvalidArgumentException bila kunci belum terdaftar
     */
    public function ambil(string $kunci): JenisDokumen
    {
        return $this->jenis[$kunci]
            ?? throw new InvalidArgumentException("Jenis dokumen \"{$kunci}\" tidak dikenal.");
    }

    /**
     * @return array<string, JenisDokumen>
     */
    public function semua(): array
    {
        return $this->jenis;
    }
}
