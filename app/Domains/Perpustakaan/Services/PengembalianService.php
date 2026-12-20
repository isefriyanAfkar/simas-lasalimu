<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penutup pinjaman (kembali, rusak, hilang), hanya oleh
 * Petugas Perpustakaan (P-1). Baris pinjaman tidak pernah dihapus (P-17).
 *
 * Aturan:
 * - P-14: kembali massal mengubah semua pinjaman Dipinjam dalam satu
 *   kelompok menjadi Kembali dengan kondisi Baik pada hari ini, kecuali
 *   siswa yang ditandai pengecualian (tetap Dipinjam). Pinjaman yang sudah
 *   Kembali atau Hilang tidak disentuh. Kelompok dibaca dari penanda
 *   kelompok_pinjaman_id, bukan dari rombel siswa sekarang, sehingga siswa
 *   yang sudah pindah rombel tetap ikut. Ditolak bila pengecualian bukan
 *   anggota kelompok, atau tidak ada pinjaman yang bisa dikembalikan.
 * Urutan kunci: buku, kelompok, pinjaman (attempts 3); aksi dicatat di log
 * "perpustakaan" dalam transaksi yang sama.
 */
class PengembalianService
{
    public const string LOG_NAME = 'perpustakaan';

    private const int ATTEMPTS = 3;

    public function __construct(
        private PetugasPerpustakaan $petugas,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * @param  list<int>  $pengecualianSiswaId
     * @return int jumlah pinjaman yang dikembalikan
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function kembalikanKelompok(User $pelaku, KelompokPinjaman $kelompok, array $pengecualianSiswaId = []): int
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $kelompok, $pengecualianSiswaId): int {
            $bukuId = (int) KelompokPinjaman::query()->findOrFail($kelompok->getKey())->buku_id;
            Buku::query()->lockForUpdate()->findOrFail($bukuId);
            $terkunci = KelompokPinjaman::query()->lockForUpdate()->findOrFail($kelompok->getKey());
            $baris = Pinjaman::query()->where('kelompok_pinjaman_id', $terkunci->getKey())->lockForUpdate()->get();

            $pengecualian = array_values(array_unique(array_map('intval', $pengecualianSiswaId)));
            $anggota = $baris->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->all();

            if (array_diff($pengecualian, $anggota) !== []) {
                throw ValidationException::withMessages(['pengecualian' => 'Ada siswa pengecualian yang bukan anggota kelompok pinjaman ini.']);
            }

            $terbuka = $baris->filter(fn (Pinjaman $pinjaman): bool => $pinjaman->status === StatusPinjaman::Dipinjam);

            if ($terbuka->isEmpty()) {
                throw ValidationException::withMessages(['kelompok' => 'Semua pinjaman kelompok ini sudah selesai (kembali atau hilang).']);
            }

            $dikembalikan = $terbuka->reject(fn (Pinjaman $pinjaman): bool => in_array((int) $pinjaman->siswa_id, $pengecualian, true));

            if ($dikembalikan->isEmpty()) {
                throw ValidationException::withMessages(['kelompok' => 'Semua siswa yang masih meminjam ditandai pengecualian; tidak ada yang dikembalikan.']);
            }

            $hari = $this->waktuSekolah->hariIni();

            foreach ($dikembalikan as $pinjaman) {
                $pinjaman->update([
                    'status' => StatusPinjaman::Kembali,
                    'tanggal_kembali' => $hari,
                    'kondisi_kembali' => KondisiKembali::Baik,
                    'ditutup_oleh' => $pelaku->getKey(),
                ]);
            }

            activity(self::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiPerpustakaan::PinjamanMassalDikembalikan->value)
                ->withChanges(['attributes' => [
                    'buku_id' => $bukuId,
                    'jumlah_dikembalikan' => $dikembalikan->count(),
                    'jumlah_pengecualian' => $terbuka->count() - $dikembalikan->count(),
                    'tanggal_kembali' => $hari,
                ]])
                ->log(AksiPerpustakaan::PinjamanMassalDikembalikan->label());

            return $dikembalikan->count();
        }, self::ATTEMPTS);
    }

    /**
     * Siswa yang masih memegang buku dalam kelompok (pilihan pengecualian
     * dan tampilan), urut nama.
     *
     * @return array<int, string> id siswa => nama
     */
    public function siswaMasihMeminjam(KelompokPinjaman $kelompok): array
    {
        return Pinjaman::query()
            ->with('siswa.user')
            ->where('kelompok_pinjaman_id', $kelompok->getKey())
            ->where('status', StatusPinjaman::Dipinjam->value)
            ->get()
            ->sortBy(fn (Pinjaman $pinjaman): string => (string) $pinjaman->siswa?->user->name)
            ->mapWithKeys(fn (Pinjaman $pinjaman): array => [(int) $pinjaman->siswa_id => (string) $pinjaman->siswa?->user->name])
            ->all();
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Perpustakaan yang boleh mengembalikan pinjaman.');
        }
    }
}
