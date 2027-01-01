<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Models\PermohonanPresensi;
use finfo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Berkas bukti permohonan (opsional). Tidak menulis tabel apa pun: path
 * disimpan oleh PermohonanPresensiService.
 *
 * Disk DISK (privat), folder FOLDER/{tahun 4 digit}/{nama acak dari layar},
 * isi JPG, PNG, atau PDF (dibaca dari isi berkas, bukan ekstensi), paling
 * besar MAKS_KB. Layar mengunggah ke folder itu; path dari form baru
 * dipercaya sesudah periksa(), karena isian Livewire bisa dimanipulasi. Path
 * tidak pernah menjadi URL: berkas hanya disajikan rute permohonan.bukti.
 */
class BuktiPermohonan
{
    public const string FOLDER = 'bukti-permohonan';

    public const string DISK = 'local';

    public const int MAKS_KB = 5120;

    /** @var list<string> */
    public const array MIME = ['application/pdf', 'image/jpeg', 'image/png'];

    public const string PESAN = 'Bukti tidak valid. Unggah JPG, PNG, atau PDF paling besar 5 MB. Foto HEIC dari iPhone tidak diterima: ubah Pengaturan > Kamera > Format ke "Paling Kompatibel", atau kirim tangkapan layarnya.';

    public function folderUntukTahun(int $tahun): string
    {
        return self::FOLDER.'/'.sprintf('%04d', $tahun);
    }

    /**
     * Path dari form yang boleh disimpan: berkasnya sah (lihat mime) dan
     * belum menjadi bukti permohonan lain. Null bila tidak ada bukti.
     *
     * @throws ValidationException
     */
    public function periksa(mixed $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (! is_string($path) || $this->mime($path) === null || $this->sudahDipakai($path)) {
            throw ValidationException::withMessages(['bukti' => self::PESAN]);
        }

        return $path;
    }

    /**
     * Tipe MIME dari isi berkas, hanya bila path ada di folder ini, berkasnya
     * ada, tidak lebih besar dari MAKS_KB, dan jenisnya termasuk MIME. Selain
     * itu null: tidak disimpan dan tidak disajikan.
     */
    public function mime(?string $path): ?string
    {
        if ($path === null || ! $this->diFolderSendiri($path)) {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        // Ukuran diperiksa sebelum isinya dibaca ke memori.
        if (! $disk->exists($path) || $disk->size($path) > self::MAKS_KB * 1024) {
            return null;
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer((string) $disk->get($path));

        return in_array($mime, self::MIME, true) ? $mime : null;
    }

    /**
     * Membuang unggahan layar yang tidak jadi dipakai (misalnya permohonannya
     * ditolak sesudah berkasnya tersimpan): hanya bila path ada di folder ini
     * dan bukan bukti permohonan mana pun.
     */
    public function buangTakTerpakai(?string $path): void
    {
        if ($path === null || ! $this->diFolderSendiri($path) || $this->sudahDipakai($path)) {
            return;
        }

        Storage::disk(self::DISK)->delete($path);
    }

    private function sudahDipakai(string $path): bool
    {
        return PermohonanPresensi::query()->where('bukti_path', $path)->exists();
    }

    /**
     * Path berbentuk FOLDER/{4 digit}/{nama berkas} tanpa garis miring
     * ekstra, titik ganda, atau garis miring terbalik.
     */
    private function diFolderSendiri(string $path): bool
    {
        return preg_match('#^'.preg_quote(self::FOLDER, '#').'/\d{4}/[^/\\\\]+$#', $path) === 1
            && ! str_contains($path, '..');
    }
}
