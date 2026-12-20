<?php

namespace App\Domains\Perpustakaan\Models;

use App\Domains\Academic\Models\Rombel;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use Database\Factories\PinjamanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Hanya ditulis lewat PeminjamanService dan PengembalianService. Satu
 * eksemplar untuk satu peminjam (siswa atau PTK, tepat satu); rombel dan
 * tahun ajaran disalin saat dipinjam. Tidak pernah dihapus.
 *
 * @property int $buku_id
 * @property JenisPinjaman $jenis
 * @property int|null $siswa_id
 * @property int|null $ptk_id
 * @property int|null $rombel_id
 * @property int $tahun_ajaran_id
 * @property int|null $kelompok_pinjaman_id
 * @property Carbon $tanggal_pinjam
 * @property Carbon $jatuh_tempo
 * @property StatusPinjaman $status
 * @property Carbon|null $tanggal_kembali
 * @property KondisiKembali|null $kondisi_kembali
 * @property Carbon|null $dinyatakan_hilang_pada
 * @property int|null $revisi_total_saat_hilang
 * @property int $dicatat_oleh
 * @property int|null $ditutup_oleh
 * @property string|null $catatan
 * @property Buku $buku
 * @property Siswa|null $siswa
 * @property Ptk|null $ptk
 * @property Rombel|null $rombel
 */
#[Table('pinjaman')]
#[Fillable(['buku_id', 'jenis', 'siswa_id', 'ptk_id', 'rombel_id', 'tahun_ajaran_id', 'kelompok_pinjaman_id', 'tanggal_pinjam', 'jatuh_tempo', 'status', 'tanggal_kembali', 'kondisi_kembali', 'dinyatakan_hilang_pada', 'revisi_total_saat_hilang', 'dicatat_oleh', 'ditutup_oleh', 'catatan'])]
#[UseFactory(PinjamanFactory::class)]
class Pinjaman extends Model
{
    /** @use HasFactory<PinjamanFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Buku, $this>
     */
    public function buku(): BelongsTo
    {
        return $this->belongsTo(Buku::class);
    }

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
     * @return BelongsTo<KelompokPinjaman, $this>
     */
    public function kelompokPinjaman(): BelongsTo
    {
        return $this->belongsTo(KelompokPinjaman::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jenis' => JenisPinjaman::class,
            'status' => StatusPinjaman::class,
            'kondisi_kembali' => KondisiKembali::class,
            'tanggal_pinjam' => 'date',
            'jatuh_tempo' => 'date',
            'tanggal_kembali' => 'date',
            'dinyatakan_hilang_pada' => 'datetime',
        ];
    }
}
