<?php

namespace App\Domains\Academic\Models;

use App\Domains\People\Models\Siswa;
use Database\Factories\AnggotaKelompokMapelPilihanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student in a group of a subject of kind pilihan. semester_id and
 * mata_pelajaran_id always equal the group's (a foreign key on all three),
 * so a unique index keeps a student in at most one group per subject per
 * semester. Written only through KelompokMapelPilihanService, which logs
 * every change explicitly with the student as subject. A member who leaves
 * school stays as history.
 *
 * @property int $kelompok_id
 * @property int $semester_id
 * @property int $mata_pelajaran_id
 * @property int $siswa_id
 * @property KelompokMapelPilihan $kelompok
 * @property Siswa $siswa
 */
#[Table('anggota_kelompok_mapel_pilihan')]
#[Fillable(['kelompok_id', 'semester_id', 'mata_pelajaran_id', 'siswa_id'])]
#[UseFactory(AnggotaKelompokMapelPilihanFactory::class)]
class AnggotaKelompokMapelPilihan extends Model
{
    /** @use HasFactory<AnggotaKelompokMapelPilihanFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<KelompokMapelPilihan, $this>
     */
    public function kelompok(): BelongsTo
    {
        return $this->belongsTo(KelompokMapelPilihan::class, 'kelompok_id');
    }

    /**
     * @return BelongsTo<Siswa, $this>
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kelompok_id' => 'integer',
            'semester_id' => 'integer',
            'mata_pelajaran_id' => 'integer',
            'siswa_id' => 'integer',
        ];
    }
}
