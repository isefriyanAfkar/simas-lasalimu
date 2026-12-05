<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Enums\StatusVersiRoster;
use App\Domains\Academic\Policies\VersiRosterPolicy;
use Carbon\CarbonInterface;
use Database\Factories\VersiRosterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu versi roster pelajaran sebuah semester: draf, atau terbit mulai
 * berlaku_mulai. Isi versi terbit tidak pernah berubah; revisi adalah draf
 * baru. Ditulis hanya lewat RosterService dan dibaca modul lain hanya lewat
 * JadwalPelajaran. Setiap perubahan dicatat eksplisit oleh RosterService,
 * jadi model ini tidak memakai LogsActivity.
 *
 * @property int $semester_id
 * @property StatusVersiRoster $status
 * @property CarbonInterface|null $berlaku_mulai
 * @property int|null $disalin_dari_id
 * @property Semester $semester
 * @property VersiRoster|null $disalinDari
 * @property-read Collection<int, EntriRoster> $entri
 */
#[Table('versi_roster')]
#[Fillable(['semester_id', 'status', 'berlaku_mulai', 'disalin_dari_id'])]
#[Hidden(['penanda_draf', 'tanggal_terbit'])]
#[UseFactory(VersiRosterFactory::class)]
#[UsePolicy(VersiRosterPolicy::class)]
class VersiRoster extends Model
{
    /** @use HasFactory<VersiRosterFactory> */
    use HasFactory, LabelDiLogAktivitas;

    /**
     * @return BelongsTo<Semester, $this>
     */
    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    /**
     * @return BelongsTo<VersiRoster, $this>
     */
    public function disalinDari(): BelongsTo
    {
        return $this->belongsTo(self::class, 'disalin_dari_id');
    }

    /**
     * @return HasMany<EntriRoster, $this>
     */
    public function entri(): HasMany
    {
        return $this->hasMany(EntriRoster::class);
    }

    public function draf(): bool
    {
        return $this->status === StatusVersiRoster::Draf;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'semester_id' => 'integer',
            'status' => StatusVersiRoster::class,
            'berlaku_mulai' => 'date:Y-m-d',
            'disalin_dari_id' => 'integer',
        ];
    }
}
