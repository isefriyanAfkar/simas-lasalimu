<?php

namespace App\Domains\People\Services;

use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;

/**
 * Kontrak tanggungan yang masih dipegang siswa atau PTK sebelum ia keluar
 * (lulus, mutasi, keluar, pensiun). Diisi modul lain (kini Perpustakaan:
 * TanggunganPerpustakaan) dan diikat di AppServiceProvider, sehingga People
 * tidak membaca tabel modul itu.
 *
 * Hanya peringatan: ubahStatus siswa dan PTK tidak pernah ditolak karena
 * tanggungan, dan tanggungan tidak diubah oleh perubahan status. Modul proses
 * tahunan (kenaikan kelas dan kelulusan massal) kelak wajib memakai kontrak
 * ini untuk menampilkan peringatan yang sama.
 */
interface TanggunganSebelumKeluar
{
    /**
     * @return list<string> kalimat siap tampil; kosong bila tidak ada tanggungan
     */
    public function untukSiswa(Siswa $siswa): array;

    /**
     * @return list<string> kalimat siap tampil; kosong bila tidak ada tanggungan
     */
    public function untukPtk(Ptk $ptk): array;
}
