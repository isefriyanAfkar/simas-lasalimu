<?php

namespace App\Domains\Kesiswaan\Models;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Total poin seorang siswa dalam satu tahun ajaran, beserta tahap tata
 * tertib yang berlaku. Turunan dari catatan_poin yang dihitung ulang oleh
 * Service; tidak pernah diubah dari layar.
 *
 * @property int $siswa_id
 * @property int $tahun_ajaran_id
 * @property int $total_pelanggaran
 * @property int $total_prestasi
 * @property TahapPoin|null $tahap
 */
#[Table('ringkasan_poin')]
#[Fillable(['siswa_id', 'tahun_ajaran_id', 'total_pelanggaran', 'total_prestasi', 'tahap'])]
class RingkasanPoin extends Model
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_pelanggaran' => 'integer',
            'total_prestasi' => 'integer',
            'tahap' => TahapPoin::class,
        ];
    }
}
