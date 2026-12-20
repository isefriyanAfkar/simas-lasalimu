<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Illuminate\Database\Eloquent\Builder;

/**
 * Satu-satunya pembaca daftar pinjaman yang belum kembali dan yang baru
 * dikembalikan, hanya membaca (P-18). Layar tidak pernah meng-query tabel
 * pinjaman sendiri untuk daftar ini.
 *
 * - Belum kembali: semua pinjaman berstatus Dipinjam dari semua tahun
 *   ajaran, sehingga pinjaman tahun ajaran lama tetap tampil sesudah tahun
 *   ajaran berganti. Rombel dibaca dari rombel_id yang tersimpan saat
 *   dipinjam, bukan dari penempatan siswa sekarang; pinjaman PTK tanpa
 *   rombel.
 * - Lewat jatuh tempo: jatuh_tempo lebih awal dari hari ini (WaktuSekolah).
 * - Dikembalikan hari ini: status Kembali dengan tanggal_kembali hari ini,
 *   untuk aksi batal kembali.
 */
class PinjamanTerbuka
{
    public function __construct(private WaktuSekolah $waktuSekolah) {}

    /**
     * @return Builder<Pinjaman>
     */
    public function queryBelumKembali(): Builder
    {
        return Pinjaman::query()
            ->with(['buku', 'siswa.user', 'ptk.user', 'rombel.tahunAjaran'])
            ->where('status', StatusPinjaman::Dipinjam->value)
            ->orderBy('jatuh_tempo')
            ->orderBy('id');
    }

    /**
     * @return Builder<Pinjaman>
     */
    public function queryDikembalikanHariIni(): Builder
    {
        return Pinjaman::query()
            ->with(['buku', 'siswa.user', 'ptk.user', 'rombel.tahunAjaran'])
            ->where('status', StatusPinjaman::Kembali->value)
            ->whereDate('tanggal_kembali', $this->waktuSekolah->hariIni())
            ->orderByDesc('id');
    }

    /**
     * @param  Builder<Pinjaman>  $query
     * @return Builder<Pinjaman>
     */
    public function hanyaLewatJatuhTempo(Builder $query): Builder
    {
        return $query->whereDate('jatuh_tempo', '<', $this->waktuSekolah->hariIni());
    }

    public function lewatJatuhTempo(Pinjaman $pinjaman): bool
    {
        return $pinjaman->status === StatusPinjaman::Dipinjam
            && $pinjaman->jatuh_tempo->toDateString() < $this->waktuSekolah->hariIni();
    }

    /**
     * Rombel (dari rombel_id tersimpan) yang punya pinjaman belum kembali,
     * diberi tahun ajarannya.
     *
     * @return array<int, string> id rombel => "nama (tahun ajaran)"
     */
    public function pilihanRombel(): array
    {
        $id = $this->queryBelumKembali()->reorder()->whereNotNull('rombel_id')->distinct()->pluck('rombel_id');

        return Rombel::query()
            ->with('tahunAjaran')
            ->whereIn('id', $id)
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (Rombel $rombel): array => [(int) $rombel->getKey() => "{$rombel->nama} ({$rombel->tahunAjaran->nama})"])
            ->all();
    }

    /**
     * Tahun ajaran (tersimpan di pinjaman) yang punya pinjaman belum kembali.
     *
     * @return array<int, string> id tahun ajaran => nama
     */
    public function pilihanTahunAjaran(): array
    {
        $id = $this->queryBelumKembali()->reorder()->distinct()->pluck('tahun_ajaran_id');

        return TahunAjaran::query()
            ->whereIn('id', $id)
            ->orderBy('tanggal_mulai')
            ->pluck('nama', 'id')
            ->mapWithKeys(fn (string $nama, mixed $kunci): array => [(int) $kunci => $nama])
            ->all();
    }
}
