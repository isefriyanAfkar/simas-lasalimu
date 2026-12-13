<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis catatan_poin (manual dan otomatis) dan ringkasan_poin.
 * Catatan otomatis ditulis lewat sinkronOtomatis, hanya atas permintaan
 * PoinOtomatisService yang memutuskan pemicu apa yang seharusnya ada; kunci
 * dan titik hitung ulangnya sama dengan penulisan manual.
 *
 * Kunci: setiap penulisan berjalan dalam DB::transaction dan lebih dulu
 * mengunci baris ringkasan_poin siswa untuk tahun ajaran itu (dibuat dulu
 * dengan insertOrIgnore, lalu dibaca dengan lockForUpdate). Dua penulis
 * untuk siswa yang sama jadi berurutan, bukan berbalapan: yang kedua menunggu
 * sampai yang pertama selesai, lalu menghitung total dari catatan yang sudah
 * mencakup tulisan yang pertama. Validasi yang bergantung pada data (saldo
 * awal sekali) dan seluruh penulisan dilakukan sesudah kunci diperoleh.
 *
 * Total (pelanggaran dan prestasi dijumlah terpisah) dan tahap selalu
 * dihitung ulang dari catatan aktif (belum dibatalkan) siswa itu di tahun
 * ajaran itu, bukan ditambah atau dikurangi. Karena poin dan kerahasiaan
 * disalin ke setiap catatan, mengubah bobot aturan sesudahnya tidak
 * mengubah catatan lama maupun hasil hitung ulang berikutnya; ringkasan
 * hanya berubah pada penulisan berikutnya untuk siswa itu.
 *
 * Hak yang ditegakkan di Service, jadi tidak bergantung pada layar (pelaku
 * selalu User):
 * - Mencatat butir rahasia: pencatat yang tidak boleh melihat rahasia
 *   (PoinSiswa::bolehMelihatRahasia: Pembina dan siapa pun selain guru BK dan
 *   kepala sekolah) ditolak dengan ValidationException pada aturan_poin_id.
 * - Membatalkan saldo awal: wajib izin Create:SaldoAwalPoin.
 * - Membatalkan pelanggaran lain: wajib guru BK (PetugasKesiswaan::akunAdalahBk).
 * - Membatalkan prestasi: tanpa pemeriksaan hak di sini; hak mencatat dan
 *   membatalkannya dijaga layar.
 * Pemeriksaan pembatalan dilakukan pada catatan yang dibaca ulang di bawah
 * kunci, dan menolak dengan ValidationException pada alasan. Hak lain
 * (siapa yang boleh mencatat pelanggaran biasa) tetap Policy di layar.
 *
 * Kerahasiaan log aktivitas: super admin bisa membaca log, sedangkan bab
 * rahasia hanya untuk BK dan kepala sekolah. Karena itu log untuk catatan
 * rahasia hanya memuat fakta adanya catatan rahasia: properti
 * ['rahasia' => true], subjek siswa, pencatat, dan waktu, dengan deskripsi
 * generik; tidak memuat poin, aturan, kode, uraian, keterangan, alasan,
 * id catatan, maupun tahun ajaran. Untuk catatan tidak rahasia, properti
 * log boleh memuat kode aturan dan alasan batal.
 */
class PoinService
{
    /**
     * Nama log aktivitas poin kesiswaan.
     */
    public const string LOG_NAME = 'kesiswaan';

    /**
     * Alasan batal catatan otomatis yang tidak lagi sesuai presensi gerbang.
     */
    public const string ALASAN_KOREKSI_PRESENSI = 'koreksi presensi';

    /**
     * Alasan batal catatan otomatis pada tanggal yang (kini) di luar masa
     * berlaku poin otomatis (PengaturanPresensi::poin_mulai_berlaku).
     */
    public const string ALASAN_DI_LUAR_MASA_BERLAKU = 'di luar masa berlaku poin otomatis';

    /**
     * Alasan batal catatan otomatis pada tanggal ketika siswa diskors
     * (SkorsingPresensi::diskorsPada): hari skorsing tidak menghasilkan
     * poin otomatis.
     */
    public const string ALASAN_SKORSING = 'hari skorsing';

    public function __construct(
        private PilihanAturanPoin $pilihanAturanPoin,
        private PeriodeAkademik $periodeAkademik,
        private RombelSiswa $rombelSiswa,
        private WaktuSekolah $waktuSekolah,
        private TahapanPoin $tahapanPoin,
        private PoinSiswa $poinSiswa,
        private PetugasKesiswaan $petugasKesiswaan,
    ) {}

    /**
     * Mencatat pelanggaran manual. Aturan harus salah satu pilihan
     * PilihanAturanPoin::pelanggaran() (aktif, bukan saldo awal, bukan
     * berpemicu otomatis). Poin dan kerahasiaan disalin dari aturan saat
     * ini.
     *
     * @throws ValidationException
     */
    public function catatPelanggaran(User $pelaku, Siswa $siswa, AturanPoin $aturan, mixed $tanggal, ?string $keterangan): CatatanPoin
    {
        return $this->catatManual($pelaku, $siswa, $aturan, $tanggal, $keterangan, JenisPoin::Pelanggaran);
    }

    /**
     * Mencatat prestasi manual. Aturan harus salah satu pilihan
     * PilihanAturanPoin::prestasi().
     *
     * @throws ValidationException
     */
    public function catatPrestasi(User $pelaku, Siswa $siswa, AturanPoin $aturan, mixed $tanggal, ?string $keterangan): CatatanPoin
    {
        return $this->catatManual($pelaku, $siswa, $aturan, $tanggal, $keterangan, JenisPoin::Prestasi);
    }

    /**
     * Memindahkan poin dari aplikasi lama sebagai satu catatan pelanggaran
     * pada hari ini. Poin bilangan bulat 1 sampai 100 dan keterangan wajib.
     * Paling banyak satu saldo awal aktif per siswa per tahun ajaran aktif,
     * diperiksa di bawah kunci ringkasan; saldo awal yang sudah dibatalkan
     * tidak dihitung.
     *
     * @throws ValidationException
     */
    public function catatSaldoAwal(User $pelaku, Siswa $siswa, mixed $poin, mixed $keterangan): CatatanPoin
    {
        $jumlah = is_int($poin) || is_string($poin) ? filter_var($poin, FILTER_VALIDATE_INT) : false;

        if ($jumlah === false || $jumlah < 1 || $jumlah > 100) {
            throw ValidationException::withMessages(['poin' => 'Poin saldo awal harus bilangan bulat antara 1 dan 100.']);
        }

        $uraian = is_string($keterangan) ? trim($keterangan) : '';

        if ($uraian === '') {
            throw ValidationException::withMessages(['keterangan' => 'Keterangan saldo awal wajib diisi, misalnya asal poinnya.']);
        }

        $aturan = AturanPoin::query()->where('kode', AturanPoin::KODE_SALDO_AWAL)->first()
            ?? throw ValidationException::withMessages(['aturan_poin_id' => 'Aturan saldo awal belum tersedia.']);
        $tanggal = $this->waktuSekolah->hariIni();
        [$tahunAjaran, $semester, $rombel] = $this->konteksAktif($siswa, $tanggal);

        return DB::transaction(function () use ($pelaku, $siswa, $aturan, $tanggal, $jumlah, $uraian, $tahunAjaran, $semester, $rombel): CatatanPoin {
            $this->kunciRingkasan($siswa, $tahunAjaran);

            $sudahAda = CatatanPoin::query()
                ->where('siswa_id', $siswa->getKey())
                ->where('tahun_ajaran_id', $tahunAjaran->getKey())
                ->where('aturan_poin_id', $aturan->getKey())
                ->whereNull('dibatalkan_pada')
                ->lockForUpdate()
                ->exists();

            if ($sudahAda) {
                throw ValidationException::withMessages(['poin' => 'Siswa ini sudah punya saldo awal di tahun ajaran aktif. Batalkan dulu saldo awal yang lama kalau perlu diganti.']);
            }

            $catatan = $this->simpanCatatan($pelaku, $siswa, $aturan, JenisPoin::Pelanggaran, $tanggal, $jumlah, false, $uraian, $tahunAjaran, $semester, $rombel);
            $this->perbaruiRingkasan($siswa, $tahunAjaran);
            $this->catatLog($pelaku, $catatan, $aturan, 'saldo_awal_dicatat', 'Saldo awal poin dicatat', null);

            return $catatan;
        });
    }

    /**
     * Membatalkan catatan manual dengan alasan wajib. Catatan otomatis
     * ditolak karena poin otomatis mengikuti koreksi presensi; catatan yang
     * sudah dibatalkan ditolak. Total dihitung ulang di bawah kunci yang
     * sama. Catatan dibaca ulang di bawah kunci, jadi dua pembatalan
     * bersamaan tidak bisa lolos keduanya. Hak pelaku diperiksa pada catatan
     * terbaca ulang itu (lihat docblock kelas).
     *
     * @throws ValidationException
     */
    public function batal(User $pelaku, CatatanPoin $catatan, mixed $alasan): CatatanPoin
    {
        $teksAlasan = is_string($alasan) ? trim($alasan) : '';

        if ($teksAlasan === '') {
            throw ValidationException::withMessages(['alasan' => 'Alasan pembatalan wajib diisi.']);
        }

        return DB::transaction(function () use ($pelaku, $catatan, $teksAlasan): CatatanPoin {
            $this->kunciRingkasan($catatan->siswa_id, $catatan->tahun_ajaran_id);

            $terkini = CatatanPoin::query()->whereKey($catatan->getKey())->lockForUpdate()->firstOrFail();

            if ($terkini->sumber !== SumberPoin::Manual) {
                throw ValidationException::withMessages(['alasan' => 'Catatan otomatis tidak bisa dibatalkan di sini. Poin otomatis mengikuti koreksi presensi.']);
            }

            if ($terkini->dibatalkan()) {
                throw ValidationException::withMessages(['alasan' => 'Catatan ini sudah dibatalkan.']);
            }

            $saldoAwal = $terkini->aturan->kode === AturanPoin::KODE_SALDO_AWAL;

            if ($saldoAwal && ! $pelaku->can('Create:SaldoAwalPoin')) {
                throw ValidationException::withMessages(['alasan' => 'Anda tidak punya izin membatalkan saldo awal poin.']);
            }

            if (! $saldoAwal && $terkini->jenis === JenisPoin::Pelanggaran && ! $this->petugasKesiswaan->akunAdalahBk($pelaku)) {
                throw ValidationException::withMessages(['alasan' => 'Hanya guru BK yang boleh membatalkan catatan pelanggaran.']);
            }

            $terkini->update([
                'dibatalkan_pada' => $this->waktuSekolah->sekarang(),
                'dibatalkan_oleh' => $pelaku->getKey(),
                'alasan_batal' => $teksAlasan,
            ]);
            $this->perbaruiRingkasan($terkini->siswa_id, $terkini->tahun_ajaran_id);
            $this->catatLog(
                $pelaku,
                $terkini,
                $terkini->aturan,
                $saldoAwal ? 'saldo_awal_dibatalkan' : 'catatan_dibatalkan',
                $saldoAwal ? 'Saldo awal poin dibatalkan' : 'Catatan poin dibatalkan',
                $teksAlasan,
            );

            return $terkini;
        });
    }

    /**
     * Apakah siswa itu punya catatan otomatis yang masih aktif pada tanggal
     * itu. Baca polos tanpa kunci, hanya untuk PoinOtomatisService
     * memutuskan perlu tidaknya mengunci ringkasan.
     */
    public function adaCatatanOtomatisAktif(int $siswaId, string $tanggal): bool
    {
        return CatatanPoin::query()
            ->where('siswa_id', $siswaId)
            ->where('tanggal', $tanggal)
            ->where('sumber', SumberPoin::Otomatis->value)
            ->whereNull('dibatalkan_pada')
            ->exists();
    }

    /**
     * Siswa yang punya catatan otomatis aktif pada tanggal itu, urut
     * siswa_id. Baca polos tanpa kunci, untuk perintah hitung ulang.
     *
     * @return list<int>
     */
    public function siswaDenganCatatanOtomatisAktifPada(string $tanggal): array
    {
        return CatatanPoin::query()
            ->where('tanggal', $tanggal)
            ->where('sumber', SumberPoin::Otomatis->value)
            ->whereNull('dibatalkan_pada')
            ->distinct()
            ->orderBy('siswa_id')
            ->pluck('siswa_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Menyamakan catatan otomatis aktif seorang siswa pada satu tanggal
     * dengan pemicu yang SEHARUSNYA ada (keputusan PoinOtomatisService),
     * dalam satu transaksi dan satu kunci ringkasan:
     * - catatan aktif yang pemicunya masih ada dibiarkan apa adanya (poin
     *   salinan lama tetap walau bobot aturan sudah berubah), kecuali
     *   pemicu itu membawa jumlah_blok dan jumlahnya berbeda dari yang
     *   tersimpan di catatan: itu dibatalkan lalu dibuat baru;
     * - catatan aktif yang pemicunya tidak ada lagi dibatalkan dengan
     *   $alasanBatal (bawaan "koreksi presensi"; "di luar masa berlaku poin
     *   otomatis" kalau tanggalnya di luar masa berlaku) tanpa pelaku
     *   (dibatalkan_oleh null);
     * - pemicu yang belum punya catatan aktif dibuat dari aturan aktif yang
     *   terikat pada pemicu itu (kerahasiaan disalin; poin = bobot aturan,
     *   atau min(batas_poin, bobot x jumlah_blok) kalau ada jumlah_blok),
     *   dengan rombel saat kejadian; pemicu tanpa aturan aktif atau tanpa
     *   rombel dilewati.
     * Ringkasan dan tindak lanjut tahap dihitung ulang hanya kalau ada yang
     * berubah, jadi pemanggilan berulang tanpa perubahan tidak menulis
     * apa pun. Catatan manual tidak pernah disentuh.
     *
     * @param  array<string, array{rombel_id: int|null, jumlah_blok: int|null, batas_poin: int|null}>  $seharusnya  nilai PemicuPoin => rincian pemicu yang seharusnya ada
     */
    public function sinkronOtomatis(int $siswaId, string $tanggal, Semester $semester, array $seharusnya, string $alasanBatal = self::ALASAN_KOREKSI_PRESENSI): int
    {
        return DB::transaction(function () use ($siswaId, $tanggal, $semester, $seharusnya, $alasanBatal): int {
            $tahunAjaranId = (int) $semester->tahun_ajaran_id;
            $this->kunciRingkasan($siswaId, $tahunAjaranId);

            $aktif = CatatanPoin::query()
                ->with(['aturan', 'siswa'])
                ->where('siswa_id', $siswaId)
                ->where('tanggal', $tanggal)
                ->where('sumber', SumberPoin::Otomatis->value)
                ->whereNull('dibatalkan_pada')
                ->lockForUpdate()
                ->get();
            $berubah = false;
            $jumlahDibatalkan = 0;

            foreach ($aktif as $catatan) {
                $rincian = $catatan->pemicu === null ? null : ($seharusnya[$catatan->pemicu->value] ?? null);

                if ($rincian !== null && ($rincian['jumlah_blok'] === null || $rincian['jumlah_blok'] === $catatan->jumlah_blok)) {
                    continue;
                }

                $catatan->update([
                    'dibatalkan_pada' => $this->waktuSekolah->sekarang(),
                    'dibatalkan_oleh' => null,
                    'alasan_batal' => $alasanBatal,
                ]);
                $this->catatLog(null, $catatan, $catatan->aturan, 'poin_otomatis_dibatalkan', 'Catatan poin otomatis dibatalkan', $alasanBatal);
                $berubah = true;
                $jumlahDibatalkan++;
            }

            $masihAktif = $aktif->filter(fn (CatatanPoin $catatan): bool => $catatan->dibatalkan_pada === null);

            foreach ($seharusnya as $nilaiPemicu => $rincian) {
                $pemicu = PemicuPoin::from($nilaiPemicu);
                $rombelId = $rincian['rombel_id'];

                if ($masihAktif->contains(fn (CatatanPoin $catatan): bool => $catatan->pemicu === $pemicu)) {
                    continue;
                }

                $aturan = AturanPoin::query()
                    ->with('kategori')
                    ->where('pemicu_otomatis', $pemicu->value)
                    ->whereNull('dinonaktifkan_pada')
                    ->first();

                if ($aturan === null || $rombelId === null) {
                    continue;
                }

                $jumlahBlok = $rincian['jumlah_blok'];
                $poin = $jumlahBlok === null ? $aturan->poin : min($rincian['batas_poin'] ?? PHP_INT_MAX, $aturan->poin * $jumlahBlok);

                $catatan = CatatanPoin::query()->create([
                    'jenis' => $aturan->kategori->jenis,
                    'siswa_id' => $siswaId,
                    'tahun_ajaran_id' => $tahunAjaranId,
                    'semester_id' => $semester->getKey(),
                    'rombel_id' => $rombelId,
                    'aturan_poin_id' => $aturan->getKey(),
                    'tanggal' => $tanggal,
                    'poin' => $poin,
                    'rahasia' => $aturan->kategori->rahasia,
                    'sumber' => SumberPoin::Otomatis,
                    'pemicu' => $pemicu,
                    'jumlah_blok' => $jumlahBlok,
                    'keterangan' => $jumlahBlok === null ? null : "{$pemicu->label()} {$jumlahBlok} blok",
                    'dicatat_oleh' => null,
                ]);
                $this->catatLog(null, $catatan, $aturan, 'poin_otomatis_dicatat', 'Catatan poin otomatis dicatat', null);
                $berubah = true;
            }

            if ($berubah) {
                $this->perbaruiRingkasan($siswaId, $tahunAjaranId);
            }

            return $jumlahDibatalkan;
        });
    }

    /**
     * Banyak catatan otomatis aktif (belum dibatalkan) bertanggal sebelum
     * $tanggal (Y-m-d) dan tanggal catatan terawalnya (null kalau tidak
     * ada). Baca polos tanpa kunci, untuk pemeriksaan sebelum tanggal poin
     * otomatis berlaku dimajukan (kontrak PoinOtomatisAktif di Attendance).
     *
     * @return array{jumlah: int, terawal: string|null}
     */
    public function ringkasCatatanOtomatisAktifSebelum(string $tanggal): array
    {
        $dasar = CatatanPoin::query()
            ->where('sumber', SumberPoin::Otomatis->value)
            ->whereNull('dibatalkan_pada')
            ->where('tanggal', '<', $tanggal);
        $terawal = (clone $dasar)->min('tanggal');

        return [
            'jumlah' => (clone $dasar)->count(),
            'terawal' => $terawal === null ? null : substr((string) $terawal, 0, 10),
        ];
    }

    /**
     * @throws ValidationException
     */
    private function catatManual(User $pelaku, Siswa $siswa, AturanPoin $aturan, mixed $tanggal, ?string $keterangan, JenisPoin $jenis): CatatanPoin
    {
        $pilihan = $jenis === JenisPoin::Pelanggaran ? $this->pilihanAturanPoin->pelanggaran() : $this->pilihanAturanPoin->prestasi();
        $aturanTerkini = $pilihan->firstWhere('id', $aturan->getKey())
            ?? throw ValidationException::withMessages(['aturan_poin_id' => $jenis === JenisPoin::Pelanggaran
                ? 'Aturan ini tidak bisa dipakai untuk mencatat pelanggaran. Pilih aturan pelanggaran yang aktif.'
                : 'Aturan ini tidak bisa dipakai untuk mencatat prestasi. Pilih aturan prestasi yang aktif.']);

        if ($aturanTerkini->kategori->rahasia && ! $this->poinSiswa->bolehMelihatRahasia($pelaku)) {
            throw ValidationException::withMessages(['aturan_poin_id' => 'Aturan ini rahasia. Hanya guru BK atau kepala sekolah yang boleh mencatatnya.']);
        }

        $tanggalCatatan = $this->normalisasiTanggal($tanggal);
        [$tahunAjaran, $semester, $rombel] = $this->konteksAktif($siswa, $tanggalCatatan);
        $uraian = $keterangan === null || trim($keterangan) === '' ? null : trim($keterangan);

        return DB::transaction(function () use ($pelaku, $siswa, $aturanTerkini, $jenis, $tanggalCatatan, $uraian, $tahunAjaran, $semester, $rombel): CatatanPoin {
            $this->kunciRingkasan($siswa, $tahunAjaran);

            $catatan = $this->simpanCatatan($pelaku, $siswa, $aturanTerkini, $jenis, $tanggalCatatan, $aturanTerkini->poin, $aturanTerkini->kategori->rahasia, $uraian, $tahunAjaran, $semester, $rombel);
            $this->perbaruiRingkasan($siswa, $tahunAjaran);
            $this->catatLog(
                $pelaku,
                $catatan,
                $aturanTerkini,
                $jenis === JenisPoin::Pelanggaran ? 'pelanggaran_dicatat' : 'prestasi_dicatat',
                $jenis === JenisPoin::Pelanggaran ? 'Pelanggaran poin dicatat' : 'Prestasi poin dicatat',
                null,
            );

            return $catatan;
        });
    }

    /**
     * Tanggal Y-m-d dari string atau objek tanggal.
     *
     * @throws ValidationException
     */
    private function normalisasiTanggal(mixed $tanggal): string
    {
        if ($tanggal instanceof DateTimeInterface) {
            return $tanggal->format('Y-m-d');
        }

        if (is_string($tanggal) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) === 1) {
            $terurai = CarbonImmutable::createFromFormat('Y-m-d', $tanggal);

            if ($terurai?->format('Y-m-d') === $tanggal) {
                return $tanggal;
            }
        }

        throw ValidationException::withMessages(['tanggal' => 'Tanggal tidak valid.']);
    }

    /**
     * Tahun ajaran dan semester aktif serta rombel siswa saat ini, setelah
     * memastikan tanggal berada di dalam semester aktif dan tidak sesudah
     * hari ini.
     *
     * @return array{TahunAjaran, Semester, Rombel}
     *
     * @throws ValidationException
     */
    private function konteksAktif(Siswa $siswa, string $tanggal): array
    {
        $tahunAjaran = $this->periodeAkademik->tahunAjaranAktifAtauGagal();
        $semester = $this->periodeAkademik->semesterAktifAtauGagal();

        if ($tanggal > $this->waktuSekolah->hariIni()) {
            throw ValidationException::withMessages(['tanggal' => 'Tanggal tidak boleh sesudah hari ini.']);
        }

        if ($tanggal < $semester->tanggal_mulai->toDateString() || $tanggal > $semester->tanggal_selesai->toDateString()) {
            throw ValidationException::withMessages(['tanggal' => 'Tanggal harus berada di dalam semester aktif.']);
        }

        $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($siswa)
            ?? throw ValidationException::withMessages(['siswa_id' => 'Siswa ini belum punya rombel di tahun ajaran aktif.']);

        return [$tahunAjaran, $semester, $rombel];
    }

    /**
     * Membuat baris ringkasan kalau belum ada, lalu mengunci barisnya.
     * Harus dipanggil di dalam transaksi, sebelum membaca atau menulis
     * catatan siswa itu. Publik supaya TindakLanjutService memakai kunci
     * yang sama persis dengan penulisan poin.
     */
    public function kunciRingkasan(Siswa|int $siswa, TahunAjaran|int $tahunAjaran): RingkasanPoin
    {
        $siswaId = $siswa instanceof Siswa ? (int) $siswa->getKey() : $siswa;
        $tahunAjaranId = $tahunAjaran instanceof TahunAjaran ? (int) $tahunAjaran->getKey() : $tahunAjaran;

        DB::table('ringkasan_poin')->insertOrIgnore([
            'siswa_id' => $siswaId,
            'tahun_ajaran_id' => $tahunAjaranId,
            'total_pelanggaran' => 0,
            'total_prestasi' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return RingkasanPoin::query()
            ->where('siswa_id', $siswaId)
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function simpanCatatan(User $pelaku, Siswa $siswa, AturanPoin $aturan, JenisPoin $jenis, string $tanggal, int $poin, bool $rahasia, ?string $keterangan, TahunAjaran $tahunAjaran, Semester $semester, Rombel $rombel): CatatanPoin
    {
        return CatatanPoin::query()->create([
            'jenis' => $jenis,
            'siswa_id' => $siswa->getKey(),
            'tahun_ajaran_id' => $tahunAjaran->getKey(),
            'semester_id' => $semester->getKey(),
            'rombel_id' => $rombel->getKey(),
            'aturan_poin_id' => $aturan->getKey(),
            'tanggal' => $tanggal,
            'poin' => $poin,
            'rahasia' => $rahasia,
            'sumber' => SumberPoin::Manual,
            'pemicu' => null,
            'keterangan' => $keterangan,
            'dicatat_oleh' => $pelaku->getKey(),
        ]);
    }

    /**
     * Titik hitung ulang tunggal: menjumlah catatan aktif siswa di tahun
     * ajaran itu (pelanggaran dan prestasi terpisah), mengisi total dan
     * tahap, lalu menyimpannya. Harus dipanggil di dalam transaksi yang
     * memegang kunci ringkasan. Penjumlahan memakai pembacaan terkunci
     * supaya selalu melihat data terkini walaupun ada transaksi di luar.
     * Sesudahnya tindak lanjut tahap disesuaikan lewat TahapanPoin, di
     * transaksi dan kunci yang sama.
     */
    private function perbaruiRingkasan(Siswa|int $siswa, TahunAjaran|int $tahunAjaran): RingkasanPoin
    {
        $siswaId = $siswa instanceof Siswa ? (int) $siswa->getKey() : $siswa;
        $tahunAjaranId = $tahunAjaran instanceof TahunAjaran ? (int) $tahunAjaran->getKey() : $tahunAjaran;

        $jumlahPerJenis = CatatanPoin::query()
            ->select('jenis', DB::raw('sum(poin) as total'))
            ->where('siswa_id', $siswaId)
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->whereNull('dibatalkan_pada')
            ->groupBy('jenis')
            ->lockForUpdate()
            ->get();

        $totalPelanggaran = (int) $jumlahPerJenis->firstWhere('jenis', JenisPoin::Pelanggaran)?->getAttribute('total');
        $totalPrestasi = (int) $jumlahPerJenis->firstWhere('jenis', JenisPoin::Prestasi)?->getAttribute('total');

        $ringkasan = RingkasanPoin::query()
            ->where('siswa_id', $siswaId)
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->firstOrFail();
        $ringkasan->update([
            'total_pelanggaran' => $totalPelanggaran,
            'total_prestasi' => $totalPrestasi,
            'tahap' => TahapPoin::untukTotal($totalPelanggaran),
        ]);
        $this->tahapanPoin->sesuaikan($siswaId, $tahunAjaranId, $totalPelanggaran);

        return $ringkasan;
    }

    /**
     * Log aktivitas di dalam transaksi yang sama. Catatan rahasia hanya
     * meninggalkan fakta adanya catatan rahasia: properti ['rahasia' =>
     * true], subjek siswa, pencatat, dan waktu, dengan event dan deskripsi
     * generik (tanpa poin, aturan, id catatan, tahun ajaran, jenis, maupun
     * alasan). Catatan otomatis dicatat tanpa pelaku ($pelaku null, sistem)
     * dan propertinya memuat pemicu dan tanggal.
     */
    private function catatLog(?User $pelaku, CatatanPoin $catatan, AturanPoin $aturan, string $event, string $deskripsi, ?string $alasanBatal): void
    {
        if ($catatan->rahasia) {
            $dibatalkan = in_array($event, ['catatan_dibatalkan', 'poin_otomatis_dibatalkan'], true);
            $log = activity(self::LOG_NAME);

            if ($pelaku !== null) {
                $log->causedBy($pelaku);
            }

            $log->performedOn($catatan->siswa)
                ->event($dibatalkan ? 'catatan_rahasia_dibatalkan' : 'catatan_rahasia_dicatat')
                ->withProperties(['rahasia' => true])
                ->log($dibatalkan ? 'Catatan poin rahasia dibatalkan' : 'Catatan poin rahasia dicatat');

            return;
        }

        $properti = [
            'catatan_poin_id' => $catatan->getKey(),
            'siswa_id' => $catatan->siswa_id,
            'tahun_ajaran_id' => $catatan->tahun_ajaran_id,
            'poin' => $catatan->poin,
            'rahasia' => false,
            'kode' => $aturan->kode,
        ];

        if ($catatan->pemicu !== null) {
            $properti['pemicu'] = $catatan->pemicu->value;
            $properti['tanggal'] = $catatan->tanggal->toDateString();
        }

        if ($alasanBatal !== null) {
            $properti['alasan_batal'] = $alasanBatal;
        }

        $log = activity(self::LOG_NAME);

        if ($pelaku !== null) {
            $log->causedBy($pelaku);
        }

        $log->performedOn($catatan->siswa)
            ->event($event)
            ->withProperties($properti)
            ->log($deskripsi);
    }
}
