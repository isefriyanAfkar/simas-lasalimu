<?php

namespace App\Domains\Kesiswaan\Models;

use App\Domains\Kesiswaan\Enums\BabPoin;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Sub-bab tata tertib (misalnya "I.A KEPRIBADIAN"), atau kelompok khusus
 * Prestasi dan Saldo awal. Data acuan dari AturanPoinSeeder; tidak pernah
 * dihapus karena dirujuk aturan poin.
 *
 * Kolom bab berisi string kosong untuk kategori tanpa bab (prestasi dan saldo
 * awal), bukan NULL, supaya indeks unik (jenis, bab, kode) berlaku juga untuk
 * mereka: MariaDB menganggap tiap NULL berbeda. Properti bab membacanya
 * sebagai BabPoin atau null.
 *
 * @property JenisPoin $jenis
 * @property BabPoin|null $bab
 * @property string $kode
 * @property string $nama
 * @property bool $rahasia
 * @property int $urutan
 */
#[Table('kategori_poin')]
#[Fillable(['jenis', 'bab', 'kode', 'nama', 'rahasia', 'urutan'])]
class KategoriPoin extends Model
{
    use LogsActivity;

    /**
     * Kode kategori Prestasi.
     */
    public const string KODE_PRESTASI = 'P';

    /**
     * Kode kategori Saldo awal (jenis pelanggaran, tanpa bab).
     */
    public const string KODE_SALDO_AWAL = 'S';

    /**
     * Nama tampilan: "I.A KEPRIBADIAN" untuk sub-bab tata tertib, atau
     * namanya saja ("Prestasi", "Saldo awal") untuk kategori tanpa bab.
     */
    public function label(): string
    {
        return $this->bab === null ? $this->nama : "{$this->bab->value}.{$this->kode} {$this->nama}";
    }

    /**
     * @return HasMany<AturanPoin, $this>
     */
    public function aturan(): HasMany
    {
        return $this->hasMany(AturanPoin::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('kesiswaan')
            ->logOnly(['jenis', 'bab', 'kode', 'nama', 'rahasia', 'urutan'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Kategori poin dibuat',
                default => "Kategori poin {$eventName}",
            });
    }

    /**
     * @return Attribute<BabPoin|null, BabPoin|null>
     */
    protected function bab(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): ?BabPoin => is_string($value) ? BabPoin::tryFrom($value) : null,
            set: fn (BabPoin|string|null $value): string => $value instanceof BabPoin ? $value->value : ($value ?? ''),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jenis' => JenisPoin::class,
            'rahasia' => 'boolean',
            'urutan' => 'integer',
        ];
    }
}
