<?php

namespace App\Domains\Kesiswaan\Models;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu kejadian poin seorang siswa. Rombel, tahun ajaran, semester, poin,
 * dan rahasia disalin saat dicatat, sehingga catatan lama tidak berubah
 * kalau siswa pindah rombel atau bobot aturan diubah. Tidak pernah dihapus:
 * catatan yang salah dibatalkan (dibatalkan_pada, alasan_batal).
 *
 * penanda_aktif adalah kolom virtual (1 selama belum dibatalkan, NULL
 * sesudahnya) yang membuat indeks unik (siswa, tanggal, pemicu) hanya
 * berlaku untuk catatan yang aktif. Catatan manual tidak punya pemicu
 * sehingga boleh kembar.
 *
 * @property JenisPoin $jenis
 * @property int $siswa_id
 * @property int $tahun_ajaran_id
 * @property int $semester_id
 * @property int $rombel_id
 * @property int $aturan_poin_id
 * @property CarbonInterface $tanggal
 * @property int $poin
 * @property bool $rahasia
 * @property SumberPoin $sumber
 * @property PemicuPoin|null $pemicu
 * @property int|null $jumlah_blok
 * @property string|null $keterangan
 * @property int|null $dicatat_oleh
 * @property CarbonInterface|null $dibatalkan_pada
 * @property int|null $dibatalkan_oleh
 * @property string|null $alasan_batal
 */
#[Table('catatan_poin')]
#[Fillable(['jenis', 'siswa_id', 'tahun_ajaran_id', 'semester_id', 'rombel_id', 'aturan_poin_id', 'tanggal', 'poin', 'rahasia', 'sumber', 'pemicu', 'jumlah_blok', 'keterangan', 'dicatat_oleh', 'dibatalkan_pada', 'dibatalkan_oleh', 'alasan_batal'])]
class CatatanPoin extends Model
{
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
     * @return BelongsTo<Semester, $this>
     */
    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    /**
     * @return BelongsTo<Rombel, $this>
     */
    public function rombel(): BelongsTo
    {
        return $this->belongsTo(Rombel::class);
    }

    /**
     * @return BelongsTo<AturanPoin, $this>
     */
    public function aturan(): BelongsTo
    {
        return $this->belongsTo(AturanPoin::class, 'aturan_poin_id');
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
            'jenis' => JenisPoin::class,
            'tanggal' => 'date',
            'poin' => 'integer',
            'rahasia' => 'boolean',
            'sumber' => SumberPoin::class,
            'pemicu' => PemicuPoin::class,
            'jumlah_blok' => 'integer',
            'dibatalkan_pada' => 'datetime',
        ];
    }
}
