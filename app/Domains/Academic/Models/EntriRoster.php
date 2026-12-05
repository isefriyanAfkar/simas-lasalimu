<?php

namespace App\Domains\Academic\Models;

use App\Domains\Foundation\Enums\Hari;
use Database\Factories\EntriRosterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu jam pelajaran dalam sebuah versi roster: hari, jam ke-, dan tepat
 * satu sumber, penugasan mengajar atau kelompok mapel pilihan (dijaga
 * RosterService dan CHECK di database). Pesertanya tidak disimpan. Ditulis
 * hanya lewat RosterService dan dibaca modul lain hanya lewat
 * JadwalPelajaran.
 *
 * @property int $versi_roster_id
 * @property Hari $hari
 * @property int $jam_ke
 * @property int|null $penugasan_mengajar_id
 * @property int|null $kelompok_mapel_pilihan_id
 * @property VersiRoster $versiRoster
 * @property PenugasanMengajar|null $penugasanMengajar
 * @property KelompokMapelPilihan|null $kelompokMapelPilihan
 */
#[Table('entri_roster')]
#[Fillable(['versi_roster_id', 'hari', 'jam_ke', 'penugasan_mengajar_id', 'kelompok_mapel_pilihan_id'])]
#[UseFactory(EntriRosterFactory::class)]
class EntriRoster extends Model
{
    /** @use HasFactory<EntriRosterFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<VersiRoster, $this>
     */
    public function versiRoster(): BelongsTo
    {
        return $this->belongsTo(VersiRoster::class);
    }

    /**
     * @return BelongsTo<PenugasanMengajar, $this>
     */
    public function penugasanMengajar(): BelongsTo
    {
        return $this->belongsTo(PenugasanMengajar::class);
    }

    /**
     * @return BelongsTo<KelompokMapelPilihan, $this>
     */
    public function kelompokMapelPilihan(): BelongsTo
    {
        return $this->belongsTo(KelompokMapelPilihan::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'versi_roster_id' => 'integer',
            'hari' => Hari::class,
            'jam_ke' => 'integer',
            'penugasan_mengajar_id' => 'integer',
            'kelompok_mapel_pilihan_id' => 'integer',
        ];
    }
}
