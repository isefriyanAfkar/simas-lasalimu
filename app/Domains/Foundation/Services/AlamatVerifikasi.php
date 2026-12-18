<?php

namespace App\Domains\Foundation\Services;

/**
 * Alamat dasar yang dipakai QR verifikasi dokumen resmi. Dibaca dari
 * APP_URL (config app.url), bukan dari host permintaan, supaya QR yang
 * tercetak tidak bergantung pada alamat yang dipakai pembuka halaman.
 * masalah() menjelaskan alamat yang tidak layak untuk dipindai dari luar
 * (bukan https, kosong, atau localhost/127.0.0.1); dipakai Service untuk
 * menolak persetujuan di produksi dan Kesehatan Server untuk peringatan.
 */
class AlamatVerifikasi
{
    private const array HOST_LOKAL = ['localhost', '127.0.0.1', '::1'];

    /**
     * Alamat dasar tanpa garis miring di ujung, atau string kosong bila
     * APP_URL belum diisi.
     */
    public function dasar(): string
    {
        return rtrim(trim((string) config('app.url')), '/');
    }

    /**
     * Alamat lengkap halaman verifikasi untuk $kode, isi QR.
     */
    public function urlUntuk(string $kode): string
    {
        return $this->dasar().'/verifikasi/'.$kode;
    }

    /**
     * Alasan alamat dasar tidak layak untuk QR, atau null bila layak.
     */
    public function masalah(): ?string
    {
        $dasar = $this->dasar();
        $bagian = parse_url($dasar) ?: [];
        $host = strtolower(trim((string) ($bagian['host'] ?? ''), '[]'));

        if ($host === '') {
            return 'APP_URL kosong atau tidak memuat nama server, sehingga QR tidak bisa mengarah ke halaman verifikasi.';
        }

        if (strtolower((string) ($bagian['scheme'] ?? '')) !== 'https') {
            return "APP_URL ({$dasar}) tidak memakai https. QR verifikasi harus mengarah ke alamat https.";
        }

        if (in_array($host, self::HOST_LOKAL, true)) {
            return "APP_URL ({$dasar}) mengarah ke komputer lokal (localhost atau 127.0.0.1), sehingga QR tidak bisa dipindai dari perangkat lain.";
        }

        return null;
    }
}
