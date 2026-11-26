<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Policies\KelompokMapelPilihanPolicy;
use App\Domains\People\Models\Ptk;
use Database\Factories\KelompokMapelPilihanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A group of students who chose a subject of kind pilihan ("BIO 1"), in one
 * semester and tingkat, with one teacher, planned JP per week and an
 * optional capacity. Written only through KelompokMapelPilihanService.
 * Groups are formed again every semester; members are never copied.
 * Its members are read through App\Domains\Academic\Services\PenugasanGuru.
 *
 * @property int $semester_id
 * @property Tingkat $tingkat
 * @property int $mata_pelajaran_id
 * @property string $nama
 * @property int $ptk_id
 * @property int $jp
 * @property int|null $kapasitas
 * @property Semester $semester
 * @property MataPelajaran $mataPelajaran
 * @property Ptk $ptk
 */
#[Table('kelompok_mapel_pilihan')]
#[Fillable(['semester_id', 'tingkat', 'mata_pelajaran_id', 'nama', 'ptk_id', 'jp', 'kapasitas'])]
#[UseFactory(KelompokMapelPilihanFactory::class)]
#[UsePolicy(KelompokMapelPilihanPolicy::class)]
class KelompokMapelPilihan extends Model
{
    /** @use HasFactory<KelompokMapelPilihanFactory> */
    use HasFactory, LabelDiLogAktivitas, LogsActivity;

    /**
     * @return BelongsTo<Semester, $this>
     */
    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    /**
     * @return BelongsTo<MataPelajaran, $this>
     */
    public function mataPelajaran(): BelongsTo
    {
        return $this->belongsTo(MataPelajaran::class);
    }

    /**
     * @return BelongsTo<Ptk, $this>
     */
    public function ptk(): BelongsTo
    {
        return $this->belongsTo(Ptk::class);
    }

    /**
     * Every member, students who left included (history).
     *
     * @return HasMany<AnggotaKelompokMapelPilihan, $this>
     */
    public function anggota(): HasMany
    {
        return $this->hasMany(AnggotaKelompokMapelPilihan::class, 'kelompok_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('akademik')
            ->logOnly(['semester_id', 'tingkat', 'mata_pelajaran_id', 'nama', 'ptk_id', 'jp', 'kapasitas'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Kelompok mapel pilihan dibuat',
                'updated' => 'Kelompok mapel pilihan diubah',
                'deleted' => 'Kelompok mapel pilihan dihapus',
                default => "Kelompok mapel pilihan {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'semester_id' => 'integer',
            'tingkat' => Tingkat::class,
            'mata_pelajaran_id' => 'integer',
            'ptk_id' => 'integer',
            'jp' => 'integer',
            'kapasitas' => 'integer',
        ];
    }
}
