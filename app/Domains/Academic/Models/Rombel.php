<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Policies\RombelPolicy;
use Database\Factories\RombelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A study group (rombongan belajar) in one school year. Written only through
 * RombelService.
 *
 * Its name is never typed or stored: it is built from tingkat and penanda
 * ("X-A", "XI-C", "X-1"). Every module (schedules, journals, attendance)
 * reads it through $rombel->nama, or Rombel::namaDari() when it has no
 * model.
 *
 * @property int $tahun_ajaran_id
 * @property Tingkat $tingkat
 * @property string $penanda
 * @property int|null $nomor old number, filled only for rombel made before penanda; never written
 * @property int|null $kapasitas
 * @property-read string $nama
 * @property TahunAjaran $tahunAjaran
 */
#[Table('rombel')]
#[Fillable(['tahun_ajaran_id', 'tingkat', 'penanda', 'kapasitas'])]
#[UseFactory(RombelFactory::class)]
#[UsePolicy(RombelPolicy::class)]
class Rombel extends Model
{
    /** @use HasFactory<RombelFactory> */
    use HasFactory, LabelDiLogAktivitas, LogsActivity;

    /**
     * The one standard way to name a study group: Roman grade, a dash, the
     * penanda. "X-A", "XI-C", "X-1".
     */
    public static function namaDari(Tingkat $tingkat, string $penanda): string
    {
        return "{$tingkat->label()}-{$penanda}";
    }

    /**
     * @return BelongsTo<TahunAjaran, $this>
     */
    public function tahunAjaran(): BelongsTo
    {
        return $this->belongsTo(TahunAjaran::class);
    }

    /**
     * Every placement in this rombel, including students who already left.
     * Members are read through RombelSiswa.
     *
     * @return HasMany<PenempatanRombel, $this>
     */
    public function penempatan(): HasMany
    {
        return $this->hasMany(PenempatanRombel::class);
    }

    /**
     * The rombel's homeroom teachers, the active one and its history.
     * Written only through WaliKelasService.
     *
     * @return HasMany<WaliKelas, $this>
     */
    public function waliKelas(): HasMany
    {
        return $this->hasMany(WaliKelas::class);
    }

    /**
     * Display order: by tingkat, then by penanda, shorter first, so numbers
     * keep number order (X-2 before X-10) and letters alphabetical order
     * (X-A before X-B).
     *
     * @param  Builder<Rombel>  $query
     */
    #[Scope]
    protected function urutanTampilan(Builder $query): void
    {
        $query->orderBy('rombel.tingkat')->orderByRaw('CHAR_LENGTH(rombel.penanda)')->orderBy('rombel.penanda');
    }

    /**
     * @return Attribute<string, never>
     */
    protected function nama(): Attribute
    {
        return Attribute::get(fn (): string => self::namaDari($this->tingkat, $this->penanda));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('akademik')
            ->logOnly(['tahun_ajaran_id', 'tingkat', 'penanda', 'kapasitas'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Rombel dibuat',
                'updated' => 'Rombel diubah',
                'deleted' => 'Rombel dihapus',
                default => "Rombel {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tahun_ajaran_id' => 'integer',
            'tingkat' => Tingkat::class,
            'penanda' => 'string',
            'nomor' => 'integer',
            'kapasitas' => 'integer',
        ];
    }
}
