<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\WaktuSekolah;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes the weekly attendance times. They are dated
 * versions: the first one of each group and day of the week comes from the
 * migration (berlaku_mulai null, in force from the start); a change is a new
 * version of that group and day, in force from the date chosen. A version
 * whose date has come is never changed or removed, so a past date keeps the
 * times that held on it (JadwalPresensi::untuk). One dated today may still
 * be changed before arrival opens, as the rules below allow.
 *
 * Rules for ubah:
 * - berlaku_mulai is a Y-m-d date, not before
 *   JadwalPresensi::tanggalBerlakuTerawal (today before arrival opens
 *   today, else tomorrow); a version for today that makes today's weekday
 *   a school day is also saved before its own mulai_masuk (on a day without
 *   school nothing has opened, yet the new times would hold already)
 * - saving again for a date that already has a version of that group and
 *   day changes that version (it is not in force yet, by the rule above)
 * - hari_sekolah says whether the group has attendance on that day of the
 *   week; a school day needs its four times, following AturanJamPresensi; a
 *   day that is not a school day keeps no times (all null), whatever was
 *   sent
 * - a version equal to the one it replaces (or to the one of that date) is
 *   refused: "Tidak ada yang berubah."
 *
 * batalkan removes a version whose date is after today (status Terjadwal).
 * A version already removed is refused with "Jadwal ini sudah dibatalkan.";
 * on the Pengaturan Presensi page that message shows only when two
 * cancellations meet within the same moment: otherwise Filament reads the
 * row again before the action runs, finds it gone, and closes the dialog
 * without a message (accepted; the list then no longer shows the version).
 *
 * ubah locks every version of that group and day while it writes one;
 * batalkan locks only the version it removes (ubah, locking them all,
 * still waits for it). Changes are logged by the model's LogsActivity
 * trait (log "presensi"), a cancellation as "Jadwal waktu presensi
 * dibatalkan".
 */
class WaktuPresensiService
{
    public const string PESAN_SAMA = 'Tidak ada yang berubah.';

    public function __construct(private JadwalPresensi $jadwalPresensi, private WaktuSekolah $waktuSekolah) {}

    /**
     * A new version of $waktu's group and day, or the changed version of
     * that date.
     *
     * @param  array<string, mixed>  $data  hari_sekolah, the four times, berlaku_mulai
     *
     * @throws ValidationException
     */
    public function ubah(WaktuPresensi $waktu, array $data): WaktuPresensi
    {
        $terawal = $this->jadwalPresensi->tanggalBerlakuTerawal();
        $sekarang = $this->waktuSekolah->sekarang();
        $besok = $sekarang->addDay()->toDateString();

        /** @var array{hari_sekolah: bool, berlaku_mulai: string} $valid */
        $valid = Validator::make($data, [
            'hari_sekolah' => ['required', 'boolean'],
            'berlaku_mulai' => ['bail', 'required', 'date_format:Y-m-d'],
        ], [], ['hari_sekolah' => 'hari sekolah', 'berlaku_mulai' => 'berlaku mulai'])->validate();

        if ($valid['berlaku_mulai'] < $terawal) {
            throw ValidationException::withMessages(['berlaku_mulai' => "Waktu presensi baru berlaku paling cepat {$terawal}."]);
        }

        $hariSekolah = (bool) $valid['hari_sekolah'];
        $jam = $hariSekolah ? AturanJamPresensi::validasi($data) : array_fill_keys(AturanJamPresensi::FIELDS, null);
        $hariIni = $sekarang->toDateString();

        if ($valid['berlaku_mulai'] === $hariIni && $hariSekolah && Hari::dari($hariIni) === $waktu->hari && $sekarang->format('H:i') >= substr((string) $jam['mulai_masuk'], 0, 5)) {
            throw ValidationException::withMessages(['berlaku_mulai' => "Waktu presensi baru berlaku paling cepat {$besok}."]);
        }

        return DB::transaction(function () use ($waktu, $valid, $hariSekolah, $jam): WaktuPresensi {
            $versi = WaktuPresensi::query()
                ->where('kelompok', $waktu->kelompok->value)
                ->where('hari', $waktu->hari->value)
                ->lockForUpdate()
                ->get();
            $sama = $versi->first(fn (WaktuPresensi $satu): bool => $satu->berlaku_mulai?->toDateString() === $valid['berlaku_mulai']);
            $pembanding = $sama ?? $versi
                ->filter(fn (WaktuPresensi $satu): bool => $satu->berlaku_mulai === null || $satu->berlaku_mulai->toDateString() <= $valid['berlaku_mulai'])
                ->sortByDesc(fn (WaktuPresensi $satu): string => $satu->berlaku_mulai?->toDateString() ?? '')
                ->first();
            $baru = ['hari_sekolah' => $hariSekolah, ...$jam];

            if ($pembanding !== null && $pembanding->only(array_keys($baru)) == $baru) {
                throw ValidationException::withMessages(['berlaku_mulai' => self::PESAN_SAMA]);
            }

            if ($sama !== null) {
                $sama->update($baru);

                return $sama;
            }

            return WaktuPresensi::query()->create([
                'kelompok' => $waktu->kelompok,
                'hari' => $waktu->hari,
                'berlaku_mulai' => $valid['berlaku_mulai'],
                ...$baru,
            ]);
        });
    }

    /**
     * Remove a version that has not started (its date is after today). One
     * already removed (another tab cancelled it first) is reported as such.
     *
     * @throws PelanggaranAturanPresensi
     */
    public function batalkan(WaktuPresensi $versi): void
    {
        DB::transaction(function () use ($versi): void {
            $terkunci = WaktuPresensi::query()->lockForUpdate()->find($versi->getKey());

            if ($terkunci === null) {
                throw PelanggaranAturanPresensi::jadwalSudahDibatalkan();
            }

            if ($terkunci->berlaku_mulai === null || $terkunci->berlaku_mulai->toDateString() <= $this->waktuSekolah->hariIni()) {
                throw PelanggaranAturanPresensi::versiSudahBerlaku();
            }

            $terkunci->delete();
        });
    }
}
