<?php

namespace App\Domains\Perpustakaan\Models;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use Database\Factories\EbookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hanya ditulis lewat EbookService. Tautan ke e-book di luar (bukan berkas
 * yang disimpan di sini). Log aktivitas ditulis eksplisit oleh Service.
 *
 * @property string $judul
 * @property string $url
 * @property int|null $mata_pelajaran_id
 * @property Tingkat|null $tingkat
 * @property bool $aktif
 * @property MataPelajaran|null $mataPelajaran
 */
#[Table('ebook')]
#[Fillable(['judul', 'url', 'mata_pelajaran_id', 'tingkat', 'aktif'])]
#[UseFactory(EbookFactory::class)]
class Ebook extends Model
{
    /** @use HasFactory<EbookFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<MataPelajaran, $this>
     */
    public function mataPelajaran(): BelongsTo
    {
        return $this->belongsTo(MataPelajaran::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tingkat' => Tingkat::class,
            'aktif' => 'boolean',
        ];
    }
}
