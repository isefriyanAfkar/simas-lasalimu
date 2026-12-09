<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;

/**
 * Satu pertemuan seorang guru pada satu tanggal seperti dibaca
 * PertemuanGuru: jam ke- berurutan untuk sasaran yang sama (rombel dan
 * mapel, atau satu kelompok mapel pilihan), yang diisi satu jurnal. Team
 * teaching (beberapa penugasan untuk rombel dan mapel yang sama) menjadi
 * satu blok dengan semua gurunya.
 */
final readonly class BlokPertemuan
{
    /**
     * @param  list<Ptk>  $guru  urut nama
     * @param  list<PenugasanMengajar>  $penugasan  kosong untuk kelompok
     */
    public function __construct(
        public string $tanggal,
        public int $jamMulaiKe,
        public int $jamSelesaiKe,
        public string $mulai,
        public string $selesai,
        public CarbonImmutable $mulaiPada,
        public CarbonImmutable $selesaiPada,
        public MataPelajaran $mataPelajaran,
        public ?Rombel $rombel,
        public ?KelompokMapelPilihan $kelompok,
        public array $guru,
        public array $penugasan,
    ) {}

    /**
     * "Jam ke-3" atau "Jam ke-3–4".
     */
    public function jam(): string
    {
        return 'Jam ke-'.$this->jamMulaiKe.($this->jamSelesaiKe > $this->jamMulaiKe ? '–'.$this->jamSelesaiKe : '');
    }

    /**
     * "08.30–10.00".
     */
    public function pukul(): string
    {
        return str_replace(':', '.', $this->mulai).'–'.str_replace(':', '.', $this->selesai);
    }

    /**
     * "X-A · Matematika", atau "Kelompok PJOK 1 · Pendidikan Jasmani".
     */
    public function label(): string
    {
        return $this->kelompok !== null
            ? "Kelompok {$this->kelompok->nama} · {$this->mataPelajaran->nama}"
            : "{$this->rombel?->nama} · {$this->mataPelajaran->nama}";
    }
}
