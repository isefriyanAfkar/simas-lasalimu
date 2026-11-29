<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Policies\PresensiHarianPolicy;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonInterface;
use Database\Factories\PresensiHarianFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's attendance on one day (unique per student or staff member
 * and date). Written only through PresensiGerbangService (scans, manual
 * entries, corrections, the end-of-day closing). Times are "HH:MM:SS" on
 * the school's clock; menit_terlambat is whole minutes after the arrival
 * limit, null without an arrival time. rombel_id is the student's rombel
 * on that day.
 *
 * @property KelompokPresensi $kelompok
 * @property int|null $siswa_id
 * @property int|null $ptk_id
 * @property CarbonInterface $tanggal
 * @property StatusPresensi $status
 * @property string|null $jam_masuk
 * @property string|null $jam_pulang
 * @property int|null $menit_terlambat
 * @property SumberPresensi $sumber
 * @property string|null $keterangan
 * @property int|null $rombel_id
 * @property int|null $dicatat_oleh
 * @property int|null $diubah_oleh
 * @property Siswa|null $siswa
 * @property Ptk|null $ptk
 * @property Rombel|null $rombel
 */
#[Table('presensi_harian')]
#[Fillable(['kelompok', 'siswa_id', 'ptk_id', 'tanggal', 'status', 'jam_masuk', 'jam_pulang', 'menit_terlambat', 'sumber', 'keterangan', 'rombel_id', 'dicatat_oleh', 'diubah_oleh'])]
#[UseFactory(PresensiHarianFactory::class)]
#[UsePolicy(PresensiHarianPolicy::class)]
class PresensiHarian extends Model
{
    /** @use HasFactory<PresensiHarianFactory> */
    use HasFactory;

    /**
     * "Budi Santoso (NIS 2026000123)" or the staff member's full name.
     */
    public function labelOrang(): string
    {
        if ($this->siswa !== null) {
            return "{$this->siswa->user->name} (NIS {$this->siswa->nis})";
        }

        return (string) $this->ptk?->nama_lengkap;
    }

    /**
     * @return BelongsTo<Siswa, $this>
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    /**
     * @return BelongsTo<Ptk, $this>
     */
    public function ptk(): BelongsTo
    {
        return $this->belongsTo(Ptk::class);
    }

    /**
     * @return BelongsTo<Rombel, $this>
     */
    public function rombel(): BelongsTo
    {
        return $this->belongsTo(Rombel::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pencatat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dicatat_oleh');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kelompok' => KelompokPresensi::class,
            'tanggal' => 'date',
            'status' => StatusPresensi::class,
            'menit_terlambat' => 'integer',
            'sumber' => SumberPresensi::class,
        ];
    }
}
