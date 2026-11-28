<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Policies\PengecualianWaktuPresensiPolicy;
use Carbon\CarbonInterface;
use Database\Factories\PengecualianWaktuPresensiFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Other attendance times for one group on one date, replacing that day's
 * weekly times (and making it a school day if the week does not). At most
 * one per date and group. Written only through
 * PengecualianWaktuPresensiService; read through JadwalPresensi.
 *
 * @property CarbonInterface $tanggal
 * @property KelompokPresensi $kelompok
 * @property string $mulai_masuk
 * @property string $batas_masuk
 * @property string $mulai_pulang
 * @property string $batas_pulang
 * @property string $keterangan
 */
#[Table('pengecualian_waktu_presensi')]
#[Fillable(['tanggal', 'kelompok', 'mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang', 'keterangan'])]
#[UseFactory(PengecualianWaktuPresensiFactory::class)]
#[UsePolicy(PengecualianWaktuPresensiPolicy::class)]
class PengecualianWaktuPresensi extends Model
{
    /** @use HasFactory<PengecualianWaktuPresensiFactory> */
    use HasFactory, LabelPresensiDiLog, LogsActivity;

    /**
     * "Jam Siswa 2026-12-02".
     */
    public function labelLog(): string
    {
        return "Jam {$this->kelompok->label()} {$this->tanggal->toDateString()}";
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('presensi')
            ->logOnly(['tanggal', 'kelompok', 'mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang', 'keterangan'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Pengecualian jam presensi dibuat',
                'updated' => 'Pengecualian jam presensi diubah',
                'deleted' => 'Pengecualian jam presensi dihapus',
                default => "Pengecualian jam presensi {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'kelompok' => KelompokPresensi::class,
        ];
    }
}
