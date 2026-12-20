<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\Buku;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis pinjaman perorangan (tabel pinjaman, jenis
 * SiswaPerorangan dan Ptk), hanya oleh Petugas Perpustakaan (P-1).
 * Pinjam massal ditambahkan di putaran berikutnya; mengembalikan di
 * PengembalianService.
 *
 * Aturan:
 * - P-3: peminjam siswa berstatus Aktif, akunnya aktif, dan punya
 *   penempatan rombel di tahun ajaran aktif (RombelSiswa); rombel_id dan
 *   tahun_ajaran_id disalin saat dipinjam;
 * - P-4: peminjam PTK berstatus Aktif (guru atau tendik), akunnya aktif;
 *   rombel_id kosong, tahun_ajaran_id tahun ajaran aktif saat itu;
 * - P-5: buku harus aktif;
 * - P-6: peminjam tidak boleh memegang dua pinjaman Dipinjam untuk judul
 *   yang sama; baris buku dikunci lebih dulu (lockForUpdate lewat primary
 *   key) sehingga klik ganda tidak lolos;
 * - P-7: stok tidak cukup hanya menjadi peringatan (HasilPinjam), pinjaman
 *   tetap tercatat;
 * - P-8: jatuh tempo siswa bawaan tanggal pinjam + batas_pinjam_siswa_hari
 *   (pengaturan); boleh diperpendek sampai hari pinjam itu sendiri, ditolak
 *   bila melebihi batas atau sebelum tanggal pinjam;
 * - P-9: tanggal pinjam selalu hari ini (WaktuSekolah), tidak bisa diisi;
 * - P-10: tidak ada perpanjangan dan tidak ada aksi ubah jatuh tempo;
 * - P-12: jatuh tempo PTK bawaan akhir semester Genap tahun ajaran aktif
 *   (PeriodeAkademik::akhirSemesterGenapTahunAjaranAktif); boleh
 *   diperpendek, tidak boleh melewatinya; tanpa semester Genap ditolak.
 * Pinjaman dicatat di log "perpustakaan" dalam transaksi yang sama
 * (attempts 3). Penolakan memakai ValidationException dengan kunci kartu,
 * buku_id, jatuh_tempo, atau peminjam.
 */
class PeminjamanService
{
    public const string LOG_NAME = 'perpustakaan';

    private const int ATTEMPTS = 3;

    private const int BATAS_HASIL_CARI = 20;

    public function __construct(
        private PetugasPerpustakaan $petugas,
        private PengenalPeminjam $pengenal,
        private PeriodeAkademik $periodeAkademik,
        private RombelSiswa $rombelSiswa,
        private StokBuku $stok,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function pinjamSiswa(User $pelaku, Siswa $siswa, Buku $buku, ?string $jatuhTempo = null): HasilPinjam
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $siswa, $buku, $jatuhTempo): HasilPinjam {
            $terkunci = $this->kunciBukuAktif($buku);
            $tahunAjaran = $this->tahunAjaranAktif();
            $segar = Siswa::query()->with('user')->findOrFail($siswa->getKey());

            if ($segar->status !== StatusSiswa::Aktif || ! $segar->user->status_aktif) {
                throw $this->galat('peminjam', 'Siswa tidak berstatus aktif.');
            }

            $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($segar);

            if ($rombel === null) {
                throw $this->galat('peminjam', 'Siswa belum punya rombel di tahun ajaran aktif.');
            }

            $this->pastikanBelumMemegang($terkunci, 'siswa_id', (int) $segar->getKey());

            $hari = $this->waktuSekolah->hariIni();
            $batasHari = app(PengaturanPerpustakaan::class)->batas_pinjam_siswa_hari;
            $maks = CarbonImmutable::parse($hari)->addDays($batasHari)->toDateString();
            $tempo = $this->tentukanJatuhTempo($jatuhTempo, $hari, $maks, "Jatuh tempo paling lama {$batasHari} hari sejak tanggal pinjam (".$this->tanggalIndonesia($maks).').');

            return $this->catatPinjaman($pelaku, $terkunci, [
                'jenis' => JenisPinjaman::SiswaPerorangan,
                'siswa_id' => $segar->getKey(),
                'rombel_id' => $rombel->getKey(),
                'tahun_ajaran_id' => $tahunAjaran->getKey(),
            ], $hari, $tempo);
        }, self::ATTEMPTS);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function pinjamPtk(User $pelaku, Ptk $ptk, Buku $buku, ?string $jatuhTempo = null): HasilPinjam
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $ptk, $buku, $jatuhTempo): HasilPinjam {
            $terkunci = $this->kunciBukuAktif($buku);
            $tahunAjaran = $this->tahunAjaranAktif();
            $segar = Ptk::query()->with('user')->findOrFail($ptk->getKey());

            if ($segar->status !== StatusPtk::Aktif || ! $segar->user->status_aktif) {
                throw $this->galat('peminjam', 'Guru atau staf tidak berstatus aktif.');
            }

            $this->pastikanBelumMemegang($terkunci, 'ptk_id', (int) $segar->getKey());

            $hari = $this->waktuSekolah->hariIni();
            $maks = $this->periodeAkademik->akhirSemesterGenapTahunAjaranAktif();

            if ($maks === null) {
                throw $this->galat('jatuh_tempo', 'Semester Genap tahun ajaran aktif belum ada. Minta operator melengkapi semester Genap di menu Tahun Ajaran.');
            }

            if ($maks < $hari) {
                throw $this->galat('jatuh_tempo', 'Semester Genap tahun ajaran aktif sudah berakhir ('.$this->tanggalIndonesia($maks).'). Minta operator mengaktifkan tahun ajaran berikutnya.');
            }

            $tempo = $this->tentukanJatuhTempo($jatuhTempo, $hari, $maks, 'Jatuh tempo paling lama akhir semester Genap ('.$this->tanggalIndonesia($maks).').');

            return $this->catatPinjaman($pelaku, $terkunci, [
                'jenis' => JenisPinjaman::Ptk,
                'ptk_id' => $segar->getKey(),
                'rombel_id' => null,
                'tahun_ajaran_id' => $tahunAjaran->getKey(),
            ], $hari, $tempo);
        }, self::ATTEMPTS);
    }

    /**
     * Mencatat pinjaman dari kode kartu yang dipindai: siswa atau PTK
     * pemiliknya dikenali lewat PengenalPeminjam, penolakannya diteruskan
     * di kolom kartu.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function pinjamDariKartu(User $pelaku, string $dibaca, Buku $buku, ?string $jatuhTempo = null): HasilPinjam
    {
        $this->pastikanPetugas($pelaku);

        $dikenali = $this->pengenal->kenali($dibaca);

        if ($dikenali->siswa !== null) {
            return $this->pinjamSiswa($pelaku, $dikenali->siswa, $buku, $jatuhTempo);
        }

        if ($dikenali->ptk !== null) {
            return $this->pinjamPtk($pelaku, $dikenali->ptk, $buku, $jatuhTempo);
        }

        throw $this->galat('kartu', $dikenali->pesanPenolakan ?? 'Kartu tidak dikenal.');
    }

    /**
     * Pilihan judul untuk layar pinjam: buku aktif yang judul atau
     * pengarangnya memuat $kata, dengan stok tersedia di labelnya.
     *
     * @return array<int, string> id => label
     */
    public function cariBukuAktif(string $kata): array
    {
        $kata = trim($kata);

        if ($kata === '') {
            return [];
        }

        $pola = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $kata).'%';

        return $this->stok->denganHitungan(Buku::query())
            ->where('aktif', true)
            ->where(fn (Builder $cari): Builder => $cari->where('judul', 'like', $pola)->orWhere('pengarang', 'like', $pola))
            ->orderBy('judul')
            ->limit(self::BATAS_HASIL_CARI)
            ->get()
            ->mapWithKeys(fn (Buku $buku): array => [(int) $buku->getKey() => $this->labelBuku($buku)])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $peminjam
     */
    private function catatPinjaman(User $pelaku, Buku $buku, array $peminjam, string $hari, string $jatuhTempo): HasilPinjam
    {
        $tersedia = $this->stok->tersedia($buku);

        $pinjaman = Pinjaman::create([
            ...$peminjam,
            'buku_id' => $buku->getKey(),
            'kelompok_pinjaman_id' => null,
            'tanggal_pinjam' => $hari,
            'jatuh_tempo' => $jatuhTempo,
            'status' => StatusPinjaman::Dipinjam,
            'dicatat_oleh' => $pelaku->getKey(),
        ]);

        activity(self::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($pinjaman)
            ->event(AksiPerpustakaan::PinjamanDicatat->value)
            ->withChanges(['attributes' => [
                'buku_id' => $buku->getKey(),
                'jenis' => $pinjaman->jenis->value,
                'siswa_id' => $pinjaman->siswa_id,
                'ptk_id' => $pinjaman->ptk_id,
                'tanggal_pinjam' => $hari,
                'jatuh_tempo' => $jatuhTempo,
            ]])
            ->log(AksiPerpustakaan::PinjamanDicatat->label());

        $peringatan = $tersedia < 1
            ? "Stok \"{$buku->judul}\" tidak mencukupi (tersedia {$tersedia} sebelum pinjaman ini). Pinjaman tetap dicatat; hitung ulang total fisik bila perlu."
            : null;

        return new HasilPinjam($pinjaman, $peringatan);
    }

    private function tentukanJatuhTempo(?string $diminta, string $hari, string $maks, string $pesanLewatBatas): string
    {
        $diminta = $diminta === null ? '' : trim($diminta);

        if ($diminta === '') {
            return $maks;
        }

        $sah = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $diminta, $bagian) === 1
            && checkdate((int) $bagian[2], (int) $bagian[3], (int) $bagian[1]);

        if (! $sah) {
            throw $this->galat('jatuh_tempo', 'Tanggal jatuh tempo tidak sah.');
        }

        if ($diminta < $hari) {
            throw $this->galat('jatuh_tempo', 'Jatuh tempo tidak boleh sebelum tanggal pinjam.');
        }

        if ($diminta > $maks) {
            throw $this->galat('jatuh_tempo', $pesanLewatBatas);
        }

        return $diminta;
    }

    private function kunciBukuAktif(Buku $buku): Buku
    {
        $terkunci = Buku::query()->lockForUpdate()->findOrFail($buku->getKey());

        if (! $terkunci->aktif) {
            throw $this->galat('buku_id', "Buku \"{$terkunci->judul}\" tidak aktif dan tidak bisa dipinjam.");
        }

        return $terkunci;
    }

    private function tahunAjaranAktif(): TahunAjaran
    {
        return $this->periodeAkademik->tahunAjaranAktif()
            ?? throw $this->galat('peminjam', 'Belum ada tahun ajaran aktif. Minta operator mengaktifkan tahun ajaran di menu Tahun Ajaran.');
    }

    private function pastikanBelumMemegang(Buku $buku, string $kolomPeminjam, int $idPeminjam): void
    {
        $sudah = Pinjaman::query()
            ->where('buku_id', $buku->getKey())
            ->where($kolomPeminjam, $idPeminjam)
            ->where('status', StatusPinjaman::Dipinjam->value)
            ->exists();

        if ($sudah) {
            throw $this->galat('buku_id', "Peminjam ini masih memegang \"{$buku->judul}\". Catat kembali dulu sebelum meminjam judul yang sama.");
        }
    }

    private function labelBuku(Buku $buku): string
    {
        $pengarang = $buku->pengarang !== null ? " ({$buku->pengarang})" : '';

        return $buku->judul.$pengarang.' — tersedia '.$this->stok->tersediaDari($buku);
    }

    private function tanggalIndonesia(string $tanggal): string
    {
        return CarbonImmutable::parse($tanggal)->locale('id')->translatedFormat('j F Y');
    }

    private function galat(string $kolom, string $pesan): ValidationException
    {
        return ValidationException::withMessages([$kolom => $pesan]);
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Perpustakaan yang boleh mencatat pinjaman.');
        }
    }
}
