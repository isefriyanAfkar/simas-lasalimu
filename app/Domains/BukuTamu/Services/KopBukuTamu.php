<?php

namespace App\Domains\BukuTamu\Services;

use App\Domains\Foundation\Settings\PengaturanSekolah;
use Illuminate\Support\Facades\Storage;

/**
 * Bahan kop sekolah untuk cetakan buku tamu (rekap dan poster), dibentuk
 * sesuai partial cetak/bagian/kop-surat. Logo dibaca dari disk public
 * sebagai data URI, atau null bila tidak ada atau bukan gambar.
 */
class KopBukuTamu
{
    /**
     * @return array{baris: list<string>, nama_sekolah: string, keterangan: string, logo_kiri: ?string, logo_kanan: ?string}
     */
    public function kop(): array
    {
        $pengaturan = app(PengaturanSekolah::class);
        $npsn = trim((string) $pengaturan->npsn);

        return [
            'baris' => array_values($pengaturan->kop_instansi),
            'nama_sekolah' => (string) $pengaturan->nama_sekolah,
            'keterangan' => implode(' · ', array_filter([trim((string) $pengaturan->alamat), $npsn === '' ? '' : "NPSN {$npsn}"], fn (string $bagian): bool => $bagian !== '')),
            'logo_kiri' => $this->dataUriLogo($pengaturan->logo_instansi),
            'logo_kanan' => $this->dataUriLogo($pengaturan->logo),
        ];
    }

    private function dataUriLogo(?string $path): ?string
    {
        if ($path === null || $path === '' || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        $berkas = Storage::disk('public')->path($path);
        $mime = mime_content_type($berkas);

        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return null;
        }

        return "data:{$mime};base64,".base64_encode((string) file_get_contents($berkas));
    }
}
