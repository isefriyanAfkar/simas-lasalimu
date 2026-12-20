<?php

namespace App\Domains\Perpustakaan\Models;

use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use Database\Factories\DendaPerpustakaanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Hanya ditulis lewat DendaService. Satu tagihan per jenis per pinjaman;
 * nominal dan jumlah_hari disalin saat dibuat dan tidak mengikuti perubahan
 * pengaturan. Tidak pernah dihapus.
 *
 * @property int $pinjaman_id
 * @property JenisDenda $jenis
 * @property int|null $jumlah_hari
 * @property int $nominal
 * @property StatusDenda $status
 * @property string|null $alasan_dibebaskan
 * @property Carbon|null $diselesaikan_pada
 * @property int|null $diselesaikan_oleh
 * @property int $dibuat_oleh
 * @property Pinjaman $pinjaman
 */
#[Table('denda_perpustakaan')]
#[Fillable(['pinjaman_id', 'jenis', 'jumlah_hari', 'nominal', 'status', 'alasan_dibebaskan', 'diselesaikan_pada', 'diselesaikan_oleh', 'dibuat_oleh'])]
#[UseFactory(DendaPerpustakaanFactory::class)]
class DendaPerpustakaan extends Model
{
    /** @use HasFactory<DendaPerpustakaanFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Pinjaman, $this>
     */
    public function pinjaman(): BelongsTo
    {
        return $this->belongsTo(Pinjaman::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jenis' => JenisDenda::class,
            'status' => StatusDenda::class,
            'diselesaikan_pada' => 'datetime',
        ];
    }
}
