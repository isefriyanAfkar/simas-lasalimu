<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\StatusPeriksaKartu;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;

/**
 * Bacaan untuk layar Periksa Kartu: apa yang diketahui sistem tentang
 * sebuah UID RFID (sepuluh angka) atau kode QR sistem. Kode dikenali lewat
 * PengenalKartu; kartu aktif didahulukan atas kartu nonaktif berkode sama.
 * Hanya membaca, tanpa kunci dan tanpa mencatat apa pun.
 */
class PemeriksaKartu
{
    public function __construct(
        private PengenalKartu $pengenalKartu,
        private KeteranganPemegang $keteranganPemegang,
    ) {}

    public function periksa(string $bacaan): HasilPeriksaKartu
    {
        $dikenali = $this->pengenalKartu->kenali($bacaan);
        $kartu = $dikenali->kartu;

        if ($kartu === null) {
            if ($dikenali->kodeNormal === null) {
                return new HasilPeriksaKartu(StatusPeriksaKartu::TidakSah, $bacaan, alasanTidakSah: KodeKartu::periksaUid($bacaan)->alasan);
            }

            return new HasilPeriksaKartu(StatusPeriksaKartu::TidakTerdaftar, kodeDibaca: $dikenali->kodeNormal);
        }

        $orang = $kartu->siswa ?? $kartu->ptk;

        return new HasilPeriksaKartu(
            $kartu->aktif() ? StatusPeriksaKartu::Aktif : StatusPeriksaKartu::Nonaktif,
            jenis: $kartu->jenis,
            kodeTampil: $kartu->kodeLog(),
            namaPemilik: $orang === null ? null : $this->keteranganPemegang->nama($orang),
            pathFoto: $orang?->user->foto,
            userId: $orang?->user_id,
            keteranganPemilik: $orang === null ? null : $this->keteranganPemegang->keterangan($orang),
            statusPemilik: $orang === null ? null : $this->statusLabel($orang),
            alasanNonaktif: $kartu->alasan_nonaktif,
            dinonaktifkanPada: $kartu->dinonaktifkan_pada,
        );
    }

    private function statusLabel(Siswa|Ptk $orang): string
    {
        return $orang->status->label();
    }
}
