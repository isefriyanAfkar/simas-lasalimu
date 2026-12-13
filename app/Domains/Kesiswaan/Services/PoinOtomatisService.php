<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Attendance\Services\RekapPresensiKelas;
use App\Domains\Attendance\Services\SkorsingPresensi;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\People\Models\Siswa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Memutuskan catatan poin otomatis apa yang SEHARUSNYA ada untuk seorang
 * siswa pada satu tanggal, berdasarkan presensi gerbang dan kehadiran kelas
 * hari itu, lalu menyerahkan penulisannya ke PoinService::sinkronOtomatis
 * (satu transaksi, satu kunci ringkasan). Service ini sendiri tidak menulis
 * apa pun.
 *
 * Aturan pemicu (pemicuYangBerlaku):
 * - alpa: status presensi gerbang hari itu alpa (rombel dari presensi,
 *   cadangan lihat rombelCadangan). Siswa tanpa baris presensi gerbang
 *   tidak pernah dapat poin alpa: alpa dicatat sistem sebagai baris
 *   presensi_harian berstatus alpa lewat penutupan harian;
 * - terlambat: menit_terlambat lebih dari 0, apa pun sumber presensinya.
 *   Keputusan pengguna 2026-12-13: terlambat dari presensi manual dan
 *   koreksi (bukan hanya kios) DITERIMA dan tetap menghasilkan poin;
 * - bolos: ada pertemuan berstatus bolos di kehadiran kelas hari itu
 *   (RekapPresensiKelas::bolosSiswaPada, rombel dari kehadiran kelas).
 *   Satu catatan per hari; jumlah blok disimpan di catatan, dan poinnya
 *   min(BATAS_BOLOS_HARIAN, bobot aturan bolos x jumlah blok). Kalau
 *   jumlah blok berubah, catatan lama dibatalkan dan dibuat yang baru
 *   dengan bobot aturan saat itu.
 *
 * Hitung ulang bersifat idempoten dan berlaku untuk koreksi: catatan
 * otomatis yang masih benar dibiarkan (bobot lama tetap), yang tidak lagi
 * benar dibatalkan ("koreksi presensi"), yang belum ada dibuat. Rombel
 * catatan adalah rombel saat kejadian yang tersimpan di catatan sumbernya,
 * bukan rombel siswa sekarang. Tanggal sesudah hari ini dan tanggal di luar
 * semester mana pun tidak diproses.
 *
 * Poin otomatis hanya berlaku mulai PengaturanPresensi::poin_mulai_berlaku;
 * selama pengaturan itu kosong tidak ada poin otomatis sama sekali, jadi
 * pemasangan tidak menghasilkan poin mendadak. Catatan aktif pada tanggal
 * di luar masa berlaku dibatalkan dengan alasan "di luar masa berlaku poin
 * otomatis" (bukan "koreksi presensi").
 */
class PoinOtomatisService
{
    /**
     * Batas poin bolos per siswa per hari.
     */
    public const int BATAS_BOLOS_HARIAN = 5;

    public function __construct(
        private PresensiGerbang $presensiGerbang,
        private RekapPresensiKelas $rekapPresensiKelas,
        private RombelSiswa $rombelSiswa,
        private PeriodeAkademik $periodeAkademik,
        private PoinService $poinService,
        private WaktuSekolah $waktuSekolah,
        private SkorsingPresensi $skorsingPresensi,
    ) {}

    /**
     * Menyamakan catatan poin otomatis siswa pada $tanggal (Y-m-d) dengan
     * presensi saat ini. Tidak berbuat apa-apa (dan tidak membuat baris
     * ringkasan) kalau tidak ada pemicu dan tidak ada catatan otomatis
     * aktif. Presensi dibaca ulang setelah kunci ringkasan diperoleh, jadi
     * dua hitung ulang bersamaan untuk siswa yang sama berurutan dan yang
     * terakhir selalu memakai presensi terkini.
     *
     * Hari skorsing: pada tanggal siswa diskors (dibaca lewat kontrak
     * SkorsingPresensi::diskorsPada, bukan dari tabelnya) tidak ada pemicu
     * sama sekali (alpa, terlambat termasuk dari tap kios, dan bolos), dan
     * catatan otomatis aktif hari itu dibatalkan dengan
     * PoinService::ALASAN_SKORSING. Masa berlaku diperiksa lebih dulu: di
     * luar masa berlaku tetap alasan masa berlaku. Skorsing dibaca ulang
     * di dalam transaksi, di bawah kunci ringkasan yang sama dengan
     * penulis skorsing.
     *
     * Masa berlaku: pada tanggal sebelum poin_mulai_berlaku, atau selama
     * pengaturan itu kosong, tidak ada pemicu yang berlaku. Tanpa catatan
     * aktif tidak ada yang dikerjakan (tanpa kunci); catatan otomatis aktif
     * yang ada dibatalkan dengan PoinService::ALASAN_DI_LUAR_MASA_BERLAKU.
     *
     * $mulaiBerlaku (Y-m-d) menggantikan pengaturan hanya untuk pemanggilan
     * ini, tanpa mengubah pengaturan; dipakai perintah hitung ulang untuk
     * membatalkan catatan sebelum tanggal poin otomatis dimajukan. Pemanggil
     * bertanggung jawab memastikan tanggal itu tidak lebih awal dari
     * pengaturan. Mengembalikan banyak catatan otomatis yang dibatalkan.
     */
    public function hitungUlang(int $siswaId, string $tanggal, ?string $mulaiBerlaku = null): int
    {
        if ($tanggal > $this->waktuSekolah->hariIni()) {
            return 0;
        }

        $semester = $this->periodeAkademik->semesterPada($tanggal);

        if ($semester === null) {
            return 0;
        }

        $berlaku = $this->berlakuPada($tanggal, $mulaiBerlaku ?? $this->mulaiBerlaku());
        ['pemicu' => $pemicuAwal] = $this->keputusan($siswaId, $tanggal, $semester, $berlaku, false);

        if ($pemicuAwal === [] && ! $this->poinService->adaCatatanOtomatisAktif($siswaId, $tanggal)) {
            return 0;
        }

        return DB::transaction(function () use ($siswaId, $tanggal, $semester, $berlaku): int {
            $this->poinService->kunciRingkasan($siswaId, (int) $semester->tahun_ajaran_id);
            ['pemicu' => $pemicu, 'alasan' => $alasanBatal] = $this->keputusan($siswaId, $tanggal, $semester, $berlaku, true);

            return $this->poinService->sinkronOtomatis($siswaId, $tanggal, $semester, $pemicu, $alasanBatal);
        });
    }

    /**
     * Pemicu yang seharusnya ada dan alasan batal bagi catatan yang tidak
     * lagi benar: di luar masa berlaku dan hari skorsing tanpa pemicu,
     * selebihnya dari presensi.
     *
     * @return array{pemicu: array<string, array{rombel_id: int|null, jumlah_blok: int|null, batas_poin: int|null}>, alasan: string}
     */
    private function keputusan(int $siswaId, string $tanggal, Semester $semester, bool $berlaku, bool $peringatkan): array
    {
        if (! $berlaku) {
            return ['pemicu' => [], 'alasan' => PoinService::ALASAN_DI_LUAR_MASA_BERLAKU];
        }

        if ($this->skorsingPresensi->diskorsPada($siswaId, $tanggal)) {
            return ['pemicu' => [], 'alasan' => PoinService::ALASAN_SKORSING];
        }

        return ['pemicu' => $this->pemicuYangBerlaku($siswaId, $tanggal, $semester, $peringatkan), 'alasan' => PoinService::ALASAN_KOREKSI_PRESENSI];
    }

    /**
     * Tanggal pertama (Y-m-d) poin otomatis berlaku menurut Pengaturan
     * Presensi, atau null kalau poin otomatis belum berlaku sama sekali.
     */
    public function mulaiBerlaku(): ?string
    {
        return app(PengaturanPresensi::class)->poin_mulai_berlaku;
    }

    /**
     * Siswa yang perlu dihitung ulang pada satu tanggal, urut siswa_id dan
     * tanpa ganda: yang punya catatan presensi gerbang alpa atau terlambat,
     * yang punya kehadiran kelas bolos, dan yang punya catatan otomatis
     * aktif (supaya yang presensinya sudah dikoreksi atau yang kini di luar
     * masa berlaku ikut dibatalkan). Hanya membaca, lewat pembaca masing-
     * masing modul.
     *
     * @return list<int>
     */
    public function siswaYangPerluDihitung(string $tanggal): array
    {
        $gabungan = array_unique([
            ...$this->presensiGerbang->siswaAlpaAtauTerlambatPada($tanggal),
            ...$this->rekapPresensiKelas->siswaBolosPada($tanggal),
            ...$this->poinService->siswaDenganCatatanOtomatisAktifPada($tanggal),
        ]);
        sort($gabungan);

        return $gabungan;
    }

    private function berlakuPada(string $tanggal, ?string $mulai): bool
    {
        return $mulai !== null && $tanggal >= $mulai;
    }

    /**
     * @return array<string, array{rombel_id: int|null, jumlah_blok: int|null, batas_poin: int|null}> nilai PemicuPoin => rincian
     */
    private function pemicuYangBerlaku(int $siswaId, string $tanggal, Semester $semester, bool $peringatkan = false): array
    {
        $pemicu = [];
        $presensi = $this->presensiGerbang->statusSiswaPada($tanggal, [$siswaId])[$siswaId] ?? null;
        $gerbang = [];

        if ($presensi !== null && $presensi['status'] === StatusPresensi::Alpa) {
            $gerbang[] = PemicuPoin::Alpa;
        }

        if ($presensi !== null && ($presensi['menit_terlambat'] ?? 0) > 0) {
            $gerbang[] = PemicuPoin::Terlambat;
        }

        if ($presensi !== null && $gerbang !== []) {
            $rombelId = $presensi['rombel_id'] ?? $this->rombelCadangan($siswaId, $tanggal, $semester, $peringatkan);

            foreach ($gerbang as $satu) {
                $pemicu[$satu->value] = ['rombel_id' => $rombelId, 'jumlah_blok' => null, 'batas_poin' => null];
            }
        }

        $bolos = $this->rekapPresensiKelas->bolosSiswaPada($tanggal, $siswaId);

        if ($bolos['jumlah_blok'] > 0) {
            $pemicu[PemicuPoin::Bolos->value] = ['rombel_id' => $bolos['rombel_id'], 'jumlah_blok' => $bolos['jumlah_blok'], 'batas_poin' => self::BATAS_BOLOS_HARIAN];
        }

        return $pemicu;
    }

    /**
     * Rombel saat kejadian bila catatan presensi gerbang tidak menyimpan
     * rombel_id (kolomnya nullable), berurutan: (a) rombel di kehadiran kelas
     * siswa itu pada tanggal itu (RekapPresensiKelas::rombelSiswaPada);
     * (b) rombel penempatan siswa di tahun ajaran semester tanggal itu
     * (RombelSiswa::rombelDi, bukan tahun ajaran aktif sekarang). penempatan_rombel
     * tidak punya riwayat tanggal (satu baris per siswa per tahun ajaran),
     * jadi (b) adalah rombel tahun ajaran itu menurut penempatan terkini.
     * Kalau keduanya tidak ada, catatan dilewati dan peringatan ditulis ke
     * log aplikasi (hanya id), kecuali $peringatkan false (pra-cek, supaya
     * peringatan tidak ganda).
     */
    private function rombelCadangan(int $siswaId, string $tanggal, Semester $semester, bool $peringatkan): ?int
    {
        $rombelId = $this->rekapPresensiKelas->rombelSiswaPada($tanggal, $siswaId);

        if ($rombelId !== null) {
            return $rombelId;
        }

        $siswa = Siswa::query()->find($siswaId);
        $rombel = $siswa === null ? null : $this->rombelSiswa->rombelDi($siswa, (int) $semester->tahun_ajaran_id);

        if ($rombel === null) {
            if ($peringatkan) {
                Log::warning('Poin otomatis dilewati: rombel siswa tidak ditemukan.', ['siswa_id' => $siswaId, 'tanggal' => $tanggal]);
            }

            return null;
        }

        return (int) $rombel->getKey();
    }
}
