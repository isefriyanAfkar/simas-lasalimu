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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penutup pinjaman (kembali, rusak, hilang), hanya oleh
 * Petugas Perpustakaan (P-1). Baris pinjaman tidak pernah dihapus (P-17).
 *
 * Aturan:
 * - P-13: kembali perorangan mengubah Dipinjam menjadi Kembali dengan
 *   kondisi Baik atau Rusak pada hari ini, untuk semua jenis pinjaman dan
 *   juga buku yang sudah dinonaktifkan;
 * - P-15: hilang mengubah Dipinjam menjadi Hilang dan menyalin
 *   buku.revisi_total saat itu ke revisi_total_saat_hilang (dasar rumus
 *   stok P-23); Hilang final;
 * - P-16: batal kembali mengubah Kembali menjadi Dipinjam lagi hanya pada
 *   hari yang sama dengan tanggal_kembali, tercatat di log; Hilang tidak
 *   bisa dibatalkan; ditolak bila pinjaman itu sudah punya tagihan denda
 *   berstatus apa pun (agar tidak ada tagihan yatim);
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
        private DendaService $denda,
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
     * Kembali perorangan (P-13): Dipinjam menjadi Kembali dengan kondisi Baik
     * atau Rusak pada hari ini. Berlaku untuk semua jenis pinjaman, juga
     * buku yang sudah dinonaktifkan.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function kembalikan(User $pelaku, Pinjaman $pinjaman, KondisiKembali $kondisi = KondisiKembali::Baik): Pinjaman
    {
        $this->pastikanPetugas($pelaku);

        return $this->denganPinjamanTerkunci($pinjaman, function (Pinjaman $terkunci, Buku $buku) use ($pelaku, $kondisi): void {
            $this->pastikanStatus($terkunci, StatusPinjaman::Dipinjam, 'Pinjaman ini sudah tidak berstatus dipinjam.');

            $hari = $this->waktuSekolah->hariIni();
            $terkunci->update([
                'status' => StatusPinjaman::Kembali,
                'tanggal_kembali' => $hari,
                'kondisi_kembali' => $kondisi,
                'ditutup_oleh' => $pelaku->getKey(),
            ]);

            $this->catat(AksiPerpustakaan::PinjamanDikembalikan, $pelaku, $terkunci, [
                'buku_id' => $buku->getKey(),
                'tanggal_kembali' => $hari,
                'kondisi_kembali' => $kondisi->value,
            ]);

            $this->denda->tagihSaatKembali($pelaku, $terkunci);
        });
    }

    /**
     * Hilang (P-15): Dipinjam menjadi Hilang pada saat ini dengan salinan
     * revisi_total buku yang sedang berlaku (dasar rumus stok P-23). Final:
     * tidak bisa dikembalikan atau dibatalkan di putaran ini.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function nyatakanHilang(User $pelaku, Pinjaman $pinjaman): Pinjaman
    {
        $this->pastikanPetugas($pelaku);

        return $this->denganPinjamanTerkunci($pinjaman, function (Pinjaman $terkunci, Buku $buku) use ($pelaku): void {
            $this->pastikanStatus($terkunci, StatusPinjaman::Dipinjam, 'Hanya pinjaman yang masih dipinjam yang bisa dinyatakan hilang.');

            $sekarang = $this->waktuSekolah->sekarang();
            $terkunci->update([
                'status' => StatusPinjaman::Hilang,
                'dinyatakan_hilang_pada' => $sekarang,
                'revisi_total_saat_hilang' => $buku->revisi_total,
                'ditutup_oleh' => $pelaku->getKey(),
            ]);

            $this->catat(AksiPerpustakaan::PinjamanHilang, $pelaku, $terkunci, [
                'buku_id' => $buku->getKey(),
                'dinyatakan_hilang_pada' => $sekarang->toDateTimeString(),
                'revisi_total_saat_hilang' => $buku->revisi_total,
            ]);

            $this->denda->tagihSaatHilang($pelaku, $terkunci);
        });
    }

    /**
     * Batal kembali (P-16): Kembali menjadi Dipinjam lagi, hanya pada hari
     * yang sama dengan tanggal_kembali (untuk salah klik), dan dicatat di
     * log. Hilang tidak bisa dibatalkan.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function batalkanPengembalian(User $pelaku, Pinjaman $pinjaman): Pinjaman
    {
        $this->pastikanPetugas($pelaku);

        return $this->denganPinjamanTerkunci($pinjaman, function (Pinjaman $terkunci, Buku $buku) use ($pelaku): void {
            $this->pastikanStatus($terkunci, StatusPinjaman::Kembali, 'Hanya pinjaman yang sudah dikembalikan yang bisa dibatalkan pengembaliannya.');

            $hari = $this->waktuSekolah->hariIni();
            $tanggalKembali = $terkunci->tanggal_kembali?->toDateString();

            if ($tanggalKembali !== $hari) {
                throw ValidationException::withMessages(['pinjaman' => 'Pengembalian hanya bisa dibatalkan pada hari yang sama dengan pengembaliannya.']);
            }

            if ($this->denda->punyaTagihan($terkunci)) {
                throw ValidationException::withMessages(['pinjaman' => 'Pengembalian ini sudah punya tagihan denda dan tidak bisa dibatalkan.']);
            }

            $this->pastikanTidakMemegangJudulYangSama($terkunci, $buku);

            $kondisi = $terkunci->kondisi_kembali;
            $terkunci->update([
                'status' => StatusPinjaman::Dipinjam,
                'tanggal_kembali' => null,
                'kondisi_kembali' => null,
                'ditutup_oleh' => null,
            ]);

            $this->catat(AksiPerpustakaan::PengembalianDibatalkan, $pelaku, $terkunci, [
                'buku_id' => $buku->getKey(),
                'tanggal_kembali_dibatalkan' => $tanggalKembali,
                'kondisi_kembali_dibatalkan' => $kondisi?->value,
            ]);
        });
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
     * Menjalankan $kerja pada pinjaman yang dikunci dalam urutan kunci
     * buku, kelompok (bila ada), lalu pinjaman.
     *
     * @param  callable(Pinjaman, Buku): void  $kerja
     */
    private function denganPinjamanTerkunci(Pinjaman $pinjaman, callable $kerja): Pinjaman
    {
        DB::transaction(function () use ($pinjaman, $kerja): void {
            $dibaca = Pinjaman::query()->findOrFail($pinjaman->getKey());
            $buku = Buku::query()->lockForUpdate()->findOrFail($dibaca->buku_id);

            if ($dibaca->kelompok_pinjaman_id !== null) {
                KelompokPinjaman::query()->lockForUpdate()->findOrFail($dibaca->kelompok_pinjaman_id);
            }

            $terkunci = Pinjaman::query()->lockForUpdate()->findOrFail($pinjaman->getKey());
            $kerja($terkunci, $buku);
        }, self::ATTEMPTS);

        return $pinjaman->refresh();
    }

    /**
     * Satu judul satu pinjaman aktif per peminjam (P-6): membuka kembali
     * pinjaman ditolak bila peminjam yang sama sudah memegang pinjaman lain
     * berstatus Dipinjam untuk buku itu (perorangan maupun massal). Dipanggil
     * di bawah kunci buku, yang juga dipegang setiap pencatatan pinjaman
     * baru, sehingga keduanya tidak bisa berpapasan.
     *
     * @throws ValidationException
     */
    private function pastikanTidakMemegangJudulYangSama(Pinjaman $pinjaman, Buku $buku): void
    {
        $memegang = Pinjaman::query()
            ->where('buku_id', $buku->getKey())
            ->where('status', StatusPinjaman::Dipinjam->value)
            ->whereKeyNot($pinjaman->getKey())
            ->when(
                $pinjaman->siswa_id !== null,
                fn (Builder $query): Builder => $query->where('siswa_id', $pinjaman->siswa_id),
                fn (Builder $query): Builder => $query->where('ptk_id', $pinjaman->ptk_id),
            )
            ->exists();

        if (! $memegang) {
            return;
        }

        $nama = $pinjaman->siswa_id !== null
            ? (string) $pinjaman->loadMissing('siswa.user')->siswa?->user->name
            : (string) $pinjaman->loadMissing('ptk.user')->ptk?->nama_lengkap;

        throw ValidationException::withMessages(['pinjaman' => "{$nama} masih memegang pinjaman \"{$buku->judul}\" yang belum dikembalikan; pengembalian ini tidak bisa dibatalkan. Kembalikan pinjaman yang baru lebih dulu bila perlu."]);
    }

    /**
     * @throws ValidationException
     */
    private function pastikanStatus(Pinjaman $pinjaman, StatusPinjaman $diharapkan, string $pesan): void
    {
        if ($pinjaman->status !== $diharapkan) {
            throw ValidationException::withMessages(['pinjaman' => $pesan]);
        }
    }

    /**
     * @param  array<string, mixed>  $atribut
     */
    private function catat(AksiPerpustakaan $aksi, User $pelaku, Pinjaman $pinjaman, array $atribut): void
    {
        activity(self::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($pinjaman)
            ->event($aksi->value)
            ->withChanges(['attributes' => $atribut])
            ->log($aksi->label());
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
