<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Policies\PolaJamPolicy;
use Database\Factories\PolaJamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A lesson time pattern: the slots of one school day, in order of their
 * start. Written only through PolaJamService. The lesson number (jam ke-) is
 * not stored; slotBernomor() counts it.
 *
 * @property string $nama
 * @property-read Collection<int, SlotPolaJam> $slot
 */
#[Table('pola_jam')]
#[Fillable(['nama'])]
#[UseFactory(PolaJamFactory::class)]
#[UsePolicy(PolaJamPolicy::class)]
class PolaJam extends Model
{
    /** @use HasFactory<PolaJamFactory> */
    use HasFactory, LabelDiLogAktivitas, LogsActivity;

    /**
     * @return HasMany<SlotPolaJam, $this>
     */
    public function slot(): HasMany
    {
        return $this->hasMany(SlotPolaJam::class)->orderBy('urutan');
    }

    /**
     * The weekly schedule versions that use this pattern.
     *
     * @return HasMany<PolaJamMingguan, $this>
     */
    public function mingguan(): HasMany
    {
        return $this->hasMany(PolaJamMingguan::class);
    }

    /**
     * The days of special periods that use this pattern.
     *
     * @return HasMany<HariPeriodeKhusus, $this>
     */
    public function hariPeriode(): HasMany
    {
        return $this->hasMany(HariPeriodeKhusus::class);
    }

    /**
     * The slots in order, each with its lesson number: 1, 2, ... for the
     * slots of kind pelajaran, counted from the first slot; null for the
     * others.
     *
     * @return list<array{jamKe: int|null, mulai: string, selesai: string, jenis: JenisSlotJam}>
     */
    public function slotBernomor(): array
    {
        $jamKe = 0;
        $hasil = [];

        foreach ($this->slot as $slot) {
            $hasil[] = [
                'jamKe' => $slot->jenis === JenisSlotJam::Pelajaran ? ++$jamKe : null,
                'mulai' => substr($slot->mulai, 0, 5),
                'selesai' => substr($slot->selesai, 0, 5),
                'jenis' => $slot->jenis,
            ];
        }

        return $hasil;
    }

    /**
     * The trait logs nama only. Slot changes and copies are logged
     * explicitly by PolaJamService.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('akademik')
            ->logOnly(['nama'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Pola jam dibuat',
                'updated' => 'Pola jam diubah',
                'deleted' => 'Pola jam dihapus',
                default => "Pola jam {$eventName}",
            });
    }
}
