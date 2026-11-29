<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\KelompokPresensi;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One closed day of one group. Written only by PenutupanPresensiService.
 *
 * @property CarbonInterface $tanggal
 * @property KelompokPresensi $kelompok
 * @property bool $hari_sekolah
 * @property int $jumlah_alpa
 * @property int $jumlah_tanpa_pulang
 * @property CarbonInterface $ditutup_pada
 */
#[Table('penutupan_presensi')]
#[Fillable(['tanggal', 'kelompok', 'hari_sekolah', 'jumlah_alpa', 'jumlah_tanpa_pulang', 'ditutup_pada'])]
class PenutupanPresensi extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'kelompok' => KelompokPresensi::class,
            'hari_sekolah' => 'boolean',
            'jumlah_alpa' => 'integer',
            'jumlah_tanpa_pulang' => 'integer',
            'ditutup_pada' => 'datetime',
        ];
    }
}
