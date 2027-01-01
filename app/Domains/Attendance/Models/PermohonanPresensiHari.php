<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\KeadaanAwal;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonInterface;
use Database\Factories\PermohonanPresensiHariFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu tanggal dalam permohonan. presensi_harian_id menunjuk catatan gerbang
 * yang ditulis untuk tanggal itu; diterapkan_pada menjadi batas bawah jam tap
 * yang ditolak karena izin ini. ditolak menandai tanggal yang permohonannya
 * ditolak operator.
 *
 * @property int $permohonan_presensi_id
 * @property int|null $siswa_id
 * @property int|null $ptk_id
 * @property CarbonInterface $tanggal
 * @property StatusPermohonanHari $status
 * @property string|null $alasan_lewat
 * @property KeadaanAwal|null $keadaan_awal
 * @property int|null $presensi_harian_id
 * @property CarbonInterface|null $diterapkan_pada
 * @property CarbonInterface|null $dibatalkan_pada
 * @property bool $ditolak
 * @property PermohonanPresensi $permohonan
 * @property Siswa|null $siswa
 * @property PresensiHarian|null $presensiHarian
 */
#[Table('permohonan_presensi_hari')]
#[Fillable([
    'permohonan_presensi_id', 'siswa_id', 'tanggal', 'status', 'alasan_lewat', 'keadaan_awal',
    'presensi_harian_id', 'diterapkan_pada', 'dibatalkan_pada', 'ditolak',
])]
#[UseFactory(PermohonanPresensiHariFactory::class)]
class PermohonanPresensiHari extends Model
{
    /** @use HasFactory<PermohonanPresensiHariFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'menunggu',
        'ditolak' => false,
    ];

    /**
     * @return BelongsTo<PermohonanPresensi, $this>
     */
    public function permohonan(): BelongsTo
    {
        return $this->belongsTo(PermohonanPresensi::class, 'permohonan_presensi_id');
    }

    /**
     * @return BelongsTo<Siswa, $this>
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    /**
     * @return BelongsTo<PresensiHarian, $this>
     */
    public function presensiHarian(): BelongsTo
    {
        return $this->belongsTo(PresensiHarian::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'status' => StatusPermohonanHari::class,
            'keadaan_awal' => KeadaanAwal::class,
            'diterapkan_pada' => 'datetime',
            'dibatalkan_pada' => 'datetime',
            'ditolak' => 'boolean',
        ];
    }
}
