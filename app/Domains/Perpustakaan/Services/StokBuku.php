<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu-satunya cara membaca stok buku (P-23). Stok tersedia tidak pernah
 * disimpan, selalu dihitung:
 *
 *   tersedia = jumlah_total
 *            − pinjaman berstatus Dipinjam
 *            − pinjaman berstatus Hilang yang dinyatakan hilang SESUDAH
 *              total terakhir dicatat (revisi_total_saat_hilang sama
 *              dengan revisi_total buku saat ini).
 *
 * Hilang yang dinyatakan sebelum "Catat ulang total" terakhir tidak
 * dipotong lagi, karena hitungan fisik petugas sudah memuatnya. Hasil boleh
 * negatif (stok lama tidak dipercaya); layar menampilkannya sebagai
 * peringatan, bukan penolakan.
 */
class StokBuku
{
    /**
     * Tambahkan sedang_dipinjam dan hilang_belum_terserap ke query buku.
     *
     * @param  Builder<Buku>  $query
     * @return Builder<Buku>
     */
    public function denganHitungan(Builder $query): Builder
    {
        return $query
            ->withCount(['pinjaman as sedang_dipinjam' => fn (Builder $pinjaman): Builder => $pinjaman
                ->where('status', StatusPinjaman::Dipinjam->value)])
            ->withCount(['pinjaman as hilang_belum_terserap' => fn (Builder $pinjaman): Builder => $pinjaman
                ->where('status', StatusPinjaman::Hilang->value)
                ->whereColumn('pinjaman.revisi_total_saat_hilang', 'buku.revisi_total')]);
    }

    /**
     * Stok tersedia satu buku, dibaca segar dari database.
     */
    public function tersedia(Buku $buku): int
    {
        return $this->tersediaDari($this->denganHitungan(Buku::query())->findOrFail($buku->getKey()));
    }

    /**
     * Stok tersedia dari baris buku yang dimuat lewat denganHitungan().
     */
    public function tersediaDari(Buku $buku): int
    {
        return $buku->jumlah_total
            - (int) $buku->getAttribute('sedang_dipinjam')
            - (int) $buku->getAttribute('hilang_belum_terserap');
    }
}
