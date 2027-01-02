<?php

namespace App\Domains\HalamanDepan\Services;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Models\Buku;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Empat angka halaman depan, disimpan di cache selama MASA_SIMPAN_DETIK
 * supaya kunjungan tidak menghitung ulang:
 *
 * - Siswa: siswa berstatus aktif.
 * - Guru: PTK berjenis guru dan berstatus aktif.
 * - Rombel: rombel tahun ajaran aktif.
 * - Buku perpustakaan: jumlah eksemplar (jumlah_total) buku yang aktif.
 *
 * Angka nol tidak dikembalikan. Bila penghitungan atau cache gagal, hasilnya
 * kosong, galatnya dilaporkan, dan kegagalan itu tidak disimpan.
 */
class StatistikSekolah
{
    public const string KUNCI_CACHE = 'halaman-depan:statistik';

    public const int MASA_SIMPAN_DETIK = 3600;

    public function __construct(private RombelSiswa $rombelSiswa) {}

    /**
     * @return array<string, int> label => angka, hanya yang di atas nol
     */
    public function angka(): array
    {
        try {
            $angka = Cache::remember(self::KUNCI_CACHE, self::MASA_SIMPAN_DETIK, fn (): array => $this->hitung());
        } catch (Throwable $galat) {
            report($galat);

            return [];
        }

        return array_filter($angka, fn (int $jumlah): bool => $jumlah > 0);
    }

    /**
     * @return array<string, int>
     */
    private function hitung(): array
    {
        return [
            'Siswa' => Siswa::query()->where('status', StatusSiswa::Aktif)->count(),
            'Guru' => Ptk::query()->where('jenis_ptk', JenisPtk::Guru)->where('status', StatusPtk::Aktif)->count(),
            'Rombel' => count($this->rombelSiswa->opsiRombelTahunAjaranAktif()),
            'Buku perpustakaan' => (int) Buku::query()->where('aktif', true)->sum('jumlah_total'),
        ];
    }
}
