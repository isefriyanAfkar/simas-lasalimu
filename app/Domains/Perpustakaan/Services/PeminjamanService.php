<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Academic\Models\Rombel;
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
use App\Domains\Perpustakaan\Models\KelompokPinjaman;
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

    private const string ALASAN_SISWA_TIDAK_AKTIF = 'Siswa tidak berstatus aktif.';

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
                throw $this->galat('peminjam', self::ALASAN_SISWA_TIDAK_AKTIF);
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
            $maks = $this->akhirSemesterGenap($hari);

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
     * Pinjam massal (P-11): satu judul untuk siswa terpilih di satu rombel
     * tahun ajaran aktif, satu eksemplar per siswa. Membuat satu
     * KelompokPinjaman dan satu pinjaman SiswaMassal per siswa; siswa yang
     * sudah memegang judul itu (P-6) dilewati dan disebut di hasil. Siswa
     * yang berstatus bukan Aktif atau berakun nonaktif (P-3, sama dengan
     * pinjam perorangan) juga dilewati, dengan nama dan alasannya di
     * HasilPinjamMassal::$ditolak; bila semua terpilih ditolak, permintaan
     * gagal di kolom siswa tanpa membuat kelompok kosong. Id yang bukan
     * anggota rombel sama sekali tetap menggagalkan permintaan. Ditolak
     * bila rombel itu sudah punya kelompok untuk judul yang sama yang masih
     * punya pinjaman Dipinjam (klik ganda). Jatuh tempo bawaan hari ini;
     * bila diisi, paling lama akhir semester Genap tahun ajaran aktif.
     * Stok tidak cukup hanya peringatan (P-7).
     *
     * @param  list<int>  $idSiswa
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function pinjamMassal(User $pelaku, Buku $buku, Rombel $rombel, array $idSiswa, ?string $jatuhTempo = null, ?string $keterangan = null): HasilPinjamMassal
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $buku, $rombel, $idSiswa, $jatuhTempo, $keterangan): HasilPinjamMassal {
            $terkunci = $this->kunciBukuAktif($buku);
            $tahunAjaran = $this->tahunAjaranAktif();
            $rombelSegar = Rombel::query()->findOrFail($rombel->getKey());

            if ((int) $rombelSegar->tahun_ajaran_id !== (int) $tahunAjaran->getKey()) {
                throw $this->galat('rombel_id', 'Rombel ini bukan rombel tahun ajaran aktif.');
            }

            $idSiswa = array_values(array_unique(array_map('intval', $idSiswa)));

            if ($idSiswa === []) {
                throw $this->galat('siswa', 'Pilih paling sedikit satu siswa.');
            }

            $anggota = $this->rombelSiswa->anggota($rombelSegar)
                ->keyBy(fn (Siswa $siswa): int => (int) $siswa->getKey());

            if (array_diff($idSiswa, $anggota->keys()->all()) !== []) {
                throw $this->galat('siswa', 'Ada siswa terpilih yang bukan anggota rombel ini.');
            }

            // Aturan penolakan yang sama dengan pinjam perorangan (P-3): siswa
            // yang statusnya bukan Aktif atau akunnya nonaktif dilewati dan
            // disebut dengan alasannya, tanpa menggagalkan kelompok.
            $ditolak = [];
            $layak = [];

            foreach ($idSiswa as $id) {
                $siswaTerpilih = $anggota->get($id);

                if ($siswaTerpilih === null || $siswaTerpilih->status !== StatusSiswa::Aktif || ! $siswaTerpilih->user->status_aktif) {
                    $ditolak[] = ['nama' => (string) $siswaTerpilih?->user->name, 'alasan' => self::ALASAN_SISWA_TIDAK_AKTIF];

                    continue;
                }

                $layak[] = $id;
            }

            $idSiswa = $layak;

            $kelompokBerjalan = KelompokPinjaman::query()
                ->where('buku_id', $terkunci->getKey())
                ->where('rombel_id', $rombelSegar->getKey())
                ->whereHas('pinjaman', fn (Builder $pinjaman): Builder => $pinjaman->where('status', StatusPinjaman::Dipinjam->value))
                ->exists();

            if ($kelompokBerjalan) {
                throw $this->galat('rombel_id', "Rombel {$rombelSegar->nama} masih punya pinjam massal \"{$terkunci->judul}\" yang belum dikembalikan semua. Kembalikan dulu atau tandai pengecualiannya.");
            }

            $pemegang = Pinjaman::query()
                ->where('buku_id', $terkunci->getKey())
                ->whereIn('siswa_id', $idSiswa)
                ->where('status', StatusPinjaman::Dipinjam->value)
                ->pluck('siswa_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
            $dipinjamkan = array_values(array_diff($idSiswa, $pemegang));
            $dilewati = array_map(
                fn (int $id): string => $anggota->get($id)?->user->name ?? '',
                array_values(array_intersect($idSiswa, $pemegang)),
            );

            if ($dipinjamkan === []) {
                if ($ditolak !== []) {
                    $daftar = implode(', ', array_map(fn (array $baris): string => "{$baris['nama']} ({$baris['alasan']})", $ditolak));

                    throw $this->galat('siswa', "Tidak ada siswa yang bisa dipinjami. Ditolak: {$daftar}.");
                }

                throw $this->galat('siswa', 'Semua siswa terpilih sudah memegang judul ini.');
            }

            $hari = $this->waktuSekolah->hariIni();
            $tempo = $this->jatuhTempoMassal($jatuhTempo, $hari);
            $catatan = $keterangan === null ? '' : trim($keterangan);

            if (mb_strlen($catatan) > 500) {
                throw $this->galat('keterangan', 'Keterangan paling banyak 500 karakter.');
            }

            $tersedia = $this->stok->tersedia($terkunci);
            $kelompok = KelompokPinjaman::create([
                'buku_id' => $terkunci->getKey(),
                'rombel_id' => $rombelSegar->getKey(),
                'tahun_ajaran_id' => $tahunAjaran->getKey(),
                'tanggal_pinjam' => $hari,
                'jatuh_tempo' => $tempo,
                'dicatat_oleh' => $pelaku->getKey(),
                'keterangan' => $catatan === '' ? null : $catatan,
            ]);

            foreach ($dipinjamkan as $siswaId) {
                Pinjaman::create([
                    'buku_id' => $terkunci->getKey(),
                    'jenis' => JenisPinjaman::SiswaMassal,
                    'siswa_id' => $siswaId,
                    'ptk_id' => null,
                    'rombel_id' => $rombelSegar->getKey(),
                    'tahun_ajaran_id' => $tahunAjaran->getKey(),
                    'kelompok_pinjaman_id' => $kelompok->getKey(),
                    'tanggal_pinjam' => $hari,
                    'jatuh_tempo' => $tempo,
                    'status' => StatusPinjaman::Dipinjam,
                    'dicatat_oleh' => $pelaku->getKey(),
                ]);
            }

            $jumlah = count($dipinjamkan);

            activity(self::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($kelompok)
                ->event(AksiPerpustakaan::PinjamanMassalDicatat->value)
                ->withChanges(['attributes' => [
                    'buku_id' => $terkunci->getKey(),
                    'rombel_id' => $rombelSegar->getKey(),
                    'jumlah_dipinjam' => $jumlah,
                    'jumlah_dilewati' => count($dilewati),
                    'tanggal_pinjam' => $hari,
                    'jatuh_tempo' => $tempo,
                ]])
                ->log(AksiPerpustakaan::PinjamanMassalDicatat->label());

            $peringatan = $tersedia < $jumlah
                ? "Stok \"{$terkunci->judul}\" tidak mencukupi (tersedia {$tersedia}, dipinjam {$jumlah} siswa). Pinjaman tetap dicatat; hitung ulang total fisik bila perlu."
                : null;

            return new HasilPinjamMassal($kelompok, $jumlah, $dilewati, $peringatan, $ditolak);
        }, self::ATTEMPTS);
    }

    /**
     * Rombel tahun ajaran aktif untuk layar pinjam massal.
     *
     * @return array<int, string> id => nama rombel
     */
    public function pilihanRombel(): array
    {
        return $this->rombelSiswa->opsiRombelTahunAjaranAktif();
    }

    /**
     * Siswa aktif anggota rombel, urut seperti daftar kelas.
     *
     * @return array<int, string> id siswa => nama
     */
    public function pilihanSiswaRombel(Rombel $rombel): array
    {
        return $this->rombelSiswa->anggotaAktifBerurut($rombel)
            ->mapWithKeys(fn (Siswa $siswa): array => [(int) $siswa->getKey() => $siswa->user->name])
            ->all();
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

    /**
     * Akhir semester Genap tahun ajaran aktif, dan harus belum lewat.
     *
     * @throws ValidationException
     */
    private function akhirSemesterGenap(string $hari): string
    {
        $maks = $this->periodeAkademik->akhirSemesterGenapTahunAjaranAktif();

        if ($maks === null) {
            throw $this->galat('jatuh_tempo', 'Semester Genap tahun ajaran aktif belum ada. Minta operator melengkapi semester Genap di menu Tahun Ajaran.');
        }

        if ($maks < $hari) {
            throw $this->galat('jatuh_tempo', 'Semester Genap tahun ajaran aktif sudah berakhir ('.$this->tanggalIndonesia($maks).'). Minta operator mengaktifkan tahun ajaran berikutnya.');
        }

        return $maks;
    }

    /**
     * Jatuh tempo pinjam massal: kosong berarti hari ini; bila diisi,
     * paling lama akhir semester Genap.
     */
    private function jatuhTempoMassal(?string $diminta, string $hari): string
    {
        if ($diminta === null || trim($diminta) === '') {
            return $hari;
        }

        $maks = $this->akhirSemesterGenap($hari);

        return $this->tentukanJatuhTempo($diminta, $hari, $maks, 'Jatuh tempo paling lama akhir semester Genap ('.$this->tanggalIndonesia($maks).').');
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
