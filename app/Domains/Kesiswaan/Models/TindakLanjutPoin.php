<?php

namespace App\Domains\Kesiswaan\Models;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tindak lanjut BK atas satu tahap tata tertib yang dicapai seorang siswa
 * dalam satu tahun ajaran: paling banyak satu baris per siswa, tahun ajaran,
 * dan tahap. total_saat_tercapai adalah total poin ketika tahap tercapai.
 *
 * @property int $siswa_id
 * @property int $tahun_ajaran_id
 * @property TahapPoin $tahap
 * @property int $total_saat_tercapai
 * @property CarbonInterface $tercapai_pada
 * @property StatusTindakLanjut $status
 * @property CarbonInterface|null $tanggal_tindakan
 * @property int|null $ditangani_oleh
 * @property string|null $hasil
 * @property string|null $catatan
 * @property string|null $nomor_surat
 * @property string|null $alasan_gugur
 * @property CarbonInterface|null $gugur_pada
 */
#[Table('tindak_lanjut_poin')]
#[Fillable(['siswa_id', 'tahun_ajaran_id', 'tahap', 'total_saat_tercapai', 'tercapai_pada', 'status', 'tanggal_tindakan', 'ditangani_oleh', 'hasil', 'catatan', 'nomor_surat', 'alasan_gugur', 'gugur_pada'])]
class TindakLanjutPoin extends Model
{
    /**
     * @return BelongsTo<Siswa, $this>
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    /**
     * @return BelongsTo<TahunAjaran, $this>
     */
    public function tahunAjaran(): BelongsTo
    {
        return $this->belongsTo(TahunAjaran::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function penangan(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditangani_oleh');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tahap' => TahapPoin::class,
            'total_saat_tercapai' => 'integer',
            'tercapai_pada' => 'datetime',
            'status' => StatusTindakLanjut::class,
            'tanggal_tindakan' => 'date',
            'gugur_pada' => 'datetime',
        ];
    }
}
