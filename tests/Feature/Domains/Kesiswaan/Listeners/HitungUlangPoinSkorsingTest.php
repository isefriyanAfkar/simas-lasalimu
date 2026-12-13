<?php

namespace Tests\Feature\Domains\Kesiswaan\Listeners;

use App\Domains\Kesiswaan\Events\SkorsingBerubah;
use App\Domains\Kesiswaan\Services\PoinOtomatisService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * Pendengar SkorsingBerubah (HitungUlangPoinOtomatis::saatSkorsingBerubah):
 * menghitung ulang poin otomatis untuk setiap tanggal dari mulai sampai
 * paling jauh hari ini. Hari ini 26 November 2026 (WaktuSekolah). Service
 * diganti pencatat panggilan, jadi test ini hanya memeriksa rentang tanggal
 * dan penanganan galat.
 */
class HitungUlangPoinSkorsingTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
    }

    public function test_menghitung_ulang_setiap_tanggal_dari_mulai_sampai_hari_ini_dan_tidak_tanggal_depan(): void
    {
        $hitungan = $this->ganti();

        event(new SkorsingBerubah(7, '2026-11-24', '2026-11-30'));

        $this->assertSame([[7, '2026-11-24'], [7, '2026-11-25'], [7, '2026-11-26']], $hitungan->panggilan);
    }

    public function test_rentang_yang_selesai_sebelum_hari_ini_dihitung_sampai_selesai(): void
    {
        $hitungan = $this->ganti();

        event(new SkorsingBerubah(7, '2026-11-20', '2026-11-21'));

        $this->assertSame([[7, '2026-11-20'], [7, '2026-11-21']], $hitungan->panggilan);
    }

    public function test_skorsing_yang_seluruhnya_di_depan_tidak_menghitung_apa_pun(): void
    {
        $hitungan = $this->ganti();

        event(new SkorsingBerubah(7, '2026-11-27', '2026-11-30'));

        $this->assertSame([], $hitungan->panggilan);
    }

    public function test_galat_satu_tanggal_dicatat_dan_tidak_menghentikan_tanggal_lain(): void
    {
        Exceptions::fake();
        Log::spy();
        $hitungan = $this->ganti(gagalPada: '2026-11-25');

        event(new SkorsingBerubah(7, '2026-11-24', '2026-11-26'));

        $this->assertSame([[7, '2026-11-24'], [7, '2026-11-25'], [7, '2026-11-26']], $hitungan->panggilan);
        Exceptions::assertReported(RuntimeException::class);
        Exceptions::assertReportedCount(1);
        Log::shouldHaveReceived('error')
            ->with('Poin otomatis gagal dihitung ulang.', ['siswa_id' => 7, 'tanggal' => '2026-11-25', 'exception' => RuntimeException::class])
            ->once();
    }

    /**
     * Mengganti PoinOtomatisService di container dengan pencatat panggilan
     * hitungUlang; melempar RuntimeException untuk tanggal $gagalPada.
     */
    private function ganti(?string $gagalPada = null): object
    {
        $pengganti = new class($gagalPada) extends PoinOtomatisService
        {
            /**
             * @var list<array{int, string}>
             */
            public array $panggilan = [];

            public function __construct(private ?string $gagalPada) {}

            public function hitungUlang(int $siswaId, string $tanggal, ?string $mulaiBerlaku = null): int
            {
                $this->panggilan[] = [$siswaId, $tanggal];

                if ($tanggal === $this->gagalPada) {
                    throw new RuntimeException('gagal hitung ulang');
                }

                return 0;
            }
        };
        $this->app->instance(PoinOtomatisService::class, $pengganti);

        return $pengganti;
    }
}
