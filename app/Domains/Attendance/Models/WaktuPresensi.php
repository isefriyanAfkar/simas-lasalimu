<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\Hari;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Policies\WaktuPresensiPolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * The attendance times of one group on one day of the week. The 14 rows
 * (2 groups x 7 days) are written by their migration; afterwards they are
 * only changed through WaktuPresensiService, never created or deleted.
 * Times are "HH:MM:SS" strings on the school's clock; on a day that is not a
 * school day they are all null.
 *
 * @property KelompokPresensi $kelompok
 * @property Hari $hari
 * @property bool $hari_sekolah
 * @property string|null $mulai_masuk
 * @property string|null $batas_masuk
 * @property string|null $mulai_pulang
 * @property string|null $batas_pulang
 */
#[Table('waktu_presensi')]
#[Fillable(['hari_sekolah', 'mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang'])]
#[UsePolicy(WaktuPresensiPolicy::class)]
class WaktuPresensi extends Model
{
    use LogsActivity;

    /**
     * "Waktu presensi Siswa, Senin".
     */
    public function labelLog(): string
    {
        return "Waktu presensi {$this->kelompok->label()}, {$this->hari->label()}";
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('presensi')
            ->logOnly(['hari_sekolah', 'mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'updated' => 'Waktu presensi diubah',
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
            'hari_sekolah' => 'boolean',
        ];
    }
}
