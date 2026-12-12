<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pilihan siswa untuk layar pencatatan poin. Hanya siswa aktif yang punya
 * rombel di tahun ajaran aktif (dibaca lewat RombelSiswa), karena
 * PoinService menolak siswa tanpa rombel di tahun ajaran aktif. Layar tidak
 * meng-query siswa sendiri untuk pilihan ini.
 */
class PilihanSiswaPoin
{
    public function __construct(private RombelSiswa $rombelSiswa) {}

    /**
     * Siswa yang cocok dengan nama atau NIS: paling banyak 20, urut nama.
     *
     * @return array<int, string> id siswa => "Nama (NIS 123) — X-1"
     */
    public function cari(string $cari): array
    {
        $pola = '%'.addcslashes(trim($cari), '%_\\').'%';

        return Siswa::query()
            ->with('user')
            ->whereIn('siswa.id', $this->rombelSiswa->penempatanSiswaAktifTahunAjaranAktif()->select('penempatan_rombel.siswa_id'))
            ->where(fn (Builder $query): Builder => $query->where('nis', 'like', $pola)->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', $pola)))
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'siswa.user_id'))
            ->orderBy('siswa.id')
            ->limit(20)
            ->get()
            ->mapWithKeys(fn (Siswa $siswa): array => [(int) $siswa->getKey() => $this->labelDari($siswa)])
            ->all();
    }

    /**
     * Label siswa yang sudah dipilih, atau null kalau bukan siswa yang
     * boleh dipilih.
     */
    public function label(int $siswaId): ?string
    {
        $siswa = Siswa::query()
            ->with('user')
            ->whereIn('siswa.id', $this->rombelSiswa->penempatanSiswaAktifTahunAjaranAktif()->select('penempatan_rombel.siswa_id'))
            ->find($siswaId);

        return $siswa === null ? null : $this->labelDari($siswa);
    }

    private function labelDari(Siswa $siswa): string
    {
        $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($siswa);

        return "{$siswa->user->name} (NIS {$siswa->nis})".($rombel === null ? '' : " — {$rombel->nama}");
    }
}
