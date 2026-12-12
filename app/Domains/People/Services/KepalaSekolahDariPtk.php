<?php

namespace App\Domains\People\Services;

use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;

/**
 * Calon kepala sekolah untuk Pengaturan Sekolah
 * (App\Domains\Foundation\Services\PengaturanSekolahService), diikat di
 * AppServiceProvider: pilihan dan guruAktif hanya guru (bukan tendik)
 * berstatus aktif; aktif untuk kepala sekolah tersimpan: PTK berstatus aktif,
 * jenis apa pun. Hanya membaca.
 */
class KepalaSekolahDariPtk implements CalonKepalaSekolah
{
    public function pilihan(): array
    {
        return Ptk::query()
            ->with('user')
            ->where('jenis_ptk', JenisPtk::Guru->value)
            ->where('status', StatusPtk::Aktif->value)
            ->get()
            ->sortBy(fn (Ptk $ptk): string => $ptk->user->name)
            ->mapWithKeys(fn (Ptk $ptk): array => [(int) $ptk->getKey() => $ptk->nama_lengkap])
            ->all();
    }

    public function aktif(int $ptkId): bool
    {
        return Ptk::query()->whereKey($ptkId)->where('status', StatusPtk::Aktif->value)->exists();
    }

    public function guruAktif(int $ptkId): bool
    {
        return Ptk::query()
            ->whereKey($ptkId)
            ->where('jenis_ptk', JenisPtk::Guru->value)
            ->where('status', StatusPtk::Aktif->value)
            ->exists();
    }

    public function namaLengkap(int $ptkId): ?string
    {
        return Ptk::query()->with('user')->find($ptkId)?->nama_lengkap;
    }
}
