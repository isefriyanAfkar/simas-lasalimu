<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\Hari;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Policies\WaktuPresensiPolicy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One version of the attendance times of one group on one day of the week,
 * in force from berlaku_mulai (null: from the start; the 14 first versions
 * come from their migration). Written only through WaktuPresensiService.
 * A version dated before today is never changed or deleted. One dated today
 * may still be changed while today is the earliest date ubah accepts
 * (before arrival opens today, JadwalPresensi::tanggalBerlakuTerawal), but
 * not cancelled; one dated after today (Terjadwal) may be changed, or
 * removed with batalkan. Which version holds on a
 * date is read through JadwalPresensi. Times are "HH:MM:SS" strings on the
 * school's clock; on a day that is not a school day they are all null.
 *
 * @property KelompokPresensi $kelompok
 * @property Hari $hari
 * @property CarbonInterface|null $berlaku_mulai
 * @property bool $hari_sekolah
 * @property string|null $mulai_masuk
 * @property string|null $batas_masuk
 * @property string|null $mulai_pulang
 * @property string|null $batas_pulang
 */
#[Table('waktu_presensi')]
#[Fillable(['kelompok', 'hari', 'berlaku_mulai', 'hari_sekolah', 'mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang'])]
#[UsePolicy(WaktuPresensiPolicy::class)]
class WaktuPresensi extends Model
{
    use LabelPresensiDiLog, LogsActivity;

    /**
     * "Waktu presensi Siswa, Senin, mulai 2026-12-07" (or "sejak awal").
     */
    public function labelLog(): string
    {
        $mulai = $this->berlaku_mulai === null ? 'sejak awal' : "mulai {$this->berlaku_mulai->toDateString()}";

        return "Waktu presensi {$this->kelompok->label()}, {$this->hari->label()}, {$mulai}";
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('presensi')
            ->logOnly(['berlaku_mulai', 'hari_sekolah', 'mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Waktu presensi baru dijadwalkan',
                'updated' => 'Waktu presensi diubah',
                'deleted' => 'Jadwal waktu presensi dibatalkan',
                default => "Waktu presensi {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kelompok' => KelompokPresensi::class,
            'hari' => Hari::class,
            'berlaku_mulai' => 'date:Y-m-d',
            'hari_sekolah' => 'boolean',
        ];
    }
}
