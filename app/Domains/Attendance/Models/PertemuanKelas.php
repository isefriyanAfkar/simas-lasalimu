<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\AsalAlasanJurnal;
use App\Domains\Attendance\Enums\JenisPertemuan;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Policies\PertemuanKelasPolicy;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonInterface;
use Database\Factories\PertemuanKelasFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Jurnal mengajar satu blok pertemuan. Ditulis hanya lewat
 * JurnalMengajarService dan dibaca lewat PertemuanGuru. Jam dan sasaran
 * disalin dari blok saat jurnal dibuat; mulai dan selesai "HH:MM:SS".
 *
 * @property int $semester_id
 * @property CarbonInterface $tanggal
 * @property int $jam_mulai_ke
 * @property int $jam_selesai_ke
 * @property string $mulai
 * @property string $selesai
 * @property int|null $rombel_id
 * @property int|null $kelompok_mapel_pilihan_id
 * @property int $mata_pelajaran_id
 * @property StatusPertemuan $status
 * @property AlasanTidakTerlaksana|null $alasan
 * @property string|null $keterangan_alasan
 * @property AsalAlasanJurnal|null $asal_alasan
 * @property string|null $materi
 * @property string|null $foto_bukti
 * @property int $ptk_id
 * @property int|null $penugasan_mengajar_id
 * @property int|null $diisi_oleh
 * @property int|null $diubah_oleh
 * @property JenisPertemuan $jenis
 * @property int|null $ditukar_ke_id
 * @property int|null $penggantian_guru_id
 * @property CarbonInterface|null $dibuka_sampai
 * @property PertemuanKelas|null $ditukarKe
 * @property PenggantianGuru|null $penggantianGuru
 * @property Ptk $ptk
 * @property Collection<int, KehadiranKelas> $kehadiran
 */
#[Table('pertemuan_kelas')]
#[Fillable(['semester_id', 'tanggal', 'jam_mulai_ke', 'jam_selesai_ke', 'mulai', 'selesai', 'rombel_id', 'kelompok_mapel_pilihan_id', 'mata_pelajaran_id', 'jenis', 'status', 'alasan', 'keterangan_alasan', 'asal_alasan', 'materi', 'foto_bukti', 'ptk_id', 'penugasan_mengajar_id', 'diisi_oleh', 'diubah_oleh', 'ditukar_ke_id', 'penggantian_guru_id', 'dibuka_sampai'])]
#[UseFactory(PertemuanKelasFactory::class)]
#[UsePolicy(PertemuanKelasPolicy::class)]
class PertemuanKelas extends Model
{
    /** @use HasFactory<PertemuanKelasFactory> */
    use HasFactory;

    /**
     * "X-A · Matematika" atau "Kelompok PJOK 1 · Pendidikan Jasmani".
     */
    public function label(): string
    {
        return $this->kelompokMapelPilihan !== null
            ? "Kelompok {$this->kelompokMapelPilihan->nama} · {$this->mataPelajaran->nama}"
            : "{$this->rombel?->nama} · {$this->mataPelajaran->nama}";
    }

    /**
     * Kunci jurnal ini sedang dibuka operator pada $sekarang (waktu
     * sekolah): dibuka_sampai belum lewat. Dibandingkan sebagai jam dinding,
     * seperti yang tersimpan, tidak bergantung pada zona waktu PHP.
     */
    public function masihDibukaPada(CarbonInterface $sekarang): bool
    {
        return $this->dibuka_sampai !== null && $this->dibuka_sampai->format('Y-m-d H:i:s') > $sekarang->format('Y-m-d H:i:s');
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
    public function ptk(): BelongsTo
    {
        return $this->belongsTo(Ptk::class);
    }

    /**
     * @return BelongsTo<PenugasanMengajar, $this>
     */
    public function penugasanMengajar(): BelongsTo
    {
        return $this->belongsTo(PenugasanMengajar::class);
    }

    /**
     * Jurnal tukar yang menggantikan jam asli ini (status ditukar).
     *
     * @return BelongsTo<PertemuanKelas, $this>
     */
    public function ditukarKe(): BelongsTo
    {
        return $this->belongsTo(PertemuanKelas::class, 'ditukar_ke_id');
    }

    /**
     * @return BelongsTo<PenggantianGuru, $this>
     */
    public function penggantianGuru(): BelongsTo
    {
        return $this->belongsTo(PenggantianGuru::class);
    }

    /**
     * @return HasMany<KehadiranKelas, $this>
     */
    public function kehadiran(): HasMany
    {
        return $this->hasMany(KehadiranKelas::class);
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
            'jenis' => JenisPertemuan::class,
            'status' => StatusPertemuan::class,
            'alasan' => AlasanTidakTerlaksana::class,
            'asal_alasan' => AsalAlasanJurnal::class,
            'dibuka_sampai' => 'datetime',
        ];
    }
}
