<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\AksesPanelGuru;
use App\Domains\Foundation\Services\AksesPanelGuruGabungan;
use App\Domains\Persuratan\Services\AksesPanelGuruPetugasPersuratan;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Kelas gabungan AksesPanelGuru: benar bila salah satu pengisi bertag
 * benar, salah bila tidak ada pengisi, dan Foundation tidak mengenal
 * kelas modul mana pun.
 */
class AksesPanelGuruGabunganTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_benar_bila_salah_satu_pengisi_membolehkan(): void
    {
        $gabungan = new AksesPanelGuruGabungan([$this->pengisi(false), $this->pengisi(true)]);

        $this->assertTrue($gabungan->bolehMembuka(new User));
    }

    public function test_salah_bila_semua_pengisi_menolak(): void
    {
        $gabungan = new AksesPanelGuruGabungan([$this->pengisi(false), $this->pengisi(false)]);

        $this->assertFalse($gabungan->bolehMembuka(new User));
    }

    public function test_salah_bila_tanpa_pengisi(): void
    {
        $this->assertFalse((new AksesPanelGuruGabungan([]))->bolehMembuka(new User));
    }

    public function test_kontrak_diikat_ke_kelas_gabungan_dan_memuat_pengisi_persuratan(): void
    {
        $this->assertInstanceOf(AksesPanelGuruGabungan::class, app(AksesPanelGuru::class));

        $kelasPengisi = array_map(
            fn (AksesPanelGuru $pengisi): string => $pengisi::class,
            iterator_to_array(app()->tagged('akses-panel-guru'), false),
        );

        $this->assertContains(AksesPanelGuruPetugasPersuratan::class, $kelasPengisi);
    }

    public function test_foundation_tidak_memakai_kelas_modul_di_user_dan_kontrak_panel_guru(): void
    {
        foreach ([
            'app/Domains/Foundation/Models/User.php',
            'app/Domains/Foundation/Services/AksesPanelGuru.php',
            'app/Domains/Foundation/Services/AksesPanelGuruGabungan.php',
        ] as $berkas) {
            $isi = (string) file_get_contents(base_path($berkas));

            $this->assertDoesNotMatchRegularExpression('/^use App\\\\Domains\\\\(Persuratan|Perpustakaan)\\\\/m', $isi, $berkas);
        }
    }

    private function pengisi(bool $boleh): AksesPanelGuru
    {
        return new class($boleh) implements AksesPanelGuru
        {
            public function __construct(private readonly bool $boleh) {}

            public function bolehMembuka(User $akun): bool
            {
                return $this->boleh;
            }
        };
    }
}
