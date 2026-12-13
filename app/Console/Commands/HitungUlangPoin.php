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
 *
 * --mulai-berlaku=Y-m-d memakai tanggal itu sebagai batas masa berlaku
 * pengganti selama perintah ini, tanpa mengubah pengaturan, supaya catatan
 * otomatis sebelum tanggal yang akan datang bisa dibatalkan SEBELUM
 * pengaturan dimajukan (Pengaturan Presensi menolak memajukan selama masih
 * ada catatan aktif sebelum tanggal baru). Hanya untuk memajukan: ditolak
 * bila lebih awal dari poin_mulai_berlaku tersimpan atau pengaturan masih
 * kosong, jadi bukan jalan belakang untuk hitung mundur. Opsi ini membuat
 * rentang eksplisit (tidak dipangkas).
 *
 * Setiap putaran mencetak banyak catatan otomatis yang dibatalkan dan
 * banyak siswa yang terdampak (dari nilai kembalian hitungUlang).
 */
#[Signature('simas:hitung-ulang-poin {--dari= : Tanggal awal (Y-m-d)} {--sampai= : Tanggal akhir (Y-m-d), boleh hari ini} {--mulai-berlaku= : Batas masa berlaku pengganti (Y-m-d), hanya untuk memajukan}')]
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
        $penggantiOpsi = $this->option('mulai-berlaku');
        $eksplisit = $dariOpsi !== null || $sampaiOpsi !== null || $penggantiOpsi !== null;

        foreach (['dari' => $dariOpsi, 'sampai' => $sampaiOpsi, 'mulai-berlaku' => $penggantiOpsi] as $nama => $nilai) {
            if ($nilai !== null && ! self::tanggalSah((string) $nilai)) {
                $this->components->error("Format --{$nama} harus Y-m-d, misalnya 2026-11-25.");

                return self::FAILURE;
            }
        }

        $pengganti = $penggantiOpsi !== null ? (string) $penggantiOpsi : null;

        if ($pengganti !== null) {
            $tersimpan = $service->mulaiBerlaku();

            if ($tersimpan === null) {
                $this->components->error('--mulai-berlaku hanya untuk memajukan, sedangkan poin otomatis berlaku mulai belum diisi di Pengaturan Presensi. Tanpa opsi ini, perintah sudah membatalkan semua catatan di rentang itu.');

                return self::FAILURE;
            }

            if ($pengganti < $tersimpan) {
                $this->components->error("--mulai-berlaku ({$pengganti}) tidak boleh lebih awal dari poin otomatis berlaku mulai yang tersimpan ({$tersimpan}); opsi ini hanya untuk memajukan.");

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
        $dibatalkan = 0;
        $siswaTerdampak = [];

        for ($tanggal = CarbonImmutable::parse($dari); $tanggal->toDateString() <= $sampai; $tanggal = $tanggal->addDay()) {
            $tanggalIni = $tanggal->toDateString();

            foreach ($service->siswaYangPerluDihitung($tanggalIni) as $siswaId) {
                $diproses++;

                try {
                    $jumlah = $service->hitungUlang($siswaId, $tanggalIni, $pengganti);

                    if ($jumlah > 0) {
                        $dibatalkan += $jumlah;
                        $siswaTerdampak[$siswaId] = true;
                    }
                } catch (Throwable $galat) {
                    $gagal++;
                    report($galat);
                    $this->components->error("Siswa {$siswaId} tanggal {$tanggalIni}: {$galat->getMessage()}");
                }
            }
        }

        $terdampak = count($siswaTerdampak);
        $ringkasan = "{$dari} sampai {$sampai}: {$jumlahTanggal} tanggal, {$diproses} siswa diproses, {$gagal} gagal. {$dibatalkan} catatan dibatalkan, {$terdampak} siswa terdampak.";

        if ($pengganti !== null) {
            $this->components->info("Batas masa berlaku pengganti {$pengganti} dipakai; pengaturan tidak diubah.");
        }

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
