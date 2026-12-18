<?php

namespace App\Domains\Foundation\Models;

use App\Domains\Foundation\Enums\StatusDokumen;
use Carbon\CarbonInterface;
use Database\Factories\DokumenResmiFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dokumen resmi yang disusun penyusun lalu disetujui kepala sekolah. jenis
 * (kunci JenisDokumen) dan sumber_id menunjuk sumbernya tanpa foreign key,
 * karena tabel sumber bergantung pada jenis. isian adalah masukan penyusun
 * (pohon teks dan angka). Hanya ditulis lewat DokumenResmiService.
 *
 * @property string $jenis
 * @property int $sumber_id
 * @property StatusDokumen $status
 * @property array<string, mixed>|null $isian
 * @property int $penyusun_id
 * @property CarbonInterface|null $diajukan_pada
 * @property int|null $ditolak_oleh
 * @property CarbonInterface|null $ditolak_pada
 * @property string|null $catatan_tolak
 */
#[Table('dokumen_resmi')]
#[Fillable(['jenis', 'sumber_id', 'status', 'isian', 'penyusun_id', 'diajukan_pada', 'ditolak_oleh', 'ditolak_pada', 'catatan_tolak'])]
#[UseFactory(DokumenResmiFactory::class)]
class DokumenResmi extends Model
{
    /** @use HasFactory<DokumenResmiFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<User, $this>
     */
    public function penyusun(): BelongsTo
    {
        return $this->belongsTo(User::class, 'penyusun_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function penolak(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditolak_oleh');
    }

    /**
     * @return HasMany<PersetujuanDokumen, $this>
     */
    public function persetujuan(): HasMany
    {
        return $this->hasMany(PersetujuanDokumen::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sumber_id' => 'integer',
            'status' => StatusDokumen::class,
            'isian' => 'array',
            'diajukan_pada' => 'datetime',
            'ditolak_pada' => 'datetime',
        ];
    }
}
