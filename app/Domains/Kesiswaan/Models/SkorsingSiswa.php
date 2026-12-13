<?php

namespace App\Domains\Kesiswaan\Models;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonInterface;
use Database\Factories\SkorsingSiswaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Skorsing seorang siswa pada rentang tanggal (kedua ujung termasuk) yang
 * dijatuhkan BK. Tahun ajaran dan rombel disalin saat dijatuhkan. Tidak
 * pernah diubah atau dihapus: skorsing yang salah dibatalkan
 * (dibatalkan_pada, alasan_batal). catatan dan alasan_batal adalah teks
 * bebas BK.
 *
 * @property int $siswa_id
 * @property int $tahun_ajaran_id
 * @property int $rombel_id
 * @property CarbonInterface $tanggal_mulai
 * @property CarbonInterface $tanggal_selesai
 * @property int|null $tindak_lanjut_poin_id
 * @property string|null $catatan
 * @property int $dicatat_oleh
 * @property CarbonInterface|null $dibatalkan_pada
 * @property int|null $dibatalkan_oleh
 * @property string|null $alasan_batal
 */
#[Table('skorsing_siswa')]
#[Fillable(['siswa_id', 'tahun_ajaran_id', 'rombel_id', 'tanggal_mulai', 'tanggal_selesai', 'tindak_lanjut_poin_id', 'catatan', 'dicatat_oleh', 'dibatalkan_pada', 'dibatalkan_oleh', 'alasan_batal'])]
#[UseFactory(SkorsingSiswaFactory::class)]
class SkorsingSiswa extends Model
{
    /** @use HasFactory<SkorsingSiswaFactory> */
    use HasFactory;

    public function dibatalkan(): bool
    {
        return $this->dibatalkan_pada !== null;
    }

    /**
     * @return BelongsTo<Siswa, $this>
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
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
     * @return BelongsTo<TindakLanjutPoin, $this>
     */
    public function tindakLanjut(): BelongsTo
    {
        return $this->belongsTo(TindakLanjutPoin::class, 'tindak_lanjut_poin_id');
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
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'dibatalkan_pada' => 'datetime',
        ];
    }
}
