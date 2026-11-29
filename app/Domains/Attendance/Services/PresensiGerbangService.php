<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\HasilScan;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\JenisPresensi;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\ScanPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The only place that writes gate attendance: scans (pindai), and the daily
 * records they make.
 *
 * Every scan is kept in scan_presensi, refused ones included. A scan is
 * refused, with a message for the kiosk, when:
 * - no card has the code; the card is deactivated; the holder is not active
 * - a student has no rombel in the active school year (RombelSiswa)
 * - it is a holiday or no school day for the holder's group (JadwalPresensi)
 * - it is before arrival opens (mulai_masuk) or after the minute of the
 *   leaving limit (batas_pulang)
 * - the person is already recorded as izin, sakit, alpa or bolos that day
 *
 * Otherwise, on the school's clock (WaktuSekolah):
 * - before mulai_pulang, the first scan is the arrival: hadir, with the
 *   whole minutes after batas_masuk (07:15:59 is on time, 07:16:00 is one
 *   minute late); a later scan is a repeat (ganda) and changes nothing
 * - from mulai_pulang, the first scan is the leaving; without an arrival
 *   the person is hadir with the note "Tidak scan masuk."; a later scan is
 *   a repeat
 * A staff member's own attendance days (HariWajibPtkService) do not matter
 * here: whoever scans on a school day is present.
 *
 * Locks: only the person's daily record (presensi_harian, by its unique
 * person and date), FOR UPDATE, inside a transaction that retries on a
 * deadlock. Two scans of the same person meet there: the second waits, then
 * sees the first one's record and is a repeat. When both find no record and
 * the second one's insert breaks the unique index, it runs again and is a
 * repeat. A lock timeout or deadlock left after the retries ends as a
 * "scan again" message, never an error. The card, the holder, the rombel
 * and the schedule are read without locks, and no identity lock
 * (KunciIdentitas) is ever taken, so a scan never waits on an import or on
 * a change of student data.
 *
 * An arrival or a leaving is announced with PresensiTercatat after the
 * commit.
 */
class PresensiGerbangService
{
    private const int ATTEMPTS = 3;

    public const string PESAN_BERSAMAAN = 'Ada scan lain untuk kartu ini yang sedang diproses. Coba scan lagi.';

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private PengenalKartu $pengenalKartu,
        private JadwalPresensi $jadwalPresensi,
        private RombelSiswa $rombelSiswa,
    ) {}

    public function pindai(User $perangkat, string $dibaca): HasilPindai
    {
        $sekarang = $this->waktuSekolah->sekarang();
        $tanggal = $sekarang->toDateString();
        $jam = $sekarang->format('H:i:s');
        $dibaca = mb_substr(trim($dibaca), 0, 100);
        $dikenali = $this->pengenalKartu->kenali($dibaca);
        $kartu = $dikenali->kartu;
        $scan = [
            'jenis' => JenisPresensi::Gerbang,
            'dipindai_pada' => $sekarang->format('Y-m-d H:i:s'),
            'tanggal' => $tanggal,
            'kode_dibaca' => $dibaca,
            'kode_normal' => $dikenali->kodeNormal,
            'kartu_presensi_id' => $kartu?->getKey(),
            'siswa_id' => $kartu?->siswa_id,
            'ptk_id' => $kartu?->ptk_id,
            'metode' => $dikenali->metode,
            'perangkat_user_id' => $perangkat->getKey(),
        ];

        if ($kartu === null) {
            return $this->tolak($scan, 'Kartu tidak dikenal.', $jam);
        }

        $orang = $this->orang($kartu);

        if (! $kartu->aktif()) {
            return $this->tolak($scan, "Kartu ini sudah dinonaktifkan ({$kartu->alasan_nonaktif?->label()}). Hubungi petugas presensi.", $jam, $orang);
        }

        if ($orang['tidak_aktif'] !== null) {
            return $this->tolak($scan, "{$orang['nama']} tidak aktif ({$orang['tidak_aktif']}).", $jam, $orang);
        }

        $rombelId = null;

        if ($kartu->siswa !== null) {
            $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($kartu->siswa);

            if ($rombel === null) {
                return $this->tolak($scan, "{$orang['nama']} belum punya rombel di tahun ajaran aktif.", $jam, $orang);
            }

            $rombelId = (int) $rombel->getKey();
            $orang['keterangan'] = $rombel->nama;
        }

        $jadwal = $this->jadwalPresensi->untuk($kartu->kelompok(), $tanggal);

        if ($jadwal->libur !== null) {
            return $this->tolak($scan, "Hari ini libur: {$jadwal->libur->nama}.", $jam, $orang);
        }

        if ($jadwal->jam === null) {
            return $this->tolak($scan, 'Hari ini bukan hari sekolah.', $jam, $orang);
        }

        $menit = substr($jam, 0, 5);

        if ($menit < substr($jadwal->jam->mulaiMasuk, 0, 5)) {
            return $this->tolak($scan, 'Presensi masuk dibuka pukul '.self::tampilJam($jadwal->jam->mulaiMasuk).'.', $jam, $orang);
        }

        if ($menit > substr($jadwal->jam->batasPulang, 0, 5)) {
            return $this->tolak($scan, 'Presensi hari ini sudah ditutup pukul '.self::tampilJam($jadwal->jam->batasPulang).'.', $jam, $orang);
        }

        $catat = fn (): HasilPindai => DB::transaction(
            fn (): HasilPindai => $this->catat($scan, $kartu, $tanggal, $jam, $jadwal->jam, $rombelId, $perangkat, $orang),
            self::ATTEMPTS,
        );

        try {
            try {
                return $catat();
            } catch (UniqueConstraintViolationException) {
                // Another scan made the record between our locking read and
                // our insert: run again, now finding it.
                return $catat();
            }
        } catch (QueryException $exception) {
            if (! in_array($exception->errorInfo[1] ?? null, [1205, 1213], true)) {
                throw $exception;
            }

            return $this->tolak($scan, self::PESAN_BERSAMAAN, $jam, $orang);
        }
    }

    /**
     * Must run inside a transaction: the person's record of the day is
     * locked first.
     *
     * @param  array<string, mixed>  $scan
     * @param  array{nama: string, keterangan: string, user_id: int|null, tidak_aktif: string|null}  $orang
     */
    private function catat(array $scan, KartuPresensi $kartu, string $tanggal, string $jam, JamPresensi $jamPresensi, ?int $rombelId, User $perangkat, array $orang): HasilPindai
    {
        $kolom = $kartu->siswa_id !== null ? 'siswa_id' : 'ptk_id';
        $rekap = PresensiHarian::query()
            ->where($kolom, $kartu->siswa_id ?? $kartu->ptk_id)
            ->where('tanggal', $tanggal)
            ->lockForUpdate()
            ->first();

        if ($rekap !== null && $rekap->status !== StatusPresensi::Hadir) {
            return $this->simpanScan($scan, HasilScan::Ditolak, "Sudah tercatat {$rekap->status->label()} hari ini. Hubungi petugas presensi.", $jam, $orang, $rekap);
        }

        $fasePulang = substr($jam, 0, 5) >= substr($jamPresensi->mulaiPulang, 0, 5);

        if (! $fasePulang) {
            if ($rekap !== null) {
                $status = $rekap->jam_masuk === null ? 'Sudah tercatat hadir hari ini.' : 'Sudah tercatat masuk pukul '.self::tampilJam($rekap->jam_masuk).'.';

                return $this->simpanScan($scan, HasilScan::Ganda, $status, $jam, $orang, $rekap, $status);
            }

            $menitTerlambat = max(0, intdiv(self::detik($jam) - self::detik($jamPresensi->batasMasuk), 60));
            $rekap = PresensiHarian::query()->create([
                ...$this->rekapBaru($kartu, $tanggal, $rombelId, $perangkat),
                'jam_masuk' => $jam,
                'menit_terlambat' => $menitTerlambat,
            ]);
            $status = $menitTerlambat === 0 ? 'Tepat waktu' : "Terlambat {$menitTerlambat} menit";

            return $this->umumkan($this->simpanScan($scan, HasilScan::Masuk, "{$orang['nama']} tercatat masuk pukul ".self::tampilJam($jam).'.', $jam, $orang, $rekap, $status), $rekap, JenisKejadianPresensi::Masuk);
        }

        if ($rekap !== null && $rekap->jam_pulang !== null) {
            $status = 'Sudah tercatat pulang pukul '.self::tampilJam($rekap->jam_pulang).'.';

            return $this->simpanScan($scan, HasilScan::Ganda, $status, $jam, $orang, $rekap, $status);
        }

        if ($rekap === null) {
            $rekap = PresensiHarian::query()->create([
                ...$this->rekapBaru($kartu, $tanggal, $rombelId, $perangkat),
                'jam_pulang' => $jam,
                'keterangan' => 'Tidak scan masuk.',
            ]);
        } else {
            $rekap->update(['jam_pulang' => $jam]);
        }

        return $this->umumkan(
            $this->simpanScan($scan, HasilScan::Pulang, "{$orang['nama']} tercatat pulang pukul ".self::tampilJam($jam).'.', $jam, $orang, $rekap, 'Pulang '.self::tampilJam($jam)),
            $rekap,
            JenisKejadianPresensi::Pulang,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rekapBaru(KartuPresensi $kartu, string $tanggal, ?int $rombelId, User $perangkat): array
    {
        return [
            'kelompok' => $kartu->kelompok(),
            'siswa_id' => $kartu->siswa_id,
            'ptk_id' => $kartu->ptk_id,
            'tanggal' => $tanggal,
            'status' => StatusPresensi::Hadir,
            'sumber' => SumberPresensi::Scan,
            'rombel_id' => $rombelId,
            'dicatat_oleh' => $perangkat->getKey(),
        ];
    }

    private function umumkan(HasilPindai $hasil, PresensiHarian $rekap, JenisKejadianPresensi $jenis): HasilPindai
    {
        PresensiTercatat::dispatch((int) $rekap->getKey(), $jenis);

        return $hasil;
    }

    /**
     * @param  array<string, mixed>  $scan
     * @param  array{nama: string, keterangan: string, user_id: int|null, tidak_aktif: string|null}|null  $orang
     */
    private function tolak(array $scan, string $pesan, string $jam, ?array $orang = null): HasilPindai
    {
        return $this->simpanScan($scan, HasilScan::Ditolak, $pesan, $jam, $orang);
    }

    /**
     * @param  array<string, mixed>  $scan
     * @param  array{nama: string, keterangan: string, user_id: int|null, tidak_aktif: string|null}|null  $orang
     */
    private function simpanScan(array $scan, HasilScan $hasil, string $pesan, string $jam, ?array $orang, ?PresensiHarian $rekap = null, ?string $status = null): HasilPindai
    {
        ScanPresensi::query()->create([...$scan, 'hasil' => $hasil, 'pesan' => $pesan, 'presensi_harian_id' => $rekap?->getKey()]);

        return new HasilPindai(
            diterima: $hasil !== HasilScan::Ditolak,
            hasil: $hasil,
            pesan: $pesan,
            status: $status ?? $pesan,
            jam: self::tampilJam($jam),
            nama: $orang['nama'] ?? null,
            keterangan: $orang['keterangan'] ?? null,
            userId: $orang['user_id'] ?? null,
        );
    }

    /**
     * The holder as the kiosk names them, and why they are not active
     * (null when they are).
     *
     * @return array{nama: string, keterangan: string, user_id: int|null, tidak_aktif: string|null}
     */
    private function orang(KartuPresensi $kartu): array
    {
        if ($kartu->siswa !== null) {
            return [
                'nama' => $kartu->siswa->user->name,
                'keterangan' => 'Siswa',
                'user_id' => (int) $kartu->siswa->user_id,
                'tidak_aktif' => $kartu->siswa->status === StatusSiswa::Aktif ? null : $kartu->siswa->status->label(),
            ];
        }

        $ptk = $kartu->ptk;

        return [
            'nama' => (string) $ptk?->nama_lengkap,
            'keterangan' => $kartu->kelompok() === KelompokPresensi::Ptk ? 'Guru/Staf' : '',
            'user_id' => $ptk === null ? null : (int) $ptk->user_id,
            'tidak_aktif' => $ptk === null || $ptk->status === StatusPtk::Aktif ? null : $ptk->status->label(),
        ];
    }

    /**
     * "07:15:00" → "07.15".
     */
    public static function tampilJam(string $jam): string
    {
        return str_replace(':', '.', substr($jam, 0, 5));
    }

    private static function detik(string $jam): int
    {
        [$j, $m, $d] = array_map('intval', explode(':', $jam.':00:00'));

        return $j * 3600 + $m * 60 + $d;
    }
}
