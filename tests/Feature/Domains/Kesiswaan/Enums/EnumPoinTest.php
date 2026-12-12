<?php

namespace Tests\Feature\Domains\Kesiswaan\Enums;

use App\Domains\Kesiswaan\Enums\BabPoin;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use Tests\TestCase;

/**
 * Nilai tersimpan dan label tampil enum poin kesiswaan.
 */
class EnumPoinTest extends TestCase
{
    public function test_jenis_poin_values_and_labels(): void
    {
        $this->assertSame(['pelanggaran', 'prestasi'], array_column(JenisPoin::cases(), 'value'));
        $this->assertSame('Pelanggaran', JenisPoin::Pelanggaran->label());
        $this->assertSame('Prestasi', JenisPoin::Prestasi->label());
    }

    public function test_pemicu_poin_values_and_labels(): void
    {
        $this->assertSame(['alpa', 'terlambat', 'bolos'], array_column(PemicuPoin::cases(), 'value'));
        $this->assertSame('Alpa', PemicuPoin::Alpa->label());
        $this->assertSame('Terlambat', PemicuPoin::Terlambat->label());
        $this->assertSame('Bolos', PemicuPoin::Bolos->label());
    }

    public function test_sumber_poin_values_and_labels(): void
    {
        $this->assertSame(['manual', 'otomatis'], array_column(SumberPoin::cases(), 'value'));
        $this->assertSame('Manual', SumberPoin::Manual->label());
        $this->assertSame('Otomatis', SumberPoin::Otomatis->label());
    }

    public function test_status_tindak_lanjut_values_and_labels(): void
    {
        $this->assertSame(['menunggu', 'selesai', 'gugur'], array_column(StatusTindakLanjut::cases(), 'value'));
        $this->assertSame('Menunggu', StatusTindakLanjut::Menunggu->label());
        $this->assertSame('Selesai', StatusTindakLanjut::Selesai->label());
        $this->assertSame('Gugur', StatusTindakLanjut::Gugur->label());
    }

    public function test_bab_poin_values_and_labels(): void
    {
        $this->assertSame(['I', 'II', 'III'], array_column(BabPoin::cases(), 'value'));
        $this->assertSame('Ketertiban', BabPoin::Ketertiban->label());
        $this->assertSame('Kerajinan', BabPoin::Kerajinan->label());
        $this->assertSame('Kerapian', BabPoin::Kerapian->label());
    }
}
