<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;

/**
 * Cara baku menyebut pemegang kartu di pesan dan layar presensi: nama
 * (nama lengkap dengan gelar untuk guru/staf), disertai rombel tahun ajaran
 * aktif untuk siswa atau jenis PTK ("Guru" atau "Tendik", label JenisPtk)
 * untuk PTK. Rombel dibaca lewat
 * RombelSiswa dan namanya lewat $rombel->nama. Hanya membaca, tanpa kunci.
 */
class KeteranganPemegang
{
    public function __construct(private RombelSiswa $rombelSiswa) {}

    /**
     * "Budi Santoso" atau "Dra. Hafida, S.Pd.".
     */
    public function nama(Siswa|Ptk $orang): string
    {
        return $orang instanceof Ptk ? $orang->nama_lengkap : $orang->user->name;
    }

    /**
     * "rombel X-A", "belum punya rombel di tahun ajaran aktif", "Guru",
     * atau "Tendik".
     */
    public function keterangan(Siswa|Ptk $orang): string
    {
        if ($orang instanceof Ptk) {
            return $orang->jenis_ptk->label();
        }

        $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($orang);

        return $rombel === null ? 'belum punya rombel di tahun ajaran aktif' : "rombel {$rombel->nama}";
    }

    /**
     * "Budi Santoso (rombel X-A)" atau "Dra. Hafida, S.Pd. (Guru)".
     */
    public function lengkap(Siswa|Ptk $orang): string
    {
        return "{$this->nama($orang)} ({$this->keterangan($orang)})";
    }

    public function untukKartu(KartuPresensi $kartu): string
    {
        $orang = $kartu->siswa ?? $kartu->ptk;

        return $orang === null ? 'pemegang yang tidak diketahui' : $this->lengkap($orang);
    }
}
