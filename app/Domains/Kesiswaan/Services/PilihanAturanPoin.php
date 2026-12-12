<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use Illuminate\Support\Collection;

/**
 * Pilihan aturan poin yang sah untuk layar BK. Layar tidak meng-query
 * aturan_poin sendiri.
 */
class PilihanAturanPoin
{
    public function __construct(private PoinSiswa $poinSiswa) {}

    /**
     * Aturan pelanggaran yang aktif, urut menurut kategori (bab dan sub-bab)
     * lalu urutan aturan, dengan kategorinya. Butir saldo awal tidak termasuk
     * karena hanya dipakai untuk memindahkan poin dari aplikasi lama. Butir
     * berpemicu otomatis (terlambat, alpa, bolos) tidak termasuk karena
     * dicatat sistem dari presensi, bukan oleh petugas.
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
            ->whereNull('aturan_poin.pemicu_otomatis')
            ->orderBy('kategori_poin.urutan')
            ->orderBy('aturan_poin.urutan')
            ->with('kategori')
            ->get();
    }

    /**
     * Pilihan pelanggaran untuk satu pencatat: sama dengan pelanggaran(),
     * tetapi butir yang kategorinya rahasia hanya ikut kalau pencatat boleh
     * melihat rahasia (guru BK atau kepala sekolah, lewat PoinSiswa).
     * Pembina Kesiswaan dan akun lain tidak melihat butir rahasia.
     *
     * @return Collection<int, AturanPoin>
     */
    public function pelanggaranUntuk(User $pencatat): Collection
    {
        $pilihan = $this->pelanggaran();

        if ($this->poinSiswa->bolehMelihatRahasia($pencatat)) {
            return $pilihan;
        }

        return $pilihan->reject(fn (AturanPoin $aturan): bool => $aturan->kategori->rahasia)->values();
    }

    /**
     * Aturan prestasi yang aktif, urut menurut urutan aturan.
     *
     * @return Collection<int, AturanPoin>
     */
    public function prestasi(): Collection
    {
        return AturanPoin::query()
            ->select('aturan_poin.*')
            ->join('kategori_poin', 'kategori_poin.id', '=', 'aturan_poin.kategori_poin_id')
            ->where('kategori_poin.jenis', JenisPoin::Prestasi->value)
            ->whereNull('aturan_poin.dinonaktifkan_pada')
            ->orderBy('kategori_poin.urutan')
            ->orderBy('aturan_poin.urutan')
            ->with('kategori')
            ->get();
    }
}
