<?php

namespace App\Domains\Persuratan\Models;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Policies\SuratMasukPolicy;
use Carbon\CarbonInterface;
use Database\Factories\SuratMasukFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris register surat masuk. Hanya ditulis lewat SuratMasukService, yang
 * mencatat log aktivitas eksplisit, jadi model ini tidak memakai
 * LogsActivity. Nomor agenda adalah (tahun, urut).
 *
 * @property int $tahun
 * @property int $urut
 * @property CarbonInterface $tanggal_terima
 * @property string $nomor_surat
 * @property CarbonInterface $tanggal_surat
 * @property string $instansi_pengirim
 * @property string $hal
 * @property SifatSurat $sifat
 * @property string|null $pengantar_nama
 * @property string|null $pengantar_hp
 * @property string|null $nomor_paket
 * @property string|null $penerima_nama
 * @property string|null $pindaian
 * @property int $dicatat_oleh
 * @property CarbonInterface|null $dibatalkan_pada
 * @property int|null $dibatalkan_oleh
 * @property string|null $alasan_batal
 */
#[Table('surat_masuk')]
#[Fillable(['tahun', 'urut', 'tanggal_terima', 'nomor_surat', 'tanggal_surat', 'instansi_pengirim', 'hal', 'sifat', 'pengantar_nama', 'pengantar_hp', 'nomor_paket', 'penerima_nama', 'pindaian', 'dicatat_oleh', 'dibatalkan_pada', 'dibatalkan_oleh', 'alasan_batal'])]
#[UseFactory(SuratMasukFactory::class)]
#[UsePolicy(SuratMasukPolicy::class)]
class SuratMasuk extends Model
{
    /** @use HasFactory<SuratMasukFactory> */
    use HasFactory;

    public function sudahBatal(): bool
    {
        return $this->dibatalkan_pada !== null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pencatat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dicatat_oleh');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pembatal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dibatalkan_oleh');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sifat' => SifatSurat::class,
            'tahun' => 'integer',
            'urut' => 'integer',
            'tanggal_terima' => 'date',
            'tanggal_surat' => 'date',
            'dibatalkan_pada' => 'datetime',
        ];
    }
}
