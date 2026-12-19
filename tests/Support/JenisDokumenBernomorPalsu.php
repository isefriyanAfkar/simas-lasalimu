<?php

namespace Tests\Support;

use App\Domains\Foundation\Services\JenisDokumenBernomor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Jenis palsu bernomor. Mencatat tiap panggilan hook beserta tingkat
 * transaksi saat dipanggil. beriNomor menulis satu baris activity_log
 * (log 'nomor-uji') sebagai tulisan yang bisa diperiksa ikut atau tidaknya
 * dalam transaksi; isiSaatIni mencatat berapa baris itu yang terbaca saat
 * dipanggil, untuk membuktikan urutan.
 */
class JenisDokumenBernomorPalsu extends JenisDokumenPalsu implements JenisDokumenBernomor
{
    public const string LOG_NOMOR = 'nomor-uji';

    /** @var list<array{level: int, tanggal: string}> */
    public array $panggilanSiapkan = [];

    /** @var list<array{level: int, sumber: int, tanggal: string}> */
    public array $panggilanBeri = [];

    /** @var list<int> */
    public array $nomorTerbacaSaatIsiSaatIni = [];

    public function siapkanNomor(CarbonImmutable $tanggal): void
    {
        $this->panggilanSiapkan[] = ['level' => DB::transactionLevel(), 'tanggal' => $tanggal->toDateString()];
    }

    public function beriNomor(int $sumberId, CarbonImmutable $tanggal): void
    {
        $this->panggilanBeri[] = ['level' => DB::transactionLevel(), 'sumber' => $sumberId, 'tanggal' => $tanggal->toDateString()];

        activity(self::LOG_NOMOR)->log("nomor sumber {$sumberId}");
    }

    public function isiSaatIni(int $sumberId, array $isian): array
    {
        $this->nomorTerbacaSaatIsiSaatIni[] = Activity::query()->where('log_name', self::LOG_NOMOR)->count();

        return parent::isiSaatIni($sumberId, $isian);
    }

    public function jumlahTulisanNomor(): int
    {
        return Activity::query()->where('log_name', self::LOG_NOMOR)->count();
    }
}
