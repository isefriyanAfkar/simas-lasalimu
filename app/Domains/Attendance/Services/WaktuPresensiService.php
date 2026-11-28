<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Models\WaktuPresensi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes the weekly attendance times. The 14 rows come
 * from their migration and are only changed here, never created or deleted.
 *
 * Rules:
 * - hari_sekolah says whether the group has attendance on that day of the
 *   week
 * - a school day needs its four times, following AturanJamPresensi
 * - a day that is not a school day keeps no times (all null), whatever was
 *   sent
 *
 * The row is locked while it is changed. Changes are logged by the model's
 * LogsActivity trait (log "presensi").
 */
class WaktuPresensiService
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function ubah(WaktuPresensi $waktu, array $data): WaktuPresensi
    {
        /** @var array{hari_sekolah: bool} $valid */
        $valid = Validator::make($data, ['hari_sekolah' => ['required', 'boolean']], [], ['hari_sekolah' => 'hari sekolah'])->validate();
        $hariSekolah = (bool) $valid['hari_sekolah'];
        $jam = $hariSekolah ? AturanJamPresensi::validasi($data) : array_fill_keys(AturanJamPresensi::FIELDS, null);

        return DB::transaction(function () use ($waktu, $hariSekolah, $jam): WaktuPresensi {
            $terkunci = WaktuPresensi::query()->lockForUpdate()->findOrFail($waktu->getKey());
            $terkunci->update(['hari_sekolah' => $hariSekolah, ...$jam]);

            return $waktu->refresh();
        });
    }
}
