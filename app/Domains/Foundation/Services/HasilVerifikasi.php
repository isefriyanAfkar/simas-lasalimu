<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\StatusVerifikasi;
use App\Domains\Foundation\Models\DokumenResmi;

/**
 * Jawaban DokumenResmiService::verifikasi untuk halaman publik: status,
 * keterangan untuk status Dicabut dan Tidak ditemukan, dan kolom aman
 * (label => nilai, dari JenisDokumen::kolomPublik, tanpa data pribadi).
 * Alasan pencabutan tidak pernah dibawa karena bisa memuat data pribadi.
 * dokumen dibawa hanya agar pemanggil bisa memeriksa hak tombol "Buka
 * dokumen"; tidak untuk ditampilkan.
 */
final readonly class HasilVerifikasi
{
    /**
     * @param  array<string, string>  $kolom
     */
    public function __construct(
        public StatusVerifikasi $status,
        public ?string $keterangan,
        public array $kolom,
        public ?DokumenResmi $dokumen,
    ) {}
}
