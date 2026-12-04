<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Enums\JenisSlotJam;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One slot of a lesson time pattern, from mulai to selesai ("HH:MM:SS" on
 * the school's clock). Written only through PolaJamService, which numbers
 * urutan in order of mulai.
 *
 * @property int $pola_jam_id
 * @property int $urutan
 * @property string $mulai
 * @property string $selesai
 * @property JenisSlotJam $jenis
 */
#[Table('slot_pola_jam')]
#[Fillable(['pola_jam_id', 'urutan', 'mulai', 'selesai', 'jenis'])]
class SlotPolaJam extends Model
{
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
            'urutan' => 'integer',
            'jenis' => JenisSlotJam::class,
        ];
    }
}
