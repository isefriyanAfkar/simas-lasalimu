<?php

namespace Tests\Feature\Domains\Kesiswaan;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\KategoriPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\People\Models\Siswa;
use Database\Seeders\AturanPoinSeeder;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Skema poin kesiswaan: keunikan di basis data dan penjagaan restrictOnDelete.
 */
class SkemaPoinTest extends TestCase
{
    use LazilyRefreshDatabase;

    private TahunAjaran $tahunAjaran;

    private Semester $semester;

    private Rombel $rombel;

    private Siswa $siswa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->seed(AturanPoinSeeder::class);

        $this->tahunAjaran = TahunAjaran::factory()->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        $this->semester = Semester::factory()->for($this->tahunAjaran)->create();
        $this->rombel = Rombel::factory()->for($this->tahunAjaran)->create();
        $this->siswa = Siswa::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $ganti
     */
    private function buatCatatan(string $kodeAturan, array $ganti = []): CatatanPoin
    {
        $aturan = AturanPoin::query()->where('kode', $kodeAturan)->sole();

        return CatatanPoin::query()->create([
            'jenis' => JenisPoin::Pelanggaran,
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'semester_id' => $this->semester->id,
            'rombel_id' => $this->rombel->id,
            'aturan_poin_id' => $aturan->id,
            'tanggal' => '2026-08-03',
            'poin' => $aturan->poin,
            'rahasia' => false,
            'sumber' => SumberPoin::Otomatis,
            'pemicu' => PemicuPoin::Alpa,
            ...$ganti,
        ]);
    }

    public function test_the_code_of_a_rule_is_unique(): void
    {
        $ada = AturanPoin::query()->where('kode', 'I.A.1')->sole();

        $this->expectException(QueryException::class);

        AturanPoin::query()->create(['kategori_poin_id' => $ada->kategori_poin_id, 'kode' => 'I.A.1', 'uraian' => 'Kembar', 'poin' => 1, 'urutan' => 99]);
    }

    public function test_an_attendance_trigger_belongs_to_one_rule_but_many_rules_may_have_none(): void
    {
        $ada = AturanPoin::query()->where('kode', 'I.A.1')->sole();

        AturanPoin::query()->create(['kategori_poin_id' => $ada->kategori_poin_id, 'kode' => 'I.A.9', 'uraian' => 'Tanpa pemicu satu', 'poin' => 1, 'urutan' => 98]);
        AturanPoin::query()->create(['kategori_poin_id' => $ada->kategori_poin_id, 'kode' => 'I.A.10', 'uraian' => 'Tanpa pemicu dua', 'poin' => 1, 'urutan' => 99]);

        $this->assertSame(54, AturanPoin::query()->count());

        $this->expectException(QueryException::class);

        AturanPoin::query()->create(['kategori_poin_id' => $ada->kategori_poin_id, 'kode' => 'I.A.11', 'uraian' => 'Pemicu kembar', 'poin' => 1, 'urutan' => 100, 'pemicu_otomatis' => PemicuPoin::Alpa]);
    }

    public function test_a_category_is_unique_per_type_chapter_and_code_also_without_a_chapter(): void
    {
        $this->expectException(QueryException::class);

        KategoriPoin::query()->create(['jenis' => JenisPoin::Prestasi, 'bab' => null, 'kode' => KategoriPoin::KODE_PRESTASI, 'nama' => 'Prestasi lagi', 'urutan' => 50]);
    }

    public function test_a_chapterless_category_reads_its_chapter_as_null(): void
    {
        $prestasi = KategoriPoin::query()->where('kode', KategoriPoin::KODE_PRESTASI)->sole();

        $this->assertNull($prestasi->bab);
        $this->assertSame('', $prestasi->getRawOriginal('bab'));
    }

    public function test_an_active_duplicate_record_is_refused(): void
    {
        $this->buatCatatan('II.B.1');

        $this->expectException(QueryException::class);

        $this->buatCatatan('II.B.1');
    }

    public function test_a_duplicate_is_allowed_once_the_earlier_record_is_cancelled(): void
    {
        $pertama = $this->buatCatatan('II.B.1');
        $pertama->update(['dibatalkan_pada' => now(), 'alasan_batal' => 'Salah catat']);

        $kedua = $this->buatCatatan('II.B.1');

        $this->assertSame(2, CatatanPoin::query()->count());
        $this->assertNull($pertama->fresh()?->getAttribute('penanda_aktif'));
        $this->assertSame(1, $kedua->fresh()?->getAttribute('penanda_aktif'));

        $this->expectException(QueryException::class);

        $this->buatCatatan('II.B.1');
    }

    public function test_manual_records_without_a_trigger_may_repeat(): void
    {
        $this->buatCatatan('I.A.1', ['sumber' => SumberPoin::Manual, 'pemicu' => null]);
        $this->buatCatatan('I.A.1', ['sumber' => SumberPoin::Manual, 'pemicu' => null]);

        $this->assertSame(2, CatatanPoin::query()->count());
    }

    public function test_a_summary_is_unique_per_student_and_school_year(): void
    {
        RingkasanPoin::query()->create(['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id]);

        $this->expectException(QueryException::class);

        RingkasanPoin::query()->create(['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id]);
    }

    public function test_a_follow_up_is_unique_per_student_school_year_and_stage(): void
    {
        $data = ['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id, 'tahap' => 25, 'total_saat_tercapai' => 27, 'tercapai_pada' => now()];
        TindakLanjutPoin::query()->create($data);
        TindakLanjutPoin::query()->create([...$data, 'tahap' => 50, 'total_saat_tercapai' => 55]);

        $this->assertSame('menunggu', TindakLanjutPoin::query()->where('tahap', 25)->sole()->status->value);

        $this->expectException(QueryException::class);

        TindakLanjutPoin::query()->create($data);
    }

    public function test_a_used_rombel_cannot_be_deleted(): void
    {
        $this->buatCatatan('II.B.1');

        try {
            DB::table('rombel')->where('id', $this->rombel->id)->delete();
            $this->fail('Rombel yang dipakai catatan poin terhapus.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('catatan_poin', $exception->getMessage());
        }
    }

    public function test_a_used_school_year_cannot_be_deleted(): void
    {
        $this->buatCatatan('II.B.1');

        $this->expectException(QueryException::class);

        DB::table('tahun_ajaran')->where('id', $this->tahunAjaran->id)->delete();
    }

    public function test_every_foreign_key_of_the_point_tables_restricts_deletion(): void
    {
        $aturan = DB::select(
            'select table_name, referenced_table_name, delete_rule from information_schema.referential_constraints where constraint_schema = database() and table_name in (?, ?, ?, ?, ?) order by table_name, referenced_table_name',
            ['kategori_poin', 'aturan_poin', 'catatan_poin', 'ringkasan_poin', 'tindak_lanjut_poin'],
        );

        $hasil = array_map(fn (object $baris): string => "{$baris->table_name}>{$baris->referenced_table_name}:{$baris->delete_rule}", $aturan);

        $this->assertSame([
            'aturan_poin>kategori_poin:RESTRICT',
            'catatan_poin>aturan_poin:RESTRICT',
            'catatan_poin>rombel:RESTRICT',
            'catatan_poin>semester:RESTRICT',
            'catatan_poin>siswa:RESTRICT',
            'catatan_poin>tahun_ajaran:RESTRICT',
            'catatan_poin>users:RESTRICT',
            'catatan_poin>users:RESTRICT',
            'ringkasan_poin>siswa:RESTRICT',
            'ringkasan_poin>tahun_ajaran:RESTRICT',
            'tindak_lanjut_poin>siswa:RESTRICT',
            'tindak_lanjut_poin>tahun_ajaran:RESTRICT',
            'tindak_lanjut_poin>users:RESTRICT',
        ], $hasil);
    }
}
