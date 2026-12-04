<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Policies\PeriodeKhususPolicy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A special period (Ramadan and the like): from tanggal_mulai to
 * tanggal_selesai, both included, each day of the week follows the pattern
 * in hari (seven rows; a null pattern means no lessons). Written only
 * through PeriodeKhususService; read through JamPelajaran.
 *
 * @property string $nama
 * @property CarbonInterface $tanggal_mulai
 * @property CarbonInterface $tanggal_selesai
 * @property-read Collection<int, HariPeriodeKhusus> $hari
 */
#[Table('periode_khusus')]
#[Fillable(['nama', 'tanggal_mulai', 'tanggal_selesai'])]
#[UsePolicy(PeriodeKhususPolicy::class)]
class PeriodeKhusus extends Model
{
    use LabelDiLogAktivitas, LogsActivity;

    /**
     * @return HasMany<HariPeriodeKhusus, $this>
     */
    public function hari(): HasMany
    {
        return $this->hasMany(HariPeriodeKhusus::class)->orderBy('hari');
    }

    /**
     * The trait logs the name and the dates. The patterns of the days are
     * logged explicitly by PeriodeKhususService.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('akademik')
            ->logOnly(['nama', 'tanggal_mulai', 'tanggal_selesai'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Periode khusus dibuat',
                'updated' => 'Periode khusus diubah',
                'deleted' => 'Periode khusus dihapus',
                default => "Periode khusus {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal_mulai' => 'date:Y-m-d',
            'tanggal_selesai' => 'date:Y-m-d',
        ];
    }
}
