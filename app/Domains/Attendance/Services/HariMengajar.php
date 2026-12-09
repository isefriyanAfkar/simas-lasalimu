<?php

namespace App\Domains\Attendance\Services;

/**
 * Pertemuan seorang guru pada satu tanggal (PertemuanGuru): nama hari libur
 * kalau tanggal itu libur, blok-bloknya urut jam, dan indeks blok "sekarang"
 * (null kalau tidak ada blok).
 */
final readonly class HariMengajar
{
    /**
     * @param  list<BlokPertemuan>  $blok
     */
    public function __construct(
        public string $tanggal,
        public ?string $libur,
        public array $blok,
        public ?int $sekarang,
    ) {}
}
