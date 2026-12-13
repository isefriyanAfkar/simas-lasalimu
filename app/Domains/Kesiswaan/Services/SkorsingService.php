<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Events\SkorsingBerubah;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis skorsing_siswa. BK menjatuhkan skorsing (catat) dan
 * membatalkannya (batal); skorsing tidak pernah diubah atau dihapus.
 *
 * Hak: hanya guru BK (PetugasKesiswaan::akunAdalahBk); yang lain ditolak
 * dengan AuthorizationException, tidak bergantung pada layar.
 *
 * Kunci: catat dan batal berjalan dalam DB::transaction dan lebih dulu
 * mengunci baris ringkasan_poin siswa untuk tahun ajaran skorsing itu
 * (PoinService::kunciRingkasan), kunci yang sama dengan penulisan poin dan
 * tindak lanjut, lalu memeriksa tumpang tindih dengan lockForUpdate. Dua
 * skorsing bersamaan untuk siswa yang sama jadi berurutan.
 *
 * Aturan: catat dan batal hanya untuk tahun ajaran AKTIF (dibaca lewat
 * PeriodeAkademik::tahunAjaranAktif; tanpa tahun ajaran aktif ditolak).
 * Kedua tanggal harus berada di dalam rentang tahun ajaran aktif itu, bukan
 * di dalam semester, jadi skorsing boleh melintasi jeda antarsemester dan
 * ujungnya boleh jatuh di jeda; tanggal lampau dan masa depan di tahun
 * ajaran itu boleh. Rombel yang disalin adalah rombel siswa di tahun ajaran
 * itu dan dipakai lagi saat pembatalan memulihkan alpa gerbang; dasar
 * tindak lanjut, kalau diisi, harus tahap 80 milik siswa yang sama di
 * tahun ajaran yang sama dan belum gugur; alasan batal paling banyak 500
 * karakter; skorsing aktif (belum dibatalkan) siswa yang
 * sama tidak boleh beririsan, tetapi berdampingan (selesai H, mulai H+1)
 * boleh.
 *
 * Log aktivitas ('kesiswaan', subjek siswa, pelaku) hanya memuat id
 * skorsing, siswa, dan rentang tanggal. Catatan dan alasan batal adalah
 * teks bebas BK dan tidak masuk log. Event SkorsingBerubah terpancar
 * setelah commit.
 *
 * Percobaan ulang: transaksi catat dan batal dijalankan dengan attempts 3,
 * jadi yang digagalkan deadlock (1213), lock wait timeout (1205), atau 1020
 * diulang dari awal (hanya bila Service ini dipanggil tanpa transaksi
 * luar; di dalam transaksi luar Laravel melempar DeadlockException ke
 * transaksi terluar). Aman diulang: semua pembacaan dan kunci ada di dalam
 * closure, log aktivitas ikut di-rollback, dan event ShouldDispatchAfterCommit
 * milik percobaan yang gagal dibuang, jadi tiap efek hanya terjadi sekali
 * pada percobaan yang commit.
 */
class SkorsingService
{
    public const string LOG_NAME = PoinService::LOG_NAME;

    public const int BATAS_ALASAN_BATAL = 500;

    private const int ATTEMPTS = 3;

    public function __construct(
        private PoinService $poinService,
        private PetugasKesiswaan $petugasKesiswaan,
        private PeriodeAkademik $periodeAkademik,
        private RombelSiswa $rombelSiswa,
        private WaktuSekolah $waktuSekolah,
        private PenutupanPresensiService $penutupanPresensi,
        private PenutupanJurnalService $penutupanJurnal,
    ) {}

    /**
     * Menjatuhkan skorsing. $data: siswa_id (wajib), tanggal_mulai dan
     * tanggal_selesai (Y-m-d, wajib), tindak_lanjut_poin_id (boleh kosong),
     * catatan (boleh kosong, paling banyak 2000 karakter).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function catat(User $pelaku, array $data): SkorsingSiswa
    {
        $this->pastikanBk($pelaku);

        $siswa = $this->siswa($data['siswa_id'] ?? null);
        $mulai = $this->tanggal($data['tanggal_mulai'] ?? null, 'tanggal_mulai');
        $selesai = $this->tanggal($data['tanggal_selesai'] ?? null, 'tanggal_selesai');

        if ($selesai < $mulai) {
            throw ValidationException::withMessages(['tanggal_selesai' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.']);
        }

        $tahunAjaran = $this->periodeAkademik->tahunAjaranAktif()
            ?? throw ValidationException::withMessages(['tanggal_mulai' => 'Skorsing hanya bisa dicatat untuk tahun ajaran aktif, dan sekarang tidak ada tahun ajaran aktif.']);
        $tahunAjaranId = (int) $tahunAjaran->getKey();

        foreach (['tanggal_mulai' => $mulai, 'tanggal_selesai' => $selesai] as $field => $tanggal) {
            if ($tanggal < $tahunAjaran->tanggal_mulai->toDateString() || $tanggal > $tahunAjaran->tanggal_selesai->toDateString()) {
                throw ValidationException::withMessages([$field => 'Skorsing hanya bisa dicatat untuk tahun ajaran aktif ('.$tahunAjaran->nama.'); tanggal ini di luar tahun ajaran itu.']);
            }
        }

        $dasarId = $this->idOpsional($data['tindak_lanjut_poin_id'] ?? null);
        $catatan = $this->catatan($data['catatan'] ?? null);

        return DB::transaction(function () use ($pelaku, $siswa, $mulai, $selesai, $tahunAjaranId, $dasarId, $catatan): SkorsingSiswa {
            $this->poinService->kunciRingkasan($siswa, $tahunAjaranId);
            $this->kunciPresensi($siswa->getKey(), $mulai, $selesai);

            $rombel = $this->rombelSiswa->rombelDi($siswa, $tahunAjaranId)
                ?? throw ValidationException::withMessages(['siswa_id' => 'Siswa ini belum punya rombel di tahun ajaran skorsing itu.']);

            if ($dasarId !== null) {
                $this->pastikanDasarSah($dasarId, $siswa, $tahunAjaranId);
            }

            $beririsan = SkorsingSiswa::query()
                ->where('siswa_id', $siswa->getKey())
                ->whereNull('dibatalkan_pada')
                ->where('tanggal_mulai', '<=', $selesai)
                ->where('tanggal_selesai', '>=', $mulai)
                ->lockForUpdate()
                ->exists();

            if ($beririsan) {
                throw ValidationException::withMessages(['tanggal_mulai' => 'Siswa ini sudah punya skorsing aktif yang tanggalnya beririsan. Batalkan dulu skorsing yang lama kalau perlu diganti.']);
            }

            $skorsing = SkorsingSiswa::query()->create([
                'siswa_id' => $siswa->getKey(),
                'tahun_ajaran_id' => $tahunAjaranId,
                'rombel_id' => $rombel->getKey(),
                'tanggal_mulai' => $mulai,
                'tanggal_selesai' => $selesai,
                'tindak_lanjut_poin_id' => $dasarId,
                'catatan' => $catatan,
                'dicatat_oleh' => $pelaku->getKey(),
            ]);

            $this->sesuaikanPresensi($skorsing, $siswa->getKey(), $mulai, $selesai);
            $this->catatLog($pelaku, $siswa, $skorsing, 'skorsing_dicatat', 'Skorsing siswa dicatat');
            event(new SkorsingBerubah($siswa->getKey(), $mulai, $selesai));

            return $skorsing;
        }, self::ATTEMPTS);
    }

    /**
     * Membatalkan skorsing dengan alasan wajib. Skorsing dibaca ulang di
     * bawah kunci, jadi dua pembatalan bersamaan tidak bisa lolos keduanya
     * dan model usang tidak menipu.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function batal(User $pelaku, SkorsingSiswa|int $skorsing, string $alasan): SkorsingSiswa
    {
        $this->pastikanBk($pelaku);

        $teksAlasan = trim($alasan);

        if ($teksAlasan === '') {
            throw ValidationException::withMessages(['alasan' => 'Alasan pembatalan wajib diisi.']);
        }

        if (mb_strlen($teksAlasan) > self::BATAS_ALASAN_BATAL) {
            throw ValidationException::withMessages(['alasan' => 'Alasan pembatalan terlalu panjang (paling banyak '.self::BATAS_ALASAN_BATAL.' karakter).']);
        }

        $id = $skorsing instanceof SkorsingSiswa ? (int) $skorsing->getKey() : $skorsing;

        $awal = SkorsingSiswa::query()->findOrFail($id);

        $tahunAjaranAktifId = $this->periodeAkademik->tahunAjaranAktif()?->getKey();

        if ($tahunAjaranAktifId === null || (int) $awal->tahun_ajaran_id !== (int) $tahunAjaranAktifId) {
            throw ValidationException::withMessages(['alasan' => 'Skorsing hanya bisa dibatalkan untuk tahun ajaran aktif; skorsing ini milik tahun ajaran lain atau sekarang tidak ada tahun ajaran aktif.']);
        }

        $mulai = $awal->tanggal_mulai->toDateString();
        $selesai = $awal->tanggal_selesai->toDateString();

        return DB::transaction(function () use ($pelaku, $id, $teksAlasan, $awal, $mulai, $selesai): SkorsingSiswa {
            $this->poinService->kunciRingkasan($awal->siswa_id, $awal->tahun_ajaran_id);
            $this->kunciPresensi((int) $awal->siswa_id, $mulai, $selesai);

            $terkini = SkorsingSiswa::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($terkini->dibatalkan()) {
                throw ValidationException::withMessages(['alasan' => 'Skorsing ini sudah dibatalkan.']);
            }

            $terkini->update([
                'dibatalkan_pada' => $this->waktuSekolah->sekarang(),
                'dibatalkan_oleh' => $pelaku->getKey(),
                'alasan_batal' => $teksAlasan,
            ]);

            $this->sesuaikanPresensi($terkini, (int) $terkini->siswa_id, $mulai, $selesai);

            $siswa = Siswa::query()->findOrFail($terkini->siswa_id);
            $this->catatLog($pelaku, $siswa, $terkini, 'skorsing_dibatalkan', 'Skorsing siswa dibatalkan');
            event(new SkorsingBerubah($terkini->siswa_id, $terkini->tanggal_mulai->toDateString(), $terkini->tanggal_selesai->toDateString()));

            return $terkini;
        }, self::ATTEMPTS);
    }

    /**
     * Langkah pertama sesudah kunci ringkasan, SEBELUM pembacaan biasa dan
     * SEBELUM kunci apa pun di skorsing_siswa: menunggu penutupan gerbang dan
     * jurnal serta penulisan jurnal yang sedang berjalan untuk rentang itu.
     * Urutan ini yang menjaga tanpa deadlock: penutupan membaca skorsing
     * dengan kunci bersama sesudah menyisipkan barisnya, jadi skorsing tidak
     * boleh memegang kunci di skorsing_siswa sambil menunggu penutupan.
     * Pembacaan biasa baru sesudahnya, supaya snapshot transaksi terbentuk
     * setelah semua penulis presensi di rentang itu selesai.
     */
    private function kunciPresensi(int $siswaId, string $mulai, string $selesai): void
    {
        $this->penutupanPresensi->kunciUntukSkorsing($siswaId, $mulai, $selesai);
        $this->penutupanJurnal->kunciUntukSkorsing($siswaId, $mulai, $selesai);
    }

    /**
     * Menyesuaikan hari yang sudah ditutup dan kehadiran kelas dengan
     * skorsing yang baru ditulis atau dibatalkan (rentang skorsing itu
     * saja; hari milik skorsing lain tetap diskors menurut kontrak).
     * Gerbang lebih dulu, karena kehadiran kelas sesudah pembatalan dihitung
     * dari catatan gerbang.
     */
    private function sesuaikanPresensi(SkorsingSiswa $penyebab, int $siswaId, string $mulai, string $selesai): void
    {
        $this->penutupanPresensi->sesuaikanSkorsing($penyebab, $siswaId, $mulai, $selesai, (int) $penyebab->rombel_id);
        $this->penutupanJurnal->sesuaikanSkorsing($penyebab, $siswaId, $mulai, $selesai);
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanBk(User $pelaku): void
    {
        if (! $this->petugasKesiswaan->akunAdalahBk($pelaku)) {
            throw new AuthorizationException('Hanya guru BK yang boleh mengelola skorsing.');
        }
    }

    /**
     * @throws ValidationException
     */
    private function siswa(mixed $id): Siswa
    {
        $nilai = is_int($id) || is_string($id) ? filter_var($id, FILTER_VALIDATE_INT) : false;

        return ($nilai === false ? null : Siswa::query()->find($nilai))
            ?? throw ValidationException::withMessages(['siswa_id' => 'Siswa tidak ditemukan.']);
    }

    /**
     * @throws ValidationException
     */
    private function tanggal(mixed $tanggal, string $field): string
    {
        if (is_string($tanggal) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) === 1) {
            $terurai = CarbonImmutable::createFromFormat('Y-m-d', $tanggal);

            if ($terurai?->format('Y-m-d') === $tanggal) {
                return $tanggal;
            }
        }

        throw ValidationException::withMessages([$field => 'Tanggal wajib diisi dengan tanggal yang valid.']);
    }

    /**
     * @throws ValidationException
     */
    private function idOpsional(mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }

        $nilai = is_int($id) || is_string($id) ? filter_var($id, FILTER_VALIDATE_INT) : false;

        if ($nilai === false) {
            throw ValidationException::withMessages(['tindak_lanjut_poin_id' => 'Dasar tindak lanjut tidak valid.']);
        }

        return $nilai;
    }

    /**
     * @throws ValidationException
     */
    private function catatan(mixed $nilai): ?string
    {
        $teks = is_string($nilai) ? trim($nilai) : '';

        if ($teks === '') {
            return null;
        }

        if (mb_strlen($teks) > 2000) {
            throw ValidationException::withMessages(['catatan' => 'Catatan terlalu panjang (paling banyak 2000 karakter).']);
        }

        return $teks;
    }

    /**
     * @throws ValidationException
     */
    private function pastikanDasarSah(int $dasarId, Siswa $siswa, int $tahunAjaranId): void
    {
        $dasar = TindakLanjutPoin::query()->find($dasarId);

        if ($dasar === null
            || $dasar->siswa_id !== $siswa->getKey()
            || $dasar->tahap !== TahapPoin::Tahap80
            || $dasar->tahun_ajaran_id !== $tahunAjaranId) {
            throw ValidationException::withMessages(['tindak_lanjut_poin_id' => 'Dasar skorsing harus tindak lanjut tahap 80 milik siswa ini di tahun ajaran yang sama.']);
        }

        if ($dasar->status === StatusTindakLanjut::Gugur) {
            throw ValidationException::withMessages(['tindak_lanjut_poin_id' => 'Tindak lanjut tahap 80 ini sudah gugur dan tidak bisa menjadi dasar skorsing.']);
        }
    }

    private function catatLog(User $pelaku, Siswa $siswa, SkorsingSiswa $skorsing, string $event, string $deskripsi): void
    {
        activity(self::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($siswa)
            ->event($event)
            ->withProperties([
                'skorsing_id' => $skorsing->getKey(),
                'siswa_id' => $skorsing->siswa_id,
                'tanggal_mulai' => $skorsing->tanggal_mulai->toDateString(),
                'tanggal_selesai' => $skorsing->tanggal_selesai->toDateString(),
            ])
            ->log($deskripsi);
    }
}
