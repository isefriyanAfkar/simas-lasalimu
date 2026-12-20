<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Perpustakaan\Enums\JenisBuku;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Rekap bulanan Perpustakaan untuk kepala sekolah dan dinas, hanya
 * membaca dan hanya angka (tanpa nama siswa). Layar tidak pernah
 * meng-query tabel perpustakaan sendiri untuk rekap. Yang boleh membaca:
 * PetugasPerpustakaan::bolehMelihatRekap (petugas, kepala sekolah,
 * operator, super admin).
 *
 * Bulan memakai tanggal inklusif awal sampai akhir bulan: tanggal 1 dan
 * tanggal terakhir masuk, tanggal 1 bulan berikutnya tidak. Bulan sesudah
 * bulan berjalan ditolak. "Hari ini" dari WaktuSekolah. Tanggal acuan
 * untuk keadaan akhir bulan adalah akhir bulan, atau hari ini untuk bulan
 * berjalan.
 *
 * Definisi setiap angka (tanggal acuan):
 * - Koleksi: judul aktif, eksemplar (jumlah_total), dan tersedia
 *   (StokBuku) per jenis buku, KEADAAN SAAT INI, bukan akhir bulan. Rumus
 *   tersedia memakai jumlah_total terkini dan riwayat hitungan fisik
 *   tidak disimpan, jadi stok akhir bulan lampau tidak bisa disusun ulang;
 *   labelnya jujur menyebut itu. Hilang bulan itu: eksemplar berstatus
 *   Hilang yang dinyatakan hilang (dinyatakan_hilang_pada) pada bulan itu.
 * - Sirkulasi: pinjaman menurut tanggal_pinjam di bulan itu. Satu baris
 *   pinjaman = satu eksemplar, masing-masing masuk tepat satu golongan
 *   (perorangan, massal, atau PTK); massal juga dihitung jumlah
 *   kelompoknya (kelompok_pinjaman menurut tanggal_pinjam). Eksemplar
 *   kembali: status Kembali dengan tanggal_kembali di bulan itu, apa pun
 *   tanggal pinjamnya. Peminjam berbeda: siswa (perorangan dan massal
 *   digabung, tiap siswa sekali) dan PTK, dari pinjaman bulan itu. Judul
 *   terbanyak: lima judul dengan eksemplar pinjaman bulan itu terbanyak
 *   (massal dihitung per eksemplar), urut jumlah lalu judul.
 * - Belum kembali pada tanggal acuan: pinjaman dengan tanggal_pinjam
 *   paling lambat tanggal acuan yang pada tanggal itu belum selesai
 *   (masih Dipinjam, atau tanggal_kembali / dinyatakan_hilang_pada
 *   sesudah tanggal acuan). Lewat jatuh tempo: jatuh_tempo lebih awal
 *   dari tanggal acuan (sama seperti PinjamanTerbuka). Catatan: batal
 *   kembali menghapus tanggal_kembali, jadi pinjaman yang pernah dibatalkan
 *   dihitung menurut keadaan terakhirnya.
 * - Denda: ditagih menurut tanggal dibuat (created_at) di bulan itu,
 *   per jenis dan total. Lunas dan dibebaskan menurut diselesaikan_pada
 *   di bulan itu, sehingga denda yang dibuat Januari dan dilunasi Februari
 *   tercatat ditagih di Januari dan lunas di Februari, masing-masing
 *   sekali. Belum dibayar pada tanggal acuan: dibuat paling lambat tanggal
 *   acuan dan belum diselesaikan pada tanggal itu (masih BelumDibayar,
 *   atau diselesaikan_pada sesudah tanggal acuan).
 */
class RekapPerpustakaan
{
    public const string LABEL_TERSEDIA_HARI_INI = 'Tersedia hari ini';

    public const string LABEL_TERSEDIA_SAAT_INI = 'Tersedia saat ini (bukan akhir bulan; riwayat stok tidak disimpan)';

    private const int JUMLAH_JUDUL_TERBANYAK = 5;

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private PetugasPerpustakaan $petugas,
        private StokBuku $stokBuku,
    ) {}

    /**
     * @return array{
     *     bulan: string,
     *     awal: string,
     *     akhir: string,
     *     tanggal_acuan: string,
     *     bulan_berjalan: bool,
     *     koleksi: array{label_tersedia: string, per_jenis: list<array{jenis: string, label: string, judul: int, eksemplar: int, tersedia: int}>, total_judul: int, total_eksemplar: int, total_tersedia: int, hilang_bulan_ini: int},
     *     sirkulasi: array{perorangan: int, massal_kelompok: int, massal_eksemplar: int, ptk: int, total_eksemplar: int, kembali: int, peminjam_siswa: int, peminjam_ptk: int, judul_terbanyak: list<array{judul: string, jumlah: int}>},
     *     belum_kembali: array{jumlah: int, lewat_jatuh_tempo: int},
     *     denda: array{ditagih_per_jenis: array<string, array{jumlah: int, nominal: int}>, ditagih: array{jumlah: int, nominal: int}, lunas: array{jumlah: int, nominal: int}, dibebaskan: array{jumlah: int, nominal: int}, belum_dibayar: array{jumlah: int, nominal: int}}
     * }
     *
     * @throws AuthorizationException bila pembaca tidak boleh melihat rekap
     * @throws InvalidArgumentException bila bulan tidak sah atau sesudah bulan berjalan
     */
    public function bulan(User $pelaku, int $tahun, int $bulan): array
    {
        if (! $this->petugas->bolehMelihatRekap($pelaku)) {
            throw new AuthorizationException('Anda tidak berhak melihat rekap perpustakaan.');
        }

        $hariIni = $this->waktuSekolah->sekarang()->startOfDay();

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000) {
            throw new InvalidArgumentException('Bulan rekap tidak sah.');
        }

        $awal = CarbonImmutable::create($tahun, $bulan, 1, 0, 0, 0, (string) config('app.timezone'));

        if ($awal->greaterThan($hariIni->startOfMonth())) {
            throw new InvalidArgumentException('Rekap hanya tersedia sampai bulan berjalan.');
        }

        $akhir = $awal->endOfMonth()->startOfDay();
        $bulanBerjalan = $awal->equalTo($hariIni->startOfMonth());
        $acuan = $bulanBerjalan ? $hariIni : $akhir;

        return [
            'bulan' => $awal->format('Y-m'),
            'awal' => $awal->toDateString(),
            'akhir' => $akhir->toDateString(),
            'tanggal_acuan' => $acuan->toDateString(),
            'bulan_berjalan' => $bulanBerjalan,
            'koleksi' => $this->koleksi($awal->toDateString(), $akhir->toDateString(), $bulanBerjalan),
            'sirkulasi' => $this->sirkulasi($awal->toDateString(), $akhir->toDateString()),
            'belum_kembali' => $this->belumKembali($acuan->toDateString()),
            'denda' => $this->denda($awal->toDateString(), $akhir->toDateString(), $acuan->toDateString()),
        ];
    }

    /**
     * @return array{label_tersedia: string, per_jenis: list<array{jenis: string, label: string, judul: int, eksemplar: int, tersedia: int}>, total_judul: int, total_eksemplar: int, total_tersedia: int, hilang_bulan_ini: int}
     */
    private function koleksi(string $awal, string $akhir, bool $bulanBerjalan): array
    {
        $bukuAktif = $this->stokBuku->denganHitungan(Buku::query()->where('aktif', true))->get();

        $perJenis = [];
        foreach (JenisBuku::cases() as $jenis) {
            $golongan = $bukuAktif->filter(fn (Buku $buku): bool => $buku->jenis === $jenis);
            $perJenis[] = [
                'jenis' => $jenis->value,
                'label' => $jenis->label(),
                'judul' => $golongan->count(),
                'eksemplar' => (int) $golongan->sum('jumlah_total'),
                'tersedia' => (int) $golongan->sum(fn (Buku $buku): int => $this->stokBuku->tersediaDari($buku)),
            ];
        }

        $hilang = Pinjaman::query()
            ->where('status', StatusPinjaman::Hilang->value)
            ->whereDate('dinyatakan_hilang_pada', '>=', $awal)
            ->whereDate('dinyatakan_hilang_pada', '<=', $akhir)
            ->count();

        return [
            'label_tersedia' => $bulanBerjalan ? self::LABEL_TERSEDIA_HARI_INI : self::LABEL_TERSEDIA_SAAT_INI,
            'per_jenis' => $perJenis,
            'total_judul' => array_sum(array_column($perJenis, 'judul')),
            'total_eksemplar' => array_sum(array_column($perJenis, 'eksemplar')),
            'total_tersedia' => array_sum(array_column($perJenis, 'tersedia')),
            'hilang_bulan_ini' => $hilang,
        ];
    }

    /**
     * @return array{perorangan: int, massal_kelompok: int, massal_eksemplar: int, ptk: int, total_eksemplar: int, kembali: int, peminjam_siswa: int, peminjam_ptk: int, judul_terbanyak: list<array{judul: string, jumlah: int}>}
     */
    private function sirkulasi(string $awal, string $akhir): array
    {
        $dipinjamBulanIni = fn (): Builder => Pinjaman::query()
            ->whereDate('tanggal_pinjam', '>=', $awal)
            ->whereDate('tanggal_pinjam', '<=', $akhir);

        $perorangan = $dipinjamBulanIni()->where('jenis', JenisPinjaman::SiswaPerorangan->value)->count();
        $massal = $dipinjamBulanIni()->where('jenis', JenisPinjaman::SiswaMassal->value)->count();
        $ptk = $dipinjamBulanIni()->where('jenis', JenisPinjaman::Ptk->value)->count();

        $kelompok = KelompokPinjaman::query()
            ->whereDate('tanggal_pinjam', '>=', $awal)
            ->whereDate('tanggal_pinjam', '<=', $akhir)
            ->count();

        $kembali = Pinjaman::query()
            ->where('status', StatusPinjaman::Kembali->value)
            ->whereDate('tanggal_kembali', '>=', $awal)
            ->whereDate('tanggal_kembali', '<=', $akhir)
            ->count();

        $terbanyak = $dipinjamBulanIni()
            ->join('buku', 'buku.id', '=', 'pinjaman.buku_id')
            ->groupBy('buku.id', 'buku.judul')
            ->orderByRaw('count(*) desc')
            ->orderBy('buku.judul')
            ->limit(self::JUMLAH_JUDUL_TERBANYAK)
            ->selectRaw('buku.judul as judul, count(*) as jumlah')
            ->toBase()
            ->get()
            ->map(fn (object $baris): array => ['judul' => (string) $baris->judul, 'jumlah' => (int) $baris->jumlah])
            ->values()
            ->all();

        return [
            'perorangan' => $perorangan,
            'massal_kelompok' => $kelompok,
            'massal_eksemplar' => $massal,
            'ptk' => $ptk,
            'total_eksemplar' => $perorangan + $massal + $ptk,
            'kembali' => $kembali,
            'peminjam_siswa' => $dipinjamBulanIni()->whereNotNull('siswa_id')->distinct()->count('siswa_id'),
            'peminjam_ptk' => $dipinjamBulanIni()->whereNotNull('ptk_id')->distinct()->count('ptk_id'),
            'judul_terbanyak' => $terbanyak,
        ];
    }

    /**
     * @return array{jumlah: int, lewat_jatuh_tempo: int}
     */
    private function belumKembali(string $acuan): array
    {
        $belum = fn (): Builder => Pinjaman::query()
            ->whereDate('tanggal_pinjam', '<=', $acuan)
            ->where(fn (Builder $status): Builder => $status
                ->where('status', StatusPinjaman::Dipinjam->value)
                ->orWhere(fn (Builder $kembali): Builder => $kembali
                    ->where('status', StatusPinjaman::Kembali->value)
                    ->whereDate('tanggal_kembali', '>', $acuan))
                ->orWhere(fn (Builder $hilang): Builder => $hilang
                    ->where('status', StatusPinjaman::Hilang->value)
                    ->whereDate('dinyatakan_hilang_pada', '>', $acuan)));

        return [
            'jumlah' => $belum()->count(),
            'lewat_jatuh_tempo' => $belum()->whereDate('jatuh_tempo', '<', $acuan)->count(),
        ];
    }

    /**
     * @return array{ditagih_per_jenis: array<string, array{jumlah: int, nominal: int}>, ditagih: array{jumlah: int, nominal: int}, lunas: array{jumlah: int, nominal: int}, dibebaskan: array{jumlah: int, nominal: int}, belum_dibayar: array{jumlah: int, nominal: int}}
     */
    private function denda(string $awal, string $akhir, string $acuan): array
    {
        $perJenis = [];
        foreach (JenisDenda::cases() as $jenis) {
            $perJenis[$jenis->value] = $this->jumlahDanNominal(
                DendaPerpustakaan::query()
                    ->where('jenis', $jenis->value)
                    ->whereDate('created_at', '>=', $awal)
                    ->whereDate('created_at', '<=', $akhir),
            );
        }

        $selesaiBulanIni = fn (StatusDenda $status): Builder => DendaPerpustakaan::query()
            ->where('status', $status->value)
            ->whereDate('diselesaikan_pada', '>=', $awal)
            ->whereDate('diselesaikan_pada', '<=', $akhir);

        return [
            'ditagih_per_jenis' => $perJenis,
            'ditagih' => [
                'jumlah' => array_sum(array_column($perJenis, 'jumlah')),
                'nominal' => array_sum(array_column($perJenis, 'nominal')),
            ],
            'lunas' => $this->jumlahDanNominal($selesaiBulanIni(StatusDenda::Lunas)),
            'dibebaskan' => $this->jumlahDanNominal($selesaiBulanIni(StatusDenda::Dibebaskan)),
            'belum_dibayar' => $this->jumlahDanNominal(
                DendaPerpustakaan::query()
                    ->whereDate('created_at', '<=', $acuan)
                    ->where(fn (Builder $status): Builder => $status
                        ->where('status', StatusDenda::BelumDibayar->value)
                        ->orWhereDate('diselesaikan_pada', '>', $acuan)),
            ),
        ];
    }

    /**
     * @param  Builder<DendaPerpustakaan>  $query
     * @return array{jumlah: int, nominal: int}
     */
    private function jumlahDanNominal(Builder $query): array
    {
        return [
            'jumlah' => $query->count(),
            'nominal' => (int) $query->sum('nominal'),
        ];
    }
}
