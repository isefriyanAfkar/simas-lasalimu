<?php

namespace App\Domains\Perpustakaan\Models;

use App\Domains\Academic\Models\Rombel;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\TujuanKunjungan;
use Database\Factories\KunjunganFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Hanya ditulis lewat KunjunganService. Satu kunjungan satu orang (siswa
 * atau PTK, tepat satu); rombel dan tahun ajaran siswa disalin saat dicatat.
 * Tidak pernah dihapus: catatan keliru ditandai batal dan tidak dihitung.
 *
 * @property int|null $siswa_id
 * @property int|null $ptk_id
 * @property int|null $rombel_id
 * @property int $tahun_ajaran_id
 * @property TujuanKunjungan $tujuan
 * @property Carbon $tanggal
 * @property Carbon $waktu
 * @property int $dicatat_oleh
 * @property Carbon|null $dibatalkan_pada
 * @property int|null $dibatalkan_oleh
 * @property Siswa|null $siswa
 * @property Ptk|null $ptk
 * @property Rombel|null $rombel
 */
#[Table('kunjungan_perpustakaan')]
#[Fillable(['siswa_id', 'ptk_id', 'rombel_id', 'tahun_ajaran_id', 'tujuan', 'tanggal', 'waktu', 'dicatat_oleh', 'dibatalkan_pada', 'dibatalkan_oleh'])]
#[UseFactory(KunjunganFactory::class)]
class Kunjungan extends Model
{
    /** @use HasFactory<KunjunganFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Siswa, $this>
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    /**
     * @return BelongsTo<Ptk, $this>
     */
    public function ptk(): BelongsTo
    {
        return $this->belongsTo(Ptk::class);
    }

    /**
     * @return BelongsTo<Rombel, $this>
     */
    public function rombel(): BelongsTo
    {
        return $this->belongsTo(Rombel::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tujuan' => TujuanKunjungan::class,
            'tanggal' => 'date',
            'waktu' => 'datetime',
            'dibatalkan_pada' => 'datetime',
        ];
    }
}
