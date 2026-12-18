<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Models\DokumenResmi;

/**
 * Sidik pratinjau yang benar-benar dibuka kepala sekolah, disimpan di sesi
 * dengan kunci per dokumen. DokumenPdfController mencatatnya saat rute
 * dokumen.pdf menyajikan pratinjau kepada kepala sekolah yang berhak
 * menyetujui; DokumenResmiService::setujui hanya memakai sidik dari sini
 * (bukan dari halaman), sehingga yang disetujui selalu isi yang dilihat.
 */
class SidikDibuka
{
    public const string AWALAN_KUNCI = 'dokumen-resmi.sidik-dibuka.';

    public function catat(DokumenResmi $dokumen, string $sidik): void
    {
        session([$this->kunci($dokumen) => $sidik]);
    }

    public function ambil(DokumenResmi $dokumen): ?string
    {
        $sidik = session($this->kunci($dokumen));

        return is_string($sidik) && $sidik !== '' ? $sidik : null;
    }

    public function lupakan(DokumenResmi $dokumen): void
    {
        session()->forget($this->kunci($dokumen));
    }

    private function kunci(DokumenResmi $dokumen): string
    {
        return self::AWALAN_KUNCI.$dokumen->getKey();
    }
}
