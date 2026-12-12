<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Kesiswaan\Services\PilihanSiswaPoin;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Siswa;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * Pilihan siswa untuk layar catatan poin: hanya siswa aktif yang punya
 * rombel di tahun ajaran aktif, karena PoinService menolak yang lain.
 */
class PilihanSiswaPoinTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
    }

    private function pilihan(): PilihanSiswaPoin
    {
        return app(PilihanSiswaPoin::class);
    }

    public function test_it_finds_an_active_student_with_a_rombel_by_name_or_nis(): void
    {
        $hasil = $this->pilihan()->cari($this->siswa->user->name);

        $this->assertArrayHasKey($this->siswa->id, $hasil);
        $this->assertSame("{$this->siswa->user->name} (NIS {$this->siswa->nis}) — {$this->rombel->nama}", $hasil[$this->siswa->id]);
        $this->assertArrayHasKey($this->siswa->id, $this->pilihan()->cari($this->siswa->nis));
    }

    public function test_it_leaves_out_students_without_a_rombel_in_the_active_year(): void
    {
        $tanpaRombel = Siswa::factory()->create();
        $tahunLain = TahunAjaran::factory()->create(['status_aktif' => false]);
        $rombelLama = Rombel::factory()->for($tahunLain)->create();
        $dahulu = Siswa::factory()->create();
        PenempatanRombel::factory()->for($dahulu)->for($rombelLama)->create();

        $this->assertSame([], $this->pilihan()->cari($tanpaRombel->user->name));
        $this->assertSame([], $this->pilihan()->cari($dahulu->user->name));
    }

    public function test_it_leaves_out_students_who_are_not_active(): void
    {
        $keluar = $this->siswaBaru();
        $keluar->update(['status' => StatusSiswa::Keluar]);

        $this->assertSame([], $this->pilihan()->cari($keluar->user->name));
    }

    public function test_it_returns_at_most_20_results(): void
    {
        foreach (range(1, 22) as $nomor) {
            $siswa = $this->siswaBaru();
            $siswa->user->update(['name' => "Banyak Siswa {$nomor}"]);
        }

        $this->assertCount(20, $this->pilihan()->cari('Banyak Siswa'));
    }

    public function test_it_gives_the_label_of_a_chosen_student(): void
    {
        $this->assertSame("{$this->siswa->user->name} (NIS {$this->siswa->nis}) — {$this->rombel->nama}", $this->pilihan()->label($this->siswa->id));
        $this->assertNull($this->pilihan()->label(999999));
    }
}
