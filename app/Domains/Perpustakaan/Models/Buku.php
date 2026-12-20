<?php

namespace App\Domains\Perpustakaan\Models;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Perpustakaan\Enums\JenisBuku;
use Database\Factories\BukuFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Hanya ditulis lewat BukuService. Satu baris per judul; jumlah_total
 * adalah hitungan fisik petugas dan stok tersedia tidak disimpan (lihat
 * StokBuku). Log aktivitas ditulis eksplisit oleh Service.
 *
 * @property string $judul
 * @property string|null $pengarang
 * @property string|null $penerbit
 * @property int|null $tahun_terbit
 * @property JenisBuku $jenis
 * @property int|null $mata_pelajaran_id
 * @property Tingkat|null $tingkat
 * @property int $jumlah_total
 * @property int $revisi_total
 * @property Carbon $total_dicatat_pada
 * @property bool $aktif
 * @property string|null $keterangan
 * @property MataPelajaran|null $mataPelajaran
 */
#[Table('buku')]
#[Fillable(['judul', 'pengarang', 'penerbit', 'tahun_terbit', 'jenis', 'mata_pelajaran_id', 'tingkat', 'jumlah_total', 'revisi_total', 'total_dicatat_pada', 'aktif', 'keterangan'])]
#[UseFactory(BukuFactory::class)]
class Buku extends Model
{
    /** @use HasFactory<BukuFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<MataPelajaran, $this>
     */
    public function mataPelajaran(): BelongsTo
    {
        return $this->belongsTo(MataPelajaran::class);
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
            'jenis' => JenisBuku::class,
            'tingkat' => Tingkat::class,
            'total_dicatat_pada' => 'datetime',
            'aktif' => 'boolean',
        ];
    }
}
