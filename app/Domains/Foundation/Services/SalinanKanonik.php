<?php

namespace App\Domains\Foundation\Services;

use InvalidArgumentException;

/**
 * Bentuk JSON kanonik untuk salinan dokumen resmi, supaya sidik sha256-nya
 * stabil dan bisa dihitung ulang kapan pun:
 * - kunci larik asosiatif diurutkan (rekursif); urutan daftar (list)
 *   dipertahankan;
 * - hanya string, int, bool, null, dan larik; float dan objek ditolak
 *   dengan InvalidArgumentException, karena pembulatannya tidak stabil;
 * - dikodekan dengan JSON_UNESCAPED_UNICODE dan JSON_UNESCAPED_SLASHES.
 */
class SalinanKanonik
{
    /**
     * @param  array<array-key, mixed>  $pohon
     *
     * @throws InvalidArgumentException
     */
    public function keJson(array $pohon): string
    {
        return json_encode(
            $this->urutkan($pohon),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Sidik sha256 (heksadesimal, 64 karakter) dari JSON kanonik.
     */
    public function sidik(string $json): string
    {
        return hash('sha256', $json);
    }

    /**
     * @param  array<array-key, mixed>  $pohon
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function urutkan(array $pohon): array
    {
        $hasil = [];

        foreach ($pohon as $kunci => $nilai) {
            $hasil[$kunci] = match (true) {
                is_array($nilai) => $this->urutkan($nilai),
                is_string($nilai), is_int($nilai), is_bool($nilai), $nilai === null => $nilai,
                default => throw new InvalidArgumentException('Salinan dokumen hanya boleh berisi teks, bilangan bulat, ya/tidak, dan kosong; ditemukan '.get_debug_type($nilai).'.'),
            };
        }

        if (! array_is_list($pohon)) {
            ksort($hasil, SORT_STRING);
        }

        return $hasil;
    }
}
