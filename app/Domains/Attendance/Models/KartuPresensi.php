<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Policies\KartuPresensiPolicy;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonInterface;
use Database\Factories\KartuPresensiFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An attendance card of one student (siswa_id) or one staff member
 * (ptk_id). Written only through KartuPresensiService; a scanned code is
 * recognised through PengenalKartu. Never deleted: a card that is lost,
 * broken or replaced is deactivated (dinonaktifkan_pada, alasan_nonaktif).
 * kode is unique among active cards.
 *
 * @property JenisKartu $jenis
 * @property string $kode
 * @property int|null $siswa_id
 * @property int|null $ptk_id
 * @property CarbonInterface|null $dinonaktifkan_pada
 * @property AlasanNonaktifKartu|null $alasan_nonaktif
 * @property string|null $keterangan_nonaktif
 * @property Siswa|null $siswa
 * @property Ptk|null $ptk
 */
#[Table('kartu_presensi')]
#[Fillable(['jenis', 'kode', 'siswa_id', 'ptk_id', 'dinonaktifkan_pada', 'alasan_nonaktif', 'keterangan_nonaktif'])]
#[UseFactory(KartuPresensiFactory::class)]
#[UsePolicy(KartuPresensiPolicy::class)]
class KartuPresensi extends Model
{
    /** @use HasFactory<KartuPresensiFactory> */
    use HasFactory, LogsActivity;

    public function aktif(): bool
    {
        return $this->dinonaktifkan_pada === null;
    }

    public function kelompok(): KelompokPresensi
    {
        return $this->siswa_id !== null ? KelompokPresensi::Siswa : KelompokPresensi::Ptk;
    }

    /**
     * "Budi Santoso (NIS 2026000123)" or "Dra. Hafida, S.Pd. (guru/staf)".
     */
    public function labelPemegang(): string
    {
        if ($this->siswa !== null) {
            return "{$this->siswa->user->name} (NIS {$this->siswa->nis})";
        }

        return "{$this->ptk?->nama_lengkap} (guru/staf)";
    }

    /**
     * "Kartu RFID BC614E milik Budi Santoso (NIS 2026000123)".
     */
    public function labelLog(): string
    {
        return "Kartu {$this->jenis->label()} {$this->kode} milik {$this->labelPemegang()}";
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
     * Creating a card is logged by the trait; deactivating and replacing
     * are logged explicitly by KartuPresensiService, so the deactivation
     * fields are left out here.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('presensi')
            ->logOnly(['jenis', 'kode', 'siswa_id', 'ptk_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Kartu presensi dibuat',
                default => "Kartu presensi {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jenis' => JenisKartu::class,
            'dinonaktifkan_pada' => 'datetime',
            'alasan_nonaktif' => AlasanNonaktifKartu::class,
        ];
    }
}
