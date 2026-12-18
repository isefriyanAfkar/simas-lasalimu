<?php

namespace App\Domains\Foundation\Services;

/**
 * Pratinjau isi dokumen resmi saat ini, belum dibekukan: bentuk salinan
 * (versi_salinan, jenis, isi, penanda_tangan) tanpa disetujui_pada, beserta
 * sidiknya. Kepala sekolah membuka pratinjau lalu menyetujui dengan sidik
 * yang dilihatnya; isi yang berubah di antaranya membuat sidik berbeda.
 */
final readonly class PratinjauDokumen
{
    /**
     * @param  array<string, mixed>  $salinan
     */
    public function __construct(
        public array $salinan,
        public string $sidik,
    ) {}
}
