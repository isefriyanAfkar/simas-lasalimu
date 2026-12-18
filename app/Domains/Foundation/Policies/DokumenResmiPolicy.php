<?php

namespace App\Domains\Foundation\Policies;

use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DaftarJenisDokumen;

/**
 * Hak atas dokumen resmi. Melihat isi dan PDF ditentukan jenisnya
 * (JenisDokumen::bolehMelihat), bukan peran Spatie. Menyusun, menyetujui,
 * menolak, dan mencabut dijaga DokumenResmiService, bukan policy ini.
 * Didaftarkan di AppServiceProvider.
 *
 * Gate bawaan Shield memberi super admin semua hak sebelum policy
 * dibaca, padahal sebuah jenis (misalnya surat tindak lanjut) sengaja
 * menutupnya bagi super admin. Karena itu DokumenPdfController memanggil
 * view() langsung, bukan lewat can() atau authorize().
 */
class DokumenResmiPolicy
{
    public function __construct(private DaftarJenisDokumen $daftarJenis) {}

    public function view(User $pengguna, DokumenResmi $dokumen): bool
    {
        if (! $this->daftarJenis->ada($dokumen->jenis)) {
            return false;
        }

        return $this->daftarJenis->ambil($dokumen->jenis)->bolehMelihat($pengguna, (int) $dokumen->sumber_id);
    }
}
