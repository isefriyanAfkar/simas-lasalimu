<?php

namespace App\Domains\Perpustakaan\Models;

use App\Domains\Academic\Models\Rombel;
use Database\Factories\KelompokPinjamanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Hanya ditulis lewat PeminjamanService. Penanda satu pinjam massal (satu
 * judul, satu rombel, satu hari); pinjaman per siswa ada di tabel pinjaman.
 *
 * @property int $buku_id
 * @property int $rombel_id
 * @property int $tahun_ajaran_id
 * @property Carbon $tanggal_pinjam
 * @property Carbon $jatuh_tempo
 * @property int $dicatat_oleh
 * @property string|null $keterangan
 * @property Buku $buku
 * @property Rombel $rombel
 */
#[Table('kelompok_pinjaman')]
#[Fillable(['buku_id', 'rombel_id', 'tahun_ajaran_id', 'tanggal_pinjam', 'jatuh_tempo', 'dicatat_oleh', 'keterangan'])]
#[UseFactory(KelompokPinjamanFactory::class)]
class KelompokPinjaman extends Model
{
    /** @use HasFactory<KelompokPinjamanFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Buku, $this>
     */
    public function buku(): BelongsTo
    {
        return $this->belongsTo(Buku::class);
    }

    /**
     * @return BelongsTo<Rombel, $this>
     */
    public function rombel(): BelongsTo
    {
        return $this->belongsTo(Rombel::class);
    }

    /**
     * @return HasMany<Pinjaman, $this>
     */
    public function pinjaman(): HasMany
    {
        return $this->hasMany(Pinjaman::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal_pinjam' => 'date',
            'jatuh_tempo' => 'date',
        ];
    }
}
