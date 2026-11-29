<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\HasilScan;
use App\Domains\Attendance\Enums\JenisPresensi;
use App\Domains\Attendance\Enums\MetodeScan;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One scan as it came in, refused ones included. Written only by
 * PresensiGerbangService, and never changed or deleted: updating or
 * deleting a row throws.
 *
 * @property JenisPresensi $jenis
 * @property CarbonInterface $dipindai_pada
 * @property CarbonInterface $tanggal
 * @property string $kode_dibaca
 * @property string|null $kode_normal
 * @property int|null $kartu_presensi_id
 * @property int|null $siswa_id
 * @property int|null $ptk_id
 * @property MetodeScan $metode
 * @property HasilScan $hasil
 * @property string $pesan
 * @property int|null $presensi_harian_id
 * @property int|null $perangkat_user_id
 */
#[Table('scan_presensi')]
#[Fillable(['jenis', 'dipindai_pada', 'tanggal', 'kode_dibaca', 'kode_normal', 'kartu_presensi_id', 'siswa_id', 'ptk_id', 'metode', 'hasil', 'pesan', 'presensi_harian_id', 'perangkat_user_id'])]
class ScanPresensi extends Model
{
    public const ?string UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Catatan scan presensi tidak pernah diubah.'));
        static::deleting(fn (): never => throw new LogicException('Catatan scan presensi tidak pernah dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jenis' => JenisPresensi::class,
            'dipindai_pada' => 'datetime',
            'tanggal' => 'date',
            'metode' => MetodeScan::class,
            'hasil' => HasilScan::class,
        ];
    }
}
