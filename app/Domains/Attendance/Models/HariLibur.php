<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Policies\HariLiburPolicy;
use Carbon\CarbonInterface;
use Database\Factories\HariLiburFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A holiday from tanggal_mulai to tanggal_selesai (both included), for one
 * group or, when kelompok is null, for both. Written only through
 * HariLiburService; read through JadwalPresensi.
 *
 * @property string $nama
 * @property CarbonInterface $tanggal_mulai
 * @property CarbonInterface $tanggal_selesai
 * @property KelompokPresensi|null $kelompok
 */
#[Table('hari_libur')]
#[Fillable(['nama', 'tanggal_mulai', 'tanggal_selesai', 'kelompok'])]
#[UseFactory(HariLiburFactory::class)]
#[UsePolicy(HariLiburPolicy::class)]
class HariLibur extends Model
{
    /** @use HasFactory<HariLiburFactory> */
    use HasFactory, LabelPresensiDiLog, LogsActivity;

    /**
     * "Libur Semester (2026-12-21 s.d. 2027-01-02)", or "Hari Guru
     * (2026-11-25)" for one day.
     */
    public function labelLog(): string
    {
        $mulai = $this->tanggal_mulai->toDateString();
        $selesai = $this->tanggal_selesai->toDateString();

        return $mulai === $selesai ? "{$this->nama} ({$mulai})" : "{$this->nama} ({$mulai} s.d. {$selesai})";
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('presensi')
            ->logOnly(['nama', 'tanggal_mulai', 'tanggal_selesai', 'kelompok'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Hari libur dibuat',
                'updated' => 'Hari libur diubah',
                'deleted' => 'Hari libur dihapus',
                default => "Hari libur {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'kelompok' => KelompokPresensi::class,
        ];
    }
}
