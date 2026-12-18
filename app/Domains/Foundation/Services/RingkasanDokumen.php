<?php

namespace App\Domains\Foundation\Services;

/**
 * Ringkasan sebuah dokumen resmi untuk kartu di halaman kepala sekolah:
 * kolom aman (label => nilai, dari JenisDokumen::kolomPublik, tanpa data
 * pribadi), sidik pratinjau yang dilihat (dikirim kembali saat menyetujui;
 * null bila dokumen tidak sedang menunggu atau isinya belum bisa disusun),
 * dan galat berupa alasan isinya belum bisa disetujui, bila ada.
 */
final readonly class RingkasanDokumen
{
    /**
     * @param  array<string, string>  $kolom
     */
    public function __construct(
        public array $kolom,
        public ?string $sidik,
        public ?string $galat,
    ) {}
}
