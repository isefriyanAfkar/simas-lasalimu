<?php

namespace App\Domains\Attendance\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Satu tanggal jurnal mengajar yang sudah ditutup. Ditulis hanya oleh
 * PenutupanJurnalService.
 *
 * @property CarbonInterface $tanggal
 * @property bool $ada_pelajaran
 * @property int $jumlah_tidak_terisi
 * @property int $jumlah_alpa
 * @property int $jumlah_bolos
 * @property CarbonInterface $ditutup_pada
 */
#[Table('penutupan_jurnal')]
#[Fillable(['tanggal', 'ada_pelajaran', 'jumlah_tidak_terisi', 'jumlah_alpa', 'jumlah_bolos', 'ditutup_pada'])]
class PenutupanJurnal extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'ada_pelajaran' => 'boolean',
            'jumlah_tidak_terisi' => 'integer',
            'jumlah_alpa' => 'integer',
            'jumlah_bolos' => 'integer',
            'ditutup_pada' => 'datetime',
        ];
    }
}
