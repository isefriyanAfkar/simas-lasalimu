<?php

namespace App\Domains\Kesiswaan\Models;

use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Policies\AturanPoinPolicy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Satu butir tata tertib dengan bobot poinnya (atau satu butir prestasi),
 * misalnya "I.A.1". Data acuan dari AturanPoinSeeder; butir yang tidak
 * dipakai lagi dinonaktifkan (dinonaktifkan_pada), tidak dihapus, karena
 * dirujuk catatan poin. pemicu_otomatis mengikat butir pada satu kejadian
 * presensi (paling banyak satu butir per pemicu). Butir saldo awal
 * (KODE_SALDO_AWAL) hanya dipakai untuk memindahkan poin dari aplikasi lama.
 *
 * @property int $kategori_poin_id
 * @property string $kode
 * @property string $uraian
 * @property int $poin
 * @property PemicuPoin|null $pemicu_otomatis
 * @property int $urutan
 * @property CarbonInterface|null $dinonaktifkan_pada
 * @property KategoriPoin $kategori
 */
#[Table('aturan_poin')]
#[UsePolicy(AturanPoinPolicy::class)]
#[Fillable(['kategori_poin_id', 'kode', 'uraian', 'poin', 'pemicu_otomatis', 'urutan', 'dinonaktifkan_pada'])]
class AturanPoin extends Model
{
    use LogsActivity;

    /**
     * Kode butir khusus untuk catatan saldo awal poin dari aplikasi lama.
     */
    public const string KODE_SALDO_AWAL = 'SALDO-AWAL';

    public function aktif(): bool
    {
        return $this->dinonaktifkan_pada === null;
    }

    /**
     * @return BelongsTo<KategoriPoin, $this>
     */
    public function kategori(): BelongsTo
    {
        return $this->belongsTo(KategoriPoin::class, 'kategori_poin_id');
    }

    /**
     * @return HasMany<CatatanPoin, $this>
     */
    public function catatan(): HasMany
    {
        return $this->hasMany(CatatanPoin::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('kesiswaan')
            ->logOnly(['kode', 'uraian', 'poin', 'pemicu_otomatis', 'urutan', 'dinonaktifkan_pada'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Aturan poin dibuat',
                default => "Aturan poin {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'poin' => 'integer',
            'pemicu_otomatis' => PemicuPoin::class,
            'urutan' => 'integer',
            'dinonaktifkan_pada' => 'datetime',
        ];
    }
}
