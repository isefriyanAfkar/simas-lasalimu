<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Policies\PenggantianGuruPolicy;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonInterface;
use Database\Factories\PenggantianGuruFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Penunjukan guru pengganti untuk satu blok terjadwal pada satu tanggal.
 * Ditulis hanya lewat JurnalMengajarService dan dibaca lewat
 * PertemuanGuru; jam dan sasaran disalin dari blok saat ditunjuk.
 *
 * @property int $semester_id
 * @property CarbonInterface $tanggal
 * @property int $jam_mulai_ke
 * @property int $jam_selesai_ke
 * @property int|null $rombel_id
 * @property int|null $kelompok_mapel_pilihan_id
 * @property int $mata_pelajaran_id
 * @property int $ptk_asal_id
 * @property int $ptk_pengganti_id
 * @property AlasanTidakTerlaksana $alasan
 * @property string|null $keterangan_alasan
 * @property int|null $ditunjuk_oleh
 * @property Rombel|null $rombel
 * @property KelompokMapelPilihan|null $kelompokMapelPilihan
 * @property MataPelajaran $mataPelajaran
 * @property Ptk $ptkAsal
 * @property Ptk $ptkPengganti
 */
#[Table('penggantian_guru')]
#[Fillable(['semester_id', 'tanggal', 'jam_mulai_ke', 'jam_selesai_ke', 'rombel_id', 'kelompok_mapel_pilihan_id', 'mata_pelajaran_id', 'ptk_asal_id', 'ptk_pengganti_id', 'alasan', 'keterangan_alasan', 'ditunjuk_oleh'])]
#[UseFactory(PenggantianGuruFactory::class)]
#[UsePolicy(PenggantianGuruPolicy::class)]
class PenggantianGuru extends Model
{
    /** @use HasFactory<PenggantianGuruFactory> */
    use HasFactory;

    /**
     * "X-A · Matematika", atau "Kelompok PJOK 1 · Pendidikan Jasmani",
     * seperti BlokPertemuan::label.
     */
    public function label(): string
    {
        return $this->kelompokMapelPilihan !== null
            ? "Kelompok {$this->kelompokMapelPilihan->nama} · {$this->mataPelajaran->nama}"
            : "{$this->rombel?->nama} · {$this->mataPelajaran->nama}";
    }

    /**
     * "Jam ke-3" atau "Jam ke-3–4".
     */
    public function jam(): string
    {
        return 'Jam ke-'.$this->jam_mulai_ke.($this->jam_selesai_ke > $this->jam_mulai_ke ? '–'.$this->jam_selesai_ke : '');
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
     * @return BelongsTo<KelompokMapelPilihan, $this>
     */
    public function kelompokMapelPilihan(): BelongsTo
    {
        return $this->belongsTo(KelompokMapelPilihan::class);
    }

    /**
     * @return BelongsTo<MataPelajaran, $this>
     */
    public function mataPelajaran(): BelongsTo
    {
        return $this->belongsTo(MataPelajaran::class);
    }

    /**
     * @return BelongsTo<Ptk, $this>
     */
    public function ptkAsal(): BelongsTo
    {
        return $this->belongsTo(Ptk::class, 'ptk_asal_id');
    }

    /**
     * @return BelongsTo<Ptk, $this>
     */
    public function ptkPengganti(): BelongsTo
    {
        return $this->belongsTo(Ptk::class, 'ptk_pengganti_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function penunjuk(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditunjuk_oleh');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'jam_mulai_ke' => 'integer',
            'jam_selesai_ke' => 'integer',
            'alasan' => AlasanTidakTerlaksana::class,
        ];
    }
}
