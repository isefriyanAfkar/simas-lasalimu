<?php

namespace App\Domains\Academic\Models;

use App\Domains\People\Models\Ptk;
use Carbon\CarbonInterface;
use Database\Factories\WaliKelasFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A homeroom teacher of a rombel, from tanggal_mulai until tanggal_selesai
 * (empty while active). Written only through WaliKelasService, which logs
 * every change explicitly with the rombel as subject. Old rows stay as the
 * rombel's history. penanda_aktif is a database-only generated column.
 *
 * @property int $rombel_id
 * @property int $tahun_ajaran_id
 * @property int $ptk_id
 * @property CarbonInterface $tanggal_mulai
 * @property CarbonInterface|null $tanggal_selesai
 * @property string|null $catatan
 * @property Rombel $rombel
 * @property Ptk $ptk
 */
#[Table('wali_kelas')]
#[Fillable(['rombel_id', 'tahun_ajaran_id', 'ptk_id', 'tanggal_mulai', 'tanggal_selesai', 'catatan'])]
#[Hidden(['penanda_aktif'])]
#[UseFactory(WaliKelasFactory::class)]
class WaliKelas extends Model
{
    /** @use HasFactory<WaliKelasFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Rombel, $this>
     */
    public function rombel(): BelongsTo
    {
        return $this->belongsTo(Rombel::class);
    }

    /**
     * @return BelongsTo<Ptk, $this>
     */
    public function ptk(): BelongsTo
    {
        return $this->belongsTo(Ptk::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rombel_id' => 'integer',
            'tahun_ajaran_id' => 'integer',
            'ptk_id' => 'integer',
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
        ];
    }
}
