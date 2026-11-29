<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Models\WaktuPresensi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes the weekly attendance times. They are dated
 * versions: the first one of each group and day of the week comes from the
 * migration (berlaku_mulai null, in force from the start); a change is a new
 * version of that group and day, in force from the date chosen. Versions
 * are never deleted, and a version already in force is never changed, so a
 * past date keeps the times that held on it (JadwalPresensi::untuk).
 *
 * Rules:
 * - berlaku_mulai is a Y-m-d date, not before
 *   JadwalPresensi::tanggalBerlakuTerawal (today before arrival opens
 *   today, else tomorrow)
 * - saving again for a date that already has a version of that group and
 *   day changes that version (it is not in force yet, by the rule above)
 * - hari_sekolah says whether the group has attendance on that day of the
 *   week; a school day needs its four times, following AturanJamPresensi; a
 *   day that is not a school day keeps no times (all null), whatever was
 *   sent
 *
 * The versions of that group and day are locked while the new one is
 * written. Changes are logged by the model's LogsActivity trait (log
 * "presensi").
 */
class WaktuPresensiService
{
    public function __construct(private JadwalPresensi $jadwalPresensi) {}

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

        return DB::transaction(function () use ($waktu, $valid, $hariSekolah, $jam): WaktuPresensi {
            $versi = WaktuPresensi::query()
                ->where('kelompok', $waktu->kelompok->value)
                ->where('hari', $waktu->hari->value)
                ->lockForUpdate()
                ->get();
            $sama = $versi->first(fn (WaktuPresensi $satu): bool => $satu->berlaku_mulai?->toDateString() === $valid['berlaku_mulai']);

            if ($sama !== null) {
                $sama->update(['hari_sekolah' => $hariSekolah, ...$jam]);

                return $sama;
            }

            return WaktuPresensi::query()->create([
                'kelompok' => $waktu->kelompok,
                'hari' => $waktu->hari,
                'berlaku_mulai' => $valid['berlaku_mulai'],
                'hari_sekolah' => $hariSekolah,
                ...$jam,
            ]);
        });
    }
}
