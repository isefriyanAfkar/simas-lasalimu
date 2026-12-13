<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Events\PresensiDihapus;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Closing attendance days (simas:tutup-presensi, every 15 minutes). The only
 * writer of absences (alpa) besides a petugas's correction.
 *
 * A day of a group is due when it is not closed yet (penutupan_presensi),
 * not before PengaturanPresensi::mulai_berlaku (nothing is closed while it
 * is empty), and either before today, or today after the minute of its
 * leaving limit (JadwalPresensi). So days missed while the cron was down
 * are caught up, oldest first.
 *
 * Closing one day of one group, in one transaction:
 * - its penutupan_presensi row is inserted first; the unique (date, group)
 *   row makes a second run, even at the same moment, skip the day
 * - a holiday or a day without school is only recorded as closed: it never
 *   gives an absence, also when the holiday is deleted later
 * - everyone expected without a record of that day becomes alpa (sumber
 *   otomatis): active students placed in the active school year
 *   (RombelSiswa), with the date inside that school year and not before
 *   their tanggal_masuk; active staff whose own days include that day
 *   (HariWajibPtkService). The insert ignores rows that exist meanwhile
 *   (a manual entry at the same moment), so it never overwrites one
 * - siswa yang diskors pada tanggal itu (kontrak SkorsingPresensi) tidak
 *   diharapkan: tidak dibuatkan alpa, dan tidak ada status baru yang
 *   disimpan untuk skorsing; kelompok PTK tidak berubah. Urutannya
 *   penting: baris penutupan disisipkan lebih dulu, lalu skorsing dibaca
 *   dengan kunci bersama (bacaan terkunci kontrak) di transaksi yang sama.
 *   Inilah dasar anti-balapan: skorsing yang ditulis bersamaan sudah
 *   terkomit sebelumnya (dan terbaca di sini) atau menunggu transaksi ini
 *   lalu menyesuaikan sendiri hari yang sudah ditutup (sisi
 *   SkorsingService menyusul)
 * - a hadir record without a leaving time gets the note "Tidak scan
 *   pulang."; its status stays hadir. Bolos is never set here
 * - every new absence is announced with PresensiTercatat (alpa) after the
 *   commit
 * The status used is the one at closing time, not on the date caught up.
 *
 * A holiday or a time exception changed later for a closed day is brought in
 * line by sesuaikanHariTertutup.
 * Students, staff and placements are read without locks, and no identity
 * lock is taken.
 */
class PenutupanPresensiService
{
    public const string CATATAN_TANPA_PULANG = 'Tidak scan pulang.';

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private JadwalPresensi $jadwalPresensi,
        private RombelSiswa $rombelSiswa,
        private PeriodeAkademik $periodeAkademik,
        private HariWajibPtkService $hariWajibPtk,
        private SkorsingPresensi $skorsingPresensi,
    ) {}

    /**
     * Close every due day; returns what was closed, oldest first.
     *
     * @return list<array{tanggal: string, kelompok: string, hari_sekolah: bool, alpa: int, tanpa_pulang: int}>
     */
    public function jalankan(): array
    {
        $mulaiBerlaku = app(PengaturanPresensi::class)->mulai_berlaku;

        if ($mulaiBerlaku === null) {
            return [];
        }

        $sekarang = $this->waktuSekolah->sekarang();
        $hariIni = $sekarang->toDateString();
        $sudah = PenutupanPresensi::query()
            ->where('tanggal', '>=', $mulaiBerlaku)
            ->get(['tanggal', 'kelompok'])
            ->map(fn (PenutupanPresensi $baris): string => $baris->tanggal->toDateString().' '.$baris->kelompok->value)
            ->flip();
        $hasil = [];

        for ($tanggal = CarbonImmutable::parse($mulaiBerlaku); $tanggal->toDateString() <= $hariIni; $tanggal = $tanggal->addDay()) {
            foreach (KelompokPresensi::cases() as $kelompok) {
                $hari = $tanggal->toDateString();

                if ($sudah->has("{$hari} {$kelompok->value}")) {
                    continue;
                }

                $jadwal = $this->jadwalPresensi->untuk($kelompok, $hari);

                if (! $this->jadwalPresensi->sudahSelesai($jadwal)) {
                    continue;
                }

                $tertutup = $this->tutup($kelompok, $hari);

                if ($tertutup !== null) {
                    $hasil[] = $tertutup;
                }
            }
        }

        return $hasil;
    }

    /**
     * Called by the holiday and time exception services inside their own
     * transaction, after the change is written, with every date and group it
     * touched (before and after the change). For each of those days already
     * closed, compares the closing with the schedule now (JadwalPresensi):
     * - closed as a school day and now without school (a holiday added, an
     *   exception of a weekend removed): the automatic absences of that day
     *   and group are deleted, the closing becomes a day without school, and
     *   the deletion is logged (log "presensi", event alpa_otomatis_dihapus)
     *   on $penyebab. Absences entered manually or by correction, and every
     *   other record, stay
     * - closed without school and now a school day (a holiday deleted or
     *   shortened, an exception for a closed weekend): the change stands and
     *   the day stays closed without school, so nobody becomes absent
     *   afterwards; it is logged (event hari_tertutup_dibuka) on $penyebab.
     *   A petugas enters whoever came through presensi manual, which the
     *   date now allows
     *
     * @param  list<string>  $tanggal  Y-m-d
     * @param  list<KelompokPresensi>  $kelompok
     */
    public function sesuaikanHariTertutup(Model $penyebab, array $tanggal, array $kelompok): void
    {
        if ($tanggal === [] || $kelompok === []) {
            return;
        }

        DB::transaction(function () use ($penyebab, $tanggal, $kelompok): void {
            $tertutup = PenutupanPresensi::query()
                ->whereIn('tanggal', array_values(array_unique($tanggal)))
                ->whereIn('kelompok', array_map(fn (KelompokPresensi $satu): string => $satu->value, $kelompok))
                ->orderBy('tanggal')
                ->orderByDesc('kelompok')
                ->lockForUpdate()
                ->get();

            foreach ($tertutup as $hari) {
                $tanggalHari = $hari->tanggal->toDateString();
                $hariSekolah = $this->jadwalPresensi->untuk($hari->kelompok, $tanggalHari)->hariSekolah();

                if (! $hari->hari_sekolah && $hariSekolah && ! $this->sudahDibuka($hari)) {
                    activity('presensi')
                        ->performedOn($penyebab)
                        ->event(AksiPresensi::HariTertutupDibuka->value)
                        ->withProperties(['tanggal' => $tanggalHari, 'kelompok' => $hari->kelompok->value])
                        ->log(AksiPresensi::HariTertutupDibuka->label());
                }

                if ($hari->hari_sekolah && ! $hariSekolah) {
                    $this->hapusAlpaOtomatis($penyebab, $hari);
                }
            }
        });
    }

    /**
     * Whether "opened without automatic absences" is logged for that day and
     * group already; it is logged once, not again on every later change.
     */
    private function sudahDibuka(PenutupanPresensi $hari): bool
    {
        return Activity::query()
            ->where('log_name', 'presensi')
            ->where('event', AksiPresensi::HariTertutupDibuka->value)
            ->where('properties->tanggal', $hari->tanggal->toDateString())
            ->where('properties->kelompok', $hari->kelompok->value)
            ->exists();
    }

    /**
     * Menghapus alpa otomatis hari itu yang tidak ditunjuk scan. Kalau ada
     * baris siswa yang terhapus, PresensiDihapus dipancarkan sesudah commit;
     * untuk kelompok PTK tidak dipancarkan.
     */
    private function hapusAlpaOtomatis(Model $penyebab, PenutupanPresensi $hari): void
    {
        $tanggal = $hari->tanggal->toDateString();
        $alpa = PresensiHarian::query()
            ->where('tanggal', $tanggal)
            ->where('kelompok', $hari->kelompok->value)
            ->where('status', StatusPresensi::Alpa->value)
            ->where('sumber', SumberPresensi::Otomatis->value)
            ->select('id', 'siswa_id')
            ->selectRaw('exists (select 1 from scan_presensi where scan_presensi.presensi_harian_id = presensi_harian.id) as dipindai')
            ->orderBy('id')
            ->lockForUpdate()
            ->toBase()
            ->get();
        $ids = $alpa->filter(fn (object $baris): bool => ! (bool) $baris->dipindai)
            ->map(fn (object $baris): int => (int) $baris->id)
            ->values()
            ->all();

        $siswaId = $hari->kelompok === KelompokPresensi::Siswa
            ? $alpa->filter(fn (object $baris): bool => ! (bool) $baris->dipindai)
                ->map(fn (object $baris): int => (int) $baris->siswa_id)
                ->unique()
                ->sort()
                ->values()
                ->all()
            : [];

        PresensiHarian::query()->whereKey($ids)->delete();
        $hari->update(['hari_sekolah' => false, 'jumlah_alpa' => $alpa->count() - count($ids)]);

        if ($siswaId !== []) {
            PresensiDihapus::dispatch($tanggal, $siswaId);
        }

        if ($ids !== []) {
            activity('presensi')
                ->performedOn($penyebab)
                ->event(AksiPresensi::AlpaOtomatisDihapus->value)
                ->withProperties(['tanggal' => $tanggal, 'kelompok' => $hari->kelompok->value, 'jumlah' => count($ids), 'presensi_harian_id' => $ids])
                ->log(AksiPresensi::AlpaOtomatisDihapus->label());
        }
    }

    /**
     * Close one day of one group; null when another run closed it first.
     *
     * The closing row is inserted first and the schedule read after it, in
     * the same transaction: a holiday or exception saved meanwhile either
     * committed before (its locking read of penutupan_presensi made this
     * insert wait), so it is read here, or finds this row and is brought in
     * line by sesuaikanHariTertutup.
     *
     * @return array{tanggal: string, kelompok: string, hari_sekolah: bool, alpa: int, tanpa_pulang: int}|null
     */
    private function tutup(KelompokPresensi $kelompok, string $tanggal): ?array
    {
        return DB::transaction(function () use ($kelompok, $tanggal): ?array {
            $sekarang = $this->waktuSekolah->sekarang()->format('Y-m-d H:i:s');
            $baru = DB::table('penutupan_presensi')->insertOrIgnore([
                'tanggal' => $tanggal,
                'kelompok' => $kelompok->value,
                'hari_sekolah' => false,
                'ditutup_pada' => $sekarang,
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ]);

            if ($baru === 0) {
                return null;
            }

            $hariSekolah = $this->jadwalPresensi->untuk($kelompok, $tanggal)->hariSekolah();
            $alpa = 0;
            $tanpaPulang = 0;

            if ($hariSekolah) {
                $alpa = $this->catatAlpa($kelompok, $tanggal);
                $tanpaPulang = $this->catatTanpaPulang($kelompok, $tanggal);

                PenutupanPresensi::query()
                    ->where('tanggal', $tanggal)
                    ->where('kelompok', $kelompok->value)
                    ->update(['hari_sekolah' => true, 'jumlah_alpa' => $alpa, 'jumlah_tanpa_pulang' => $tanpaPulang]);
            }

            return ['tanggal' => $tanggal, 'kelompok' => $kelompok->value, 'hari_sekolah' => $hariSekolah, 'alpa' => $alpa, 'tanpa_pulang' => $tanpaPulang];
        });
    }

    private function catatAlpa(KelompokPresensi $kelompok, string $tanggal): int
    {
        $kolom = $kelompok === KelompokPresensi::Siswa ? 'siswa_id' : 'ptk_id';
        $diharapkan = $this->diharapkan($kelompok, $tanggal);

        if ($kelompok === KelompokPresensi::Siswa && $diharapkan !== []) {
            $diskors = $this->skorsingPresensi->siswaDiskorsPada($tanggal, array_keys($diharapkan));
            $diharapkan = array_diff_key($diharapkan, array_flip($diskors));
        }

        if ($diharapkan === []) {
            return 0;
        }

        $tercatat = PresensiHarian::query()
            ->where('tanggal', $tanggal)
            ->whereIn($kolom, array_keys($diharapkan))
            ->pluck($kolom)
            ->flip();
        $sekarang = $this->waktuSekolah->sekarang()->format('Y-m-d H:i:s');
        $baris = [];

        foreach ($diharapkan as $id => $rombelId) {
            if (! $tercatat->has($id)) {
                $baris[] = [
                    'kelompok' => $kelompok->value,
                    'siswa_id' => $kelompok === KelompokPresensi::Siswa ? $id : null,
                    'ptk_id' => $kelompok === KelompokPresensi::Ptk ? $id : null,
                    'tanggal' => $tanggal,
                    'status' => StatusPresensi::Alpa->value,
                    'sumber' => SumberPresensi::Otomatis->value,
                    'rombel_id' => $rombelId,
                    'created_at' => $sekarang,
                    'updated_at' => $sekarang,
                ];
            }
        }

        foreach (array_chunk($baris, 500) as $potongan) {
            DB::table('presensi_harian')->insertOrIgnore($potongan);
        }

        $ids = PresensiHarian::query()
            ->where('tanggal', $tanggal)
            ->where('kelompok', $kelompok->value)
            ->where('status', StatusPresensi::Alpa->value)
            ->where('sumber', SumberPresensi::Otomatis->value)
            ->whereIn($kolom, array_column($baris, $kolom))
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            PresensiTercatat::dispatch((int) $id, JenisKejadianPresensi::Alpa);
        }

        return $ids->count();
    }

    /**
     * The people expected on that date, as id => rombel id (null for staff).
     *
     * @return array<int, int|null>
     */
    private function diharapkan(KelompokPresensi $kelompok, string $tanggal): array
    {
        if ($kelompok === KelompokPresensi::Ptk) {
            return $this->hariWajibPtk->queryPtkWajib(Hari::dari($tanggal))
                ->pluck('ptk.id')
                ->mapWithKeys(fn (int $id): array => [$id => null])
                ->all();
        }

        $tahunAjaran = $this->periodeAkademik->tahunAjaranAktif();

        if ($tahunAjaran === null || $tanggal < $tahunAjaran->tanggal_mulai->toDateString() || $tanggal > $tahunAjaran->tanggal_selesai->toDateString()) {
            return [];
        }

        return $this->rombelSiswa->penempatanSiswaAktifTahunAjaranAktif()
            ->where(fn (Builder $query): Builder => $query->whereNull('siswa.tanggal_masuk')->orWhere('siswa.tanggal_masuk', '<=', $tanggal))
            ->get()
            ->mapWithKeys(fn (PenempatanRombel $penempatan): array => [(int) $penempatan->siswa_id => (int) $penempatan->rombel_id])
            ->all();
    }

    private function catatTanpaPulang(KelompokPresensi $kelompok, string $tanggal): int
    {
        $rekap = PresensiHarian::query()
            ->where('tanggal', $tanggal)
            ->where('kelompok', $kelompok->value)
            ->where('status', StatusPresensi::Hadir->value)
            ->whereNull('jam_pulang')
            ->lockForUpdate()
            ->get();

        foreach ($rekap as $satu) {
            $satu->update(['keterangan' => $satu->keterangan === null ? self::CATATAN_TANPA_PULANG : rtrim($satu->keterangan, '. ').'. '.self::CATATAN_TANPA_PULANG]);
        }

        return $rekap->count();
    }
}
