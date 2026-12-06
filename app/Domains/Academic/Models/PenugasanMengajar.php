<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Policies\PenugasanMengajarPolicy;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonInterface;
use Database\Factories\PenugasanMengajarFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A teacher teaching a subject in a rombel during one semester, with the
 * planned hours per week (jp). Written only through
 * PenugasanMengajarService. tahun_ajaran_id always equals the semester's and
 * the rombel's school year (enforced by foreign keys on both pairs).
 *
 * An assignment that ends keeps its row with tanggal_selesai and
 * catatan_selesai (a teacher who moves away); the replacement is a new
 * assignment. Running assignments: not ended, or ending today or later
 * (scope berjalan()). A teacher's assignments are read through
 * App\Domains\Academic\Services\PenugasanGuru.
 *
 * @property int $semester_id
 * @property int $tahun_ajaran_id
 * @property int $rombel_id
 * @property int $mata_pelajaran_id
 * @property int $ptk_id
 * @property int $jp
 * @property CarbonInterface|null $tanggal_selesai
 * @property string|null $catatan_selesai
 * @property Semester $semester
 * @property TahunAjaran $tahunAjaran
 * @property Rombel $rombel
 * @property MataPelajaran $mataPelajaran
 * @property Ptk $ptk
 */
#[Table('penugasan_mengajar')]
#[Fillable(['semester_id', 'tahun_ajaran_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id', 'jp', 'tanggal_selesai', 'catatan_selesai'])]
#[Hidden(['penanda_aktif'])]
#[UseFactory(PenugasanMengajarFactory::class)]
#[UsePolicy(PenugasanMengajarPolicy::class)]
class PenugasanMengajar extends Model
{
    /** @use HasFactory<PenugasanMengajarFactory> */
    use HasFactory, LabelDiLogAktivitas, LogsActivity;

    /**
     * @return BelongsTo<Semester, $this>
     */
    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    /**
     * @return BelongsTo<TahunAjaran, $this>
     */
    public function tahunAjaran(): BelongsTo
    {
        return $this->belongsTo(TahunAjaran::class);
    }

    /**
     * @return BelongsTo<Rombel, $this>
     */
    public function rombel(): BelongsTo
    {
        return $this->belongsTo(Rombel::class);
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
     * Sudah berakhir sebelum hari ini menurut jam sekolah (WaktuSekolah).
     */
    public function sudahBerakhir(): bool
    {
        return $this->tanggal_selesai !== null && $this->tanggal_selesai->toDateString() < app(WaktuSekolah::class)->hariIni();
    }

    /**
     * Assignments still running on $pada (default hari ini menurut
     * WaktuSekolah): not ended, or ending that day or later.
     *
     * @param  Builder<PenugasanMengajar>  $query
     */
    #[Scope]
    protected function berjalan(Builder $query, ?string $pada = null): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('penugasan_mengajar.tanggal_selesai')
            ->orWhereDate('penugasan_mengajar.tanggal_selesai', '>=', $pada ?? app(WaktuSekolah::class)->hariIni()));
    }

    /**
     * Create, the change of jp and delete are logged by the trait. Ending an
     * assignment is logged explicitly by PenugasanMengajarService, so
     * tanggal_selesai and catatan_selesai are left out here.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('akademik')
            ->logOnly(['semester_id', 'rombel_id', 'mata_pelajaran_id', 'ptk_id', 'jp'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Penugasan mengajar dibuat',
                'updated' => 'Penugasan mengajar diubah',
                'deleted' => 'Penugasan mengajar dihapus',
                default => "Penugasan mengajar {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'semester_id' => 'integer',
            'tahun_ajaran_id' => 'integer',
            'rombel_id' => 'integer',
            'mata_pelajaran_id' => 'integer',
            'ptk_id' => 'integer',
            'jp' => 'integer',
            'tanggal_selesai' => 'date',
        ];
    }
}
