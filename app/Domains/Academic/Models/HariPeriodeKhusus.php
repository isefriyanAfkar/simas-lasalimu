<?php

namespace App\Domains\Academic\Models;

use App\Domains\Foundation\Enums\Hari;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The pattern of one day of the week during a special period (null: no
 * lessons). Written only through PeriodeKhususService.
 *
 * @property int $periode_khusus_id
 * @property Hari $hari
 * @property int|null $pola_jam_id
 * @property-read PolaJam|null $polaJam
 */
#[Table('hari_periode_khusus')]
#[Fillable(['periode_khusus_id', 'hari', 'pola_jam_id'])]
class HariPeriodeKhusus extends Model
{
    /**
     * @return BelongsTo<PeriodeKhusus, $this>
     */
    public function periodeKhusus(): BelongsTo
    {
        return $this->belongsTo(PeriodeKhusus::class);
    }

    /**
     * @return BelongsTo<PolaJam, $this>
     */
    public function polaJam(): BelongsTo
    {
        return $this->belongsTo(PolaJam::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hari' => Hari::class,
        ];
    }
}
