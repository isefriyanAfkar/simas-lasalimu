<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Services\HariLiburPelajaran;
use App\Domains\Attendance\Models\HariLibur;
use Carbon\CarbonImmutable;

/**
 * Hari libur untuk jam pelajaran (App\Domains\Academic\Services\
 * JamPelajaran), diikat di AppServiceProvider. Berbeda dari JadwalPresensi
 * yang bertanya per kelompok, di sini setiap hari libur dihitung: libur
 * khusus PTK juga menghentikan pelajaran, karena tidak ada yang mengajar
 * atau mengisi jurnal kelas. Dari hari libur yang bertumpuk, yang disebut
 * adalah yang mulai paling awal. Satu query per pertanyaan, berapa pun
 * panjang rentangnya. Hanya membaca.
 */
class HariLiburUntukPelajaran implements HariLiburPelajaran
{
    public function liburPada(string $tanggal): ?string
    {
        return $this->liburAntara($tanggal, $tanggal)[$tanggal] ?? null;
    }

    public function liburAntara(string $dari, string $sampai): array
    {
        if ($dari > $sampai) {
            return [];
        }

        $libur = HariLibur::query()
            ->whereDate('tanggal_mulai', '<=', $sampai)
            ->whereDate('tanggal_selesai', '>=', $dari)
            ->orderBy('tanggal_mulai')
            ->orderBy('id')
            ->get(['id', 'nama', 'tanggal_mulai', 'tanggal_selesai']);

        $hasil = [];

        foreach ($libur as $satu) {
            $mulai = max($satu->tanggal_mulai->toDateString(), $dari);
            $selesai = min($satu->tanggal_selesai->toDateString(), $sampai);

            for ($tanggal = CarbonImmutable::parse($mulai); $tanggal->toDateString() <= $selesai; $tanggal = $tanggal->addDay()) {
                $hasil[$tanggal->toDateString()] ??= $satu->nama;
            }
        }

        ksort($hasil);

        return $hasil;
    }
}
