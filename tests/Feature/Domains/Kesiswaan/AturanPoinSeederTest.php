<?php

namespace Tests\Feature\Domains\Kesiswaan;

use App\Domains\Kesiswaan\Enums\BabPoin;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\KategoriPoin;
use Database\Seeders\AturanPoinSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Data acuan tata tertib dari AturanPoinSeeder: 43 butir pelanggaran di 10
 * sub-bab, 8 butir prestasi, dan butir saldo awal. Nilai harapan ditulis
 * literal dari tata-tertib-poin.md.
 */
class AturanPoinSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AturanPoinSeeder::class);
    }

    /**
     * @return Builder<AturanPoin>
     */
    private function aturanPelanggaran(): Builder
    {
        return AturanPoin::query()
            ->whereHas('kategori', fn ($query) => $query->where('jenis', JenisPoin::Pelanggaran->value))
            ->where('kode', '!=', AturanPoin::KODE_SALDO_AWAL);
    }

    public function test_there_are_43_violation_rules_without_the_opening_balance(): void
    {
        $this->assertSame(43, $this->aturanPelanggaran()->count());
    }

    public function test_each_sub_chapter_holds_its_rules(): void
    {
        $jumlah = KategoriPoin::query()
            ->where('jenis', JenisPoin::Pelanggaran->value)
            ->where('bab', '!=', '')
            ->withCount('aturan')
            ->orderBy('urutan')
            ->get()
            ->mapWithKeys(fn (KategoriPoin $kategori): array => ["{$kategori->bab?->value}.{$kategori->kode}" => $kategori->aturan_count])
            ->all();

        $this->assertSame([
            'I.A' => 8,
            'I.B' => 3,
            'I.C' => 2,
            'I.D' => 3,
            'I.E' => 2,
            'I.F' => 4,
            'II.A' => 2,
            'II.B' => 8,
            'III.A' => 8,
            'III.B' => 3,
        ], $jumlah);
    }

    public function test_sub_chapters_carry_the_exact_names_of_the_regulation(): void
    {
        $nama = KategoriPoin::query()
            ->where('jenis', JenisPoin::Pelanggaran->value)
            ->where('bab', '!=', '')
            ->orderBy('urutan')
            ->get()
            ->mapWithKeys(fn (KategoriPoin $kategori): array => ["{$kategori->bab?->value}.{$kategori->kode}" => $kategori->nama])
            ->all();

        $this->assertSame([
            'I.A' => 'KEPRIBADIAN',
            'I.B' => 'ROKOK. MINUMAN KERAS DAN NARKOBA',
            'I.C' => 'MAJALAH, GAMBAR DAN VIDEO PORNO',
            'I.D' => 'SENJATA TAJAM DAN PERKELAHIAN',
            'I.E' => 'PELANGGARAN TERHADAP KEPALA SEKOLAH, GURU DAN KARYAWAN',
            'I.F' => 'TINDAKAN ASUSILA',
            'II.A' => 'KETERLAMBATAN',
            'II.B' => 'KEHADIRAN',
            'III.A' => 'PAKAIAN',
            'III.B' => 'RAMBUT',
        ], $nama);
    }

    public function test_the_points_of_each_chapter_add_up(): void
    {
        $totalPerBab = fn (BabPoin $bab): int => (int) $this->aturanPelanggaran()
            ->whereHas('kategori', fn ($query) => $query->where('bab', $bab->value))
            ->sum('poin');

        $this->assertSame(1100, $totalPerBab(BabPoin::Ketertiban));
        $this->assertSame(39, $totalPerBab(BabPoin::Kerajinan));
        $this->assertSame(27, $totalPerBab(BabPoin::Kerapian));
    }

    public function test_exactly_three_rules_are_triggered_by_attendance(): void
    {
        $this->assertSame(
            ['alpa' => 'II.B.1', 'bolos' => 'II.B.4', 'terlambat' => 'II.A.1'],
            AturanPoin::query()->whereNotNull('pemicu_otomatis')->orderBy('pemicu_otomatis')->pluck('kode', 'pemicu_otomatis')->all(),
        );
    }

    public function test_exactly_four_sub_chapters_are_confidential(): void
    {
        $rahasia = KategoriPoin::query()->where('rahasia', true)->orderBy('urutan')->get()
            ->map(fn (KategoriPoin $kategori): string => "{$kategori->bab?->value}.{$kategori->kode}")
            ->all();

        $this->assertSame(['I.B', 'I.C', 'I.E', 'I.F'], $rahasia);
    }

    public function test_the_eight_achievements_carry_their_points(): void
    {
        $prestasi = AturanPoin::query()
            ->whereHas('kategori', fn ($query) => $query->where('jenis', JenisPoin::Prestasi->value))
            ->orderBy('urutan')
            ->get();

        $this->assertSame(
            [
                'P.1' => ['Mampu menghafal 3 surah pendek', 5],
                'P.2' => ['Membersihkan WC', 2],
                'P.3' => ['Menemukan barang yang hilang', 2],
                'P.4' => ['Mengikuti kegiatan Porseni antar sekolah', 5],
                'P.5' => ['Mengikuti kejuaraan tingkat Kabupaten Buton', 10],
                'P.6' => ['Mengikuti kejuaraan/lomba tingkat Provinsi Sulawesi Tenggara', 15],
                'P.7' => ['Mengikuti lomba/pertandingan tingkat nasional', 20],
                'P.8' => ['Mengikuti upacara hari besar nasional tingkat kecamatan', 5],
            ],
            $prestasi->mapWithKeys(fn (AturanPoin $aturan): array => [$aturan->kode => [$aturan->uraian, $aturan->poin]])->all(),
        );

        $kategori = KategoriPoin::query()->where('jenis', JenisPoin::Prestasi->value)->sole();
        $this->assertSame('Prestasi', $kategori->nama);
        $this->assertNull($kategori->bab);
        $this->assertFalse($kategori->rahasia);
    }

    public function test_the_opening_balance_rule_exists_with_zero_points_and_no_trigger(): void
    {
        $aturan = AturanPoin::query()->where('kode', 'SALDO-AWAL')->sole();

        $this->assertSame('SALDO-AWAL', AturanPoin::KODE_SALDO_AWAL);
        $this->assertSame('Saldo awal poin dari aplikasi lama', $aturan->uraian);
        $this->assertSame(0, $aturan->poin);
        $this->assertNull($aturan->pemicu_otomatis);
        $this->assertNull($aturan->dinonaktifkan_pada);
        $this->assertSame('Saldo awal', $aturan->kategori->nama);
        $this->assertSame(JenisPoin::Pelanggaran, $aturan->kategori->jenis);
        $this->assertNull($aturan->kategori->bab);
        $this->assertFalse($aturan->kategori->rahasia);
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function uraianPersis(): array
    {
        return [
            'I.A.1' => ['I.A.1', 'Membuat keributan/kegaduhan dalam kelas pada saat berlangsungnya pelajaran', 10],
            'I.A.6' => ['I.A.6', 'Bertengkar dengan teman sehingga mengganggu kenyamanan kelas', 10],
            'I.B.1' => ['I.B.1', 'Membawa, menghisap rokok', 20],
            'I.C.1' => ['I.C.1', 'Membawa, menyimpan buku, majalah, vcd, dvd, video, lukisan atau gambar porno (handphone)', 50],
            'I.D.3' => ['I.D.3', 'Membawa senjata tajam tanpa ijin', 75],
            'I.F.4' => ['I.F.4', 'Kawin/menikah/hamil', 100],
            'II.A.2' => ['II.A.2', 'Terlambat masuk setelah ijin keluar dengan alasan dibuat-buat ketika kegiatan belajar', 2],
            'II.B.1' => ['II.B.1', 'Alpa/Tidak Hadir Tanpa Keterangan', 5],
            'II.B.8' => ['II.B.8', 'Masuk Keluar Sekolah tidak melalui pintu resmi (lompat pagar)', 5],
            'III.A.4' => ['III.A.4', 'Tidak menggunakan sepatu hitam dan Kaos kaki putih pada hari senin sampai dengan hari kamis', 2],
            'III.A.5' => ['III.A.5', 'Menggunakan sabuk (tali pinggang) berbentuk berlebihan/sabuk tidak berwarna hitam', 2],
            'III.B.2' => ['III.B.2', 'Dicukur pendek tidak rapih', 3],
            'III.B.3' => ['III.B.3', 'Di cat warna-warni', 3],
        ];
    }

    #[DataProvider('uraianPersis')]
    public function test_the_wording_and_points_match_the_regulation_character_for_character(string $kode, string $uraian, int $poin): void
    {
        $aturan = AturanPoin::query()->where('kode', $kode)->sole();

        $this->assertSame($uraian, $aturan->uraian);
        $this->assertSame($poin, $aturan->poin);
    }

    public function test_running_the_seeder_again_adds_nothing_and_keeps_edited_values(): void
    {
        AturanPoin::query()->where('kode', 'I.A.1')->update(['poin' => 12, 'urutan' => 40]);
        KategoriPoin::query()->where('kode', 'A')->where('bab', 'I')->update(['nama' => 'Diubah operator']);

        $this->seed(AturanPoinSeeder::class);

        $this->assertSame(52, AturanPoin::query()->count());
        $this->assertSame(12, KategoriPoin::query()->count());
        $this->assertSame(12, AturanPoin::query()->where('kode', 'I.A.1')->sole()->poin);
        $this->assertSame(40, AturanPoin::query()->where('kode', 'I.A.1')->sole()->urutan);
        $this->assertSame('Diubah operator', KategoriPoin::query()->where('kode', 'A')->where('bab', 'I')->sole()->nama);
    }
}
