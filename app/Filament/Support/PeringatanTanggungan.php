<?php

namespace App\Filament\Support;

/**
 * Menyusun teks modal Ubah status siswa dan PTK: keterangan dasar ditambah
 * peringatan tanggungan dari kontrak TanggunganSebelumKeluar bila ada. Hanya
 * peringatan; tidak pernah menghalangi perubahan status.
 */
final class PeringatanTanggungan
{
    /**
     * @param  list<string>  $tanggungan
     */
    public static function deskripsi(string $dasar, array $tanggungan): string
    {
        if ($tanggungan === []) {
            return $dasar;
        }

        return $dasar.' Perhatian: '.implode(' ', $tanggungan).' Pinjaman tidak ikut berubah dan perubahan status tidak dihalangi.';
    }
}
