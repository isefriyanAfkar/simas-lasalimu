<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\JenisPermohonan;
use App\Domains\Attendance\Enums\PemeriksaanPermohonan;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonInterface;
use Database\Factories\PermohonanPresensiFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Permohonan tidak hadir (izin atau sakit) untuk rentang tanggal. Satu baris
 * milik tepat satu orang (CHECK); rincian per tanggal ada di hari(). rombel_id
 * adalah rombel siswa saat dicatat. Hanya PermohonanPresensiService yang
 * menulis.
 *
 * @property int|null $siswa_id
 * @property int|null $ptk_id
 * @property int $tahun_ajaran_id
 * @property int|null $rombel_id
 * @property JenisPermohonan $jenis
 * @property CarbonInterface $tanggal_mulai
 * @property CarbonInterface $tanggal_selesai
 * @property string $alasan
 * @property string|null $bukti_path
 * @property int|null $diajukan_oleh
 * @property PemeriksaanPermohonan $pemeriksaan
 * @property int|null $diperiksa_oleh
 * @property CarbonInterface|null $diperiksa_pada
 * @property string|null $alasan_penolakan
 * @property int|null $dibatalkan_oleh
 * @property CarbonInterface|null $dibatalkan_pada
 * @property Siswa|null $siswa
 * @property Rombel|null $rombel
 * @property Collection<int, PermohonanPresensiHari> $hari
 */
#[Table('permohonan_presensi')]
#[Fillable([
    'siswa_id', 'tahun_ajaran_id', 'rombel_id', 'jenis', 'tanggal_mulai', 'tanggal_selesai', 'alasan', 'bukti_path',
    'diajukan_oleh', 'pemeriksaan', 'diperiksa_oleh', 'diperiksa_pada', 'alasan_penolakan', 'dibatalkan_oleh', 'dibatalkan_pada',
])]
#[UseFactory(PermohonanPresensiFactory::class)]
class PermohonanPresensi extends Model
{
    /** @use HasFactory<PermohonanPresensiFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'pemeriksaan' => 'belum_diperiksa',
    ];

    /**
     * Yang masih menunggu diperiksa operator: belum diperiksa dan belum
     * dibatalkan. Dipakai urutan, filter, dan angka di menu operator.
     *
     * @param  Builder<PermohonanPresensi>  $query
     */
    #[Scope]
    protected function menungguPemeriksaan(Builder $query): void
    {
        $query->where('pemeriksaan', PemeriksaanPermohonan::BelumDiperiksa->value)->whereNull('dibatalkan_pada');
    }

    /**
     * "Permohonan #12": keterangan yang ditulis ke presensi gerbang dan log.
     * Sengaja tanpa alasan izin.
     */
    public function penanda(): string
    {
        return "Permohonan #{$this->getKey()}";
    }

    /**
     * @return HasMany<PermohonanPresensiHari, $this>
     */
    public function hari(): HasMany
    {
        return $this->hasMany(PermohonanPresensiHari::class)->orderBy('tanggal');
    }

    /**
     * @return BelongsTo<Siswa, $this>
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    /**
     * @return BelongsTo<Rombel, $this>
     */
    public function rombel(): BelongsTo
    {
        return $this->belongsTo(Rombel::class);
    }

    /**
     * @return BelongsTo<TahunAjaran, $this>
     */
    public function tahunAjaran(): BelongsTo
    {
        return $this->belongsTo(TahunAjaran::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pengaju(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diajukan_oleh');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pemeriksa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diperiksa_oleh');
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
            'jenis' => JenisPermohonan::class,
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'pemeriksaan' => PemeriksaanPermohonan::class,
            'diperiksa_pada' => 'datetime',
            'dibatalkan_pada' => 'datetime',
        ];
    }
}
