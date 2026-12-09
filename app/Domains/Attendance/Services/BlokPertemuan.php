<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Attendance\Enums\JenisPertemuan;
use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;

/**
 * Satu pertemuan seorang guru pada satu tanggal seperti dibaca
 * PertemuanGuru: jam ke- berurutan untuk sasaran yang sama (rombel dan
 * mapel, atau satu kelompok mapel pilihan), yang diisi satu jurnal. Team
 * teaching (beberapa penugasan untuk rombel dan mapel yang sama) menjadi
 * satu blok dengan semua gurunya. jurnal adalah jurnal blok ini kalau
 * sudah diisi, dan penggantian penunjukan guru penggantinya kalau ada.
 * Blok di luar jadwal (tukar) dibentuk dari jurnal tukarnya.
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
        public ?PertemuanKelas $jurnal = null,
        public ?PenggantianGuru $penggantian = null,
    ) {}

    /**
     * Blok ini diserahkan $ptk kepada guru pengganti, jadi tidak bisa ia
     * isi.
     */
    public function digantikanBagi(Ptk $ptk): bool
    {
        return $this->penggantian !== null && (int) $this->penggantian->ptk_asal_id === (int) $ptk->getKey();
    }

    /**
     * $ptk mengajar blok ini sebagai guru pengganti.
     */
    public function menggantikanBagi(Ptk $ptk): bool
    {
        return $this->penggantian !== null && (int) $this->penggantian->ptk_pengganti_id === (int) $ptk->getKey();
    }

    /**
     * Blok mengajar di luar jadwal (jurnal tukar).
     */
    public function diLuarJadwal(): bool
    {
        return $this->jurnal?->jenis === JenisPertemuan::Tukar;
    }

    /**
     * Blok yang sama dengan penunjukan penggantinya (atau tanpa).
     */
    public function denganPenggantian(?PenggantianGuru $penggantian): self
    {
        return new self(
            $this->tanggal, $this->jamMulaiKe, $this->jamSelesaiKe, $this->mulai, $this->selesai, $this->mulaiPada, $this->selesaiPada,
            $this->mataPelajaran, $this->rombel, $this->kelompok, $this->guru, $this->penugasan, $this->jurnal, $penggantian,
        );
    }

    /**
     * Penanda blok di antara blok tanggal yang sama, untuk tautan dan form:
     * "r12-m5-j3" (rombel, mapel, jam ke- pertama) atau "k4-j6" (kelompok).
     */
    public function kunci(): string
    {
        return ($this->kelompok !== null
            ? 'k'.$this->kelompok->getKey()
            : 'r'.$this->rombel?->getKey().'-m'.$this->mataPelajaran->getKey()).'-j'.$this->jamMulaiKe;
    }

    /**
     * Blok yang sama dengan jurnalnya (atau tanpa jurnal).
     */
    public function denganJurnal(?PertemuanKelas $jurnal): self
    {
        return new self(
            $this->tanggal, $this->jamMulaiKe, $this->jamSelesaiKe, $this->mulai, $this->selesai, $this->mulaiPada, $this->selesaiPada,
            $this->mataPelajaran, $this->rombel, $this->kelompok, $this->guru, $this->penugasan, $jurnal, $this->penggantian,
        );
    }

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
