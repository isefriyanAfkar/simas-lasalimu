<?php

namespace Tests\Feature\Domains\Kesiswaan\Enums;

use App\Domains\Kesiswaan\Enums\TahapPoin;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tahapan tata tertib: ambang 25, 50, 70, 80, dan 100 poin pelanggaran.
 * Tahap yang berlaku adalah tahap tertinggi yang dicapai total poin,
 * walaupun tahap di bawahnya terlewat.
 */
class TahapPoinTest extends TestCase
{
    /**
     * @return array<string, array{int, ?TahapPoin}>
     */
    public static function totalDanTahap(): array
    {
        return [
            'nol' => [0, null],
            'negatif' => [-5, null],
            'satu di bawah 25' => [24, null],
            'tepat 25' => [25, TahapPoin::Tahap25],
            'di antara 25 dan 50' => [49, TahapPoin::Tahap25],
            'tepat 50' => [50, TahapPoin::Tahap50],
            'lompat ke 70' => [75, TahapPoin::Tahap70],
            'tepat 80' => [80, TahapPoin::Tahap80],
            'satu di bawah 100' => [99, TahapPoin::Tahap80],
            'tepat 100' => [100, TahapPoin::Tahap100],
            'di atas 100' => [150, TahapPoin::Tahap100],
        ];
    }

    #[DataProvider('totalDanTahap')]
    public function test_the_stage_is_the_highest_threshold_the_total_reaches(int $total, ?TahapPoin $tahap): void
    {
        $this->assertSame($tahap, TahapPoin::untukTotal($total));
    }

    public function test_the_thresholds_are_25_50_70_80_and_100_in_order(): void
    {
        $this->assertSame([25, 50, 70, 80, 100], array_map(fn (TahapPoin $tahap): int => $tahap->ambang(), TahapPoin::cases()));
    }

    public function test_each_stage_names_its_threshold_and_follow_up(): void
    {
        $this->assertSame('Tahap 25 poin', TahapPoin::Tahap25->label());
        $this->assertSame('Diberi peringatan tertulis oleh wali kelas dan BK', TahapPoin::Tahap25->tindakan());
        $this->assertSame('Dipanggil orang tua/wali, diberi peringatan tertulis oleh wali kelas', TahapPoin::Tahap50->tindakan());
        $this->assertSame('Dipanggil orang tua/wali, diberi peringatan, dan membuat perjanjian tertulis yang ditandatangani wali kelas, BK, Pembina Kesiswaan, dan diketahui kepala sekolah', TahapPoin::Tahap70->tindakan());
        $this->assertSame('Dipanggil orang tua/wali, diberi peringatan terakhir, membuat perjanjian tertulis bermeterai yang ditandatangani wali kelas, BK, Pembina Kesiswaan, dan diketahui kepala sekolah, serta skorsing selama 1 minggu. Bila melanggar perjanjian, siswa dikembalikan kepada orang tua/dikeluarkan dari sekolah', TahapPoin::Tahap80->tindakan());
        $this->assertSame('Dikembalikan kepada orang tua/dikeluarkan dari sekolah', TahapPoin::Tahap100->tindakan());
    }
}
