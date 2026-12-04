<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Policies\PolaJamMingguanPolicy;
use App\Domains\Foundation\Enums\Hari;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of the weekly lesson schedule for one day of the week: the
 * lesson time pattern in force from berlaku_mulai (null pattern: no
 * lessons that day). Written only through PolaJamMingguanService, which
 * logs every change explicitly; read through JamPelajaran.
 *
 * @property Hari $hari
 * @property CarbonInterface $berlaku_mulai
 * @property int|null $pola_jam_id
 * @property-read PolaJam|null $polaJam
 */
#[Table('pola_jam_mingguan')]
#[Fillable(['hari', 'berlaku_mulai', 'pola_jam_id'])]
#[UsePolicy(PolaJamMingguanPolicy::class)]
class PolaJamMingguan extends Model
{
    use LabelDiLogAktivitas;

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
            'berlaku_mulai' => 'date:Y-m-d',
        ];
    }
}
