<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Attendance\Enums\AsalStatusKehadiran;
use App\Domains\Attendance\Enums\PenandaKehadiran;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kehadiran seorang siswa di satu pertemuan, ditulis hanya lewat
 * JurnalMengajarService dan PenutupanJurnalService. rombel_id adalah rombel
 * siswa saat jurnal disimpan. asal_status menyebut siapa yang menetapkan
 * status (null untuk baris lama sebelum kolom itu ada).
 *
 * @property int $pertemuan_kelas_id
 * @property int $siswa_id
 * @property int $rombel_id
 * @property StatusKehadiranKelas $status
 * @property AsalStatusKehadiran|null $asal_status
 * @property PenandaKehadiran|null $penanda
 * @property Siswa $siswa
 */
#[Table('kehadiran_kelas')]
#[Fillable(['pertemuan_kelas_id', 'siswa_id', 'rombel_id', 'status', 'asal_status', 'penanda'])]
class KehadiranKelas extends Model
{
    /**
     * @return BelongsTo<PertemuanKelas, $this>
     */
    public function pertemuan(): BelongsTo
    {
        return $this->belongsTo(PertemuanKelas::class, 'pertemuan_kelas_id');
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StatusKehadiranKelas::class,
            'asal_status' => AsalStatusKehadiran::class,
            'penanda' => PenandaKehadiran::class,
        ];
    }
}
