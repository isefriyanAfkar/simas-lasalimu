<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use Illuminate\Support\Collection;

/**
 * Pilihan aturan poin yang sah untuk layar BK. Layar tidak meng-query
 * aturan_poin sendiri.
 */
class PilihanAturanPoin
{
    /**
     * Aturan pelanggaran yang aktif, urut menurut kategori (bab dan sub-bab)
     * lalu urutan aturan, dengan kategorinya. Butir saldo awal tidak termasuk
     * karena hanya dipakai untuk memindahkan poin dari aplikasi lama. Butir
     * berpemicu otomatis tetap ikut.
     *
     * @return Collection<int, AturanPoin>
     */
    public function pelanggaran(): Collection
    {
        return AturanPoin::query()
            ->select('aturan_poin.*')
            ->join('kategori_poin', 'kategori_poin.id', '=', 'aturan_poin.kategori_poin_id')
            ->where('kategori_poin.jenis', JenisPoin::Pelanggaran->value)
            ->where('aturan_poin.kode', '!=', AturanPoin::KODE_SALDO_AWAL)
            ->whereNull('aturan_poin.dinonaktifkan_pada')
            ->orderBy('kategori_poin.urutan')
            ->orderBy('aturan_poin.urutan')
            ->with('kategori')
            ->get();
    }
}
