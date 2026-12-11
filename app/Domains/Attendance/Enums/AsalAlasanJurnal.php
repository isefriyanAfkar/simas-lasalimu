<?php

namespace App\Domains\Attendance\Enums;

/**
 * Siapa yang mengisi alasan pertemuan tidak terisi: sistem (SinkronAlasanJurnalService
 * lewat presensi harian PTK), atau piket/operator (JurnalMengajarService::isiAlasan).
 * null = diisi manual dan tidak boleh ditimpa oleh sinkron berikutnya.
 */
enum AsalAlasanJurnal: string
{
    case PresensiPtk = 'presensi_ptk';
}
