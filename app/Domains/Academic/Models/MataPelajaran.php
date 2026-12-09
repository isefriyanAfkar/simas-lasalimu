<?php

namespace App\Domains\Academic\Models;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Policies\MataPelajaranPolicy;
use Database\Factories\MataPelajaranFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Hanya ditulis lewat MataPelajaranService. Tidak pernah dihapus: mapel yang
 * tidak lagi diajarkan dinonaktifkan, dan bisa diaktifkan lagi. layanan
 * hanya terisi untuk mapel berjenis Layanan (BK atau perpustakaan).
 *
 * @property string $kode
 * @property string $nama
 * @property JenisMapel $jenis
 * @property LayananMapel|null $layanan
 * @property int|null $urutan
 * @property bool $status_aktif
 */
#[Table('mata_pelajaran')]
#[Fillable(['kode', 'nama', 'jenis', 'layanan', 'urutan', 'status_aktif'])]
#[UseFactory(MataPelajaranFactory::class)]
#[UsePolicy(MataPelajaranPolicy::class)]
class MataPelajaran extends Model
{
    /** @use HasFactory<MataPelajaranFactory> */
    use HasFactory, LogsActivity;

    /**
     * Display order: by urutan (empty last), then by nama.
     *
     * @param  Builder<MataPelajaran>  $query
     */
    #[Scope]
    protected function urutanTampilan(Builder $query): void
    {
        $query
            ->orderByRaw('urutan is null')
            ->orderBy('urutan')
            ->orderBy('nama');
    }

    /**
     * Tambah dan ubah biasa dicatat trait. Menonaktifkan dan mengaktifkan
     * dicatat eksplisit oleh MataPelajaranService, jadi status_aktif tidak
     * ikut di sini.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('akademik')
            ->logOnly(['kode', 'nama', 'jenis', 'layanan', 'urutan'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Mata pelajaran dibuat',
                'updated' => 'Mata pelajaran diubah',
                'deleted' => 'Mata pelajaran dihapus',
                default => "Mata pelajaran {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jenis' => JenisMapel::class,
            'layanan' => LayananMapel::class,
            'urutan' => 'integer',
            'status_aktif' => 'boolean',
        ];
    }
}
