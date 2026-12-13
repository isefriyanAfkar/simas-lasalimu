<?php

namespace App\Console\Commands;

use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Dijadwalkan harian (routes/console.php), sesudah penutupan jurnal tanggal
 * kemarin. Menghitung ulang poin otomatis (PoinOtomatisService::hitungUlang)
 * untuk setiap siswa yang perlu dihitung pada setiap tanggal rentang, jadi
 * yang terlewat pendengar sinkron (galat, koreksi tanpa event) ikut
 * diperbaiki.
 *
 * Tanpa opsi: 7 hari sebelum hari ini sampai kemarin, dipangkas ke
 * [poin_mulai_berlaku, kemarin]; selama poin_mulai_berlaku kosong tidak
 * ada yang dihitung. Dengan --dari dan/atau --sampai, rentang dipakai apa
 * adanya (tidak dipangkas), --sampai boleh hari ini, paling banyak
 * BATAS_HARI hari. Galat satu siswa dilaporkan dan tidak menghentikan yang
 * lain; kode keluar gagal bila ada yang gagal. Aman dijalankan berulang.
 */
#[Signature('simas:hitung-ulang-poin {--dari= : Tanggal awal (Y-m-d)} {--sampai= : Tanggal akhir (Y-m-d), boleh hari ini}')]
#[Description('Hitung ulang poin otomatis (alpa, terlambat, bolos) untuk rentang tanggal')]
class HitungUlangPoin extends Command
{
    /**
     * Banyak hari terpanjang dalam satu rentang.
     */
    public const int BATAS_HARI = 400;

    /**
     * Banyak hari bawaan ke belakang dari hari ini.
     */
    public const int HARI_BAWAAN = 7;

    public function handle(PoinOtomatisService $service, WaktuSekolah $waktuSekolah): int
    {
        $hariIni = $waktuSekolah->hariIni();
        $kemarin = CarbonImmutable::parse($hariIni)->subDay()->toDateString();
        $dariOpsi = $this->option('dari');
        $sampaiOpsi = $this->option('sampai');
        $eksplisit = $dariOpsi !== null || $sampaiOpsi !== null;

        foreach (['dari' => $dariOpsi, 'sampai' => $sampaiOpsi] as $nama => $nilai) {
            if ($nilai !== null && ! self::tanggalSah((string) $nilai)) {
                $this->components->error("Format --{$nama} harus Y-m-d, misalnya 2026-11-25.");

                return self::FAILURE;
            }
        }

        $dari = $dariOpsi !== null ? (string) $dariOpsi : CarbonImmutable::parse($hariIni)->subDays(self::HARI_BAWAAN)->toDateString();
        $sampai = $sampaiOpsi !== null ? (string) $sampaiOpsi : $kemarin;

        if ($eksplisit) {
            if ($sampai > $hariIni) {
                $this->components->error("--sampai tidak boleh sesudah hari ini ({$hariIni}).");

                return self::FAILURE;
            }
        } else {
            $mulai = $service->mulaiBerlaku();

            if ($mulai === null) {
                $this->components->info('Poin otomatis belum berlaku (Pengaturan Presensi: Poin otomatis berlaku mulai masih kosong). Tidak ada yang dihitung.');

                return self::SUCCESS;
            }

            $dari = max($dari, $mulai);
        }

        if ($dari > $sampai) {
            if ($eksplisit) {
                $this->components->error('--dari tidak boleh sesudah --sampai.');

                return self::FAILURE;
            }

            $this->components->info("Tidak ada tanggal yang perlu dihitung (poin otomatis berlaku mulai {$dari}).");

            return self::SUCCESS;
        }

        $jumlahTanggal = (int) CarbonImmutable::parse($dari)->diffInDays(CarbonImmutable::parse($sampai)) + 1;

        if ($jumlahTanggal > self::BATAS_HARI) {
            $this->components->error('Rentang paling banyak '.self::BATAS_HARI." hari; rentang ini {$jumlahTanggal} hari.");

            return self::FAILURE;
        }

        $diproses = 0;
        $gagal = 0;

        for ($tanggal = CarbonImmutable::parse($dari); $tanggal->toDateString() <= $sampai; $tanggal = $tanggal->addDay()) {
            $tanggalIni = $tanggal->toDateString();

            foreach ($service->siswaYangPerluDihitung($tanggalIni) as $siswaId) {
                $diproses++;

                try {
                    $service->hitungUlang($siswaId, $tanggalIni);
                } catch (Throwable $galat) {
                    $gagal++;
                    report($galat);
                    $this->components->error("Siswa {$siswaId} tanggal {$tanggalIni}: {$galat->getMessage()}");
                }
            }
        }

        $ringkasan = "{$dari} sampai {$sampai}: {$jumlahTanggal} tanggal, {$diproses} siswa diproses, {$gagal} gagal.";

        if ($gagal > 0) {
            $this->components->error($ringkasan);

            return self::FAILURE;
        }

        $this->components->info($ringkasan);

        return self::SUCCESS;
    }

    private static function tanggalSah(string $nilai): bool
    {
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $nilai)->format('Y-m-d') === $nilai;
        } catch (InvalidFormatException) {
            return false;
        }
    }
}
