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
    public function __construct(private RombelSiswa $rombelSiswa, private PoinSiswa $poinSiswa) {}

    /**
     * Siswa yang cocok dengan nama atau NIS: paling banyak 20, urut nama.
     * Kalau $penonton diberikan, hanya siswa yang boleh dilihat penonton itu
     * (PoinSiswa::batasiSiswa): wali kelas hanya siswa rombelnya, penonton
     * tanpa hak tidak mendapat siapa pun.
     *
     * @return array<int, string> id siswa => "Nama (NIS 123) — X-1"
     */
    public function cari(string $cari, ?User $penonton = null): array
    {
        $pola = '%'.addcslashes(trim($cari), '%_\\').'%';

        return $this->siswaYangBisaDipilih($penonton)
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
     * boleh dipilih (oleh $penonton, kalau diberikan).
     */
    public function label(int $siswaId, ?User $penonton = null): ?string
    {
        $siswa = $this->siswaYangBisaDipilih($penonton)->find($siswaId);

        return $siswa === null ? null : $this->labelDari($siswa);
    }

    /**
     * @return Builder<Siswa>
     */
    private function siswaYangBisaDipilih(?User $penonton): Builder
    {
        $query = Siswa::query()
            ->with('user')
            ->whereIn('siswa.id', $this->rombelSiswa->penempatanSiswaAktifTahunAjaranAktif()->select('penempatan_rombel.siswa_id'));

        return $penonton === null ? $query : $this->poinSiswa->batasiSiswa($penonton, $query);
    }

    private function labelDari(Siswa $siswa): string
    {
        $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($siswa);

        return "{$siswa->user->name} (NIS {$siswa->nis})".($rombel === null ? '' : " — {$rombel->nama}");
    }
}
