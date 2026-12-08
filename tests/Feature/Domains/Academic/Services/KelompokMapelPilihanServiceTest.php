<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\AnggotaKelompokMapelPilihan;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\MataPelajaranService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Services\SiswaService;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * KelompokMapelPilihanService: groups of a subject of kind pilihan per
 * semester and tingkat, and their members. Today is 26 November 2026,
 * inside Ganjil 2026/2027, the active semester.
 */
class KelompokMapelPilihanServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private TahunAjaran $tahunAjaran;

    private Semester $ganjil;

    private Rombel $xia;

    private Rombel $xib;

    private Rombel $xa;

    private MataPelajaran $biologi;

    private MataPelajaran $kimia;

    private Ptk $hafida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->operator = User::factory()->operator()->create();
        $this->tahunAjaran = $this->tahunAjaran('2026/2027', aktif: true);
        $this->ganjil = $this->tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $rombel = app(RombelService::class);
        $this->xia = $rombel->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 11, 'penanda' => 'A']);
        $this->xib = $rombel->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 11, 'penanda' => 'B']);
        $this->xa = $rombel->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->biologi = MataPelajaran::factory()->pilihan()->create(['kode' => 'BIO', 'nama' => 'Biologi']);
        $this->kimia = MataPelajaran::factory()->pilihan()->create(['kode' => 'KIM', 'nama' => 'Kimia']);
        $this->hafida = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create();
    }

    /**
     * Rombel untuk menyaring calon anggota: rombel setingkat kelompok di
     * tahun ajaran semesternya, urut tampilan.
     */
    public function test_opsi_rombel_hanya_rombel_setingkat_di_tahun_ajaran_kelompok(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 1']));
        $lain = $this->tahunAjaran('2027/2028');
        app(RombelService::class)->create(['tahun_ajaran_id' => $lain->id, 'tingkat' => 11, 'penanda' => 'C']);

        $this->assertSame([$this->xia->id => 'XI-A', $this->xib->id => 'XI-B'], $this->service()->opsiRombel($kelompok));
    }

    public function test_opsi_mapel_hanya_mapel_pilihan_yang_aktif(): void
    {
        MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        MataPelajaran::factory()->pilihan()->nonaktif()->create(['kode' => 'GEO', 'nama' => 'Geografi']);

        $this->assertSame([
            'BIO Biologi',
            'KIM Kimia',
        ], array_values($this->service()->opsiMapel()));
    }

    public function test_a_group_is_created_and_logged(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data(['nama' => '  BIO   1 ', 'kapasitas' => 25]));

        $this->assertSame(
            [$this->ganjil->id, Tingkat::XI, $this->biologi->id, 'BIO 1', $this->hafida->id, 4, 25],
            [$kelompok->semester_id, $kelompok->tingkat, $kelompok->mata_pelajaran_id, $kelompok->nama, $kelompok->ptk_id, $kelompok->jp, $kelompok->kapasitas],
        );
        $log = Activity::query()->where('subject_type', $kelompok->getMorphClass())->where('event', 'created')->sole();
        $this->assertSame('Kelompok mapel pilihan dibuat', $log->description);
        $this->assertSame('BIO 1 BIO Ganjil 2026/2027', $log->getProperty('label'));
    }

    public function test_only_a_subject_of_kind_pilihan_has_groups(): void
    {
        $matematika = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);

        $this->assertValidationError('mata_pelajaran_id', 'Matematika bukan mapel pilihan. Ubah jenisnya di menu Mata Pelajaran kalau memang mapel pilihan.', fn () => $this->service()->buat($this->operator, $this->data(['mata_pelajaran_id' => $matematika->id])));
    }

    public function test_a_subject_that_is_not_active_has_no_new_groups(): void
    {
        $this->biologi->update(['status_aktif' => false]);

        $this->assertValidationError('mata_pelajaran_id', 'Biologi sedang tidak aktif. Pilih mata pelajaran lain.', fn () => $this->service()->buat($this->operator, $this->data()));
    }

    public function test_the_teacher_must_be_an_active_guru(): void
    {
        $tendik = Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Sarni']))->create();
        $this->assertValidationError('ptk_id', 'Sarni bukan guru, jadi tidak bisa ditugaskan mengajar.', fn () => $this->service()->buat($this->operator, $this->data(['ptk_id' => $tendik->id])));

        $this->hafida->update(['status' => StatusPtk::Mutasi, 'tanggal_keluar' => '2026-10-01']);
        $this->assertValidationError('ptk_id', 'Hafida tidak aktif (status Mutasi), jadi tidak bisa ditugaskan mengajar.', fn () => $this->service()->buat($this->operator, $this->data()));
    }

    public function test_the_tingkat_must_belong_to_the_school_level(): void
    {
        $this->assertValidationError('tingkat', 'Tingkat VII tidak ada di jenjang SMA.', fn () => $this->service()->buat($this->operator, $this->data(['tingkat' => 7])));
    }

    public function test_a_group_name_appears_once_per_subject_and_semester(): void
    {
        $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 1']));

        $this->assertValidationError('nama', 'Kelompok BIO 1 sudah ada untuk Biologi di semester ini.', fn () => $this->service()->buat($this->operator, $this->data(['nama' => 'bio 1'])));

        $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 1', 'mata_pelajaran_id' => $this->kimia->id]));
        $this->assertSame(2, KelompokMapelPilihan::query()->count());
    }

    /**
     * Nomor kelompok urut per semester, tingkat, dan mapel, mulai 1;
     * semester, tingkat, atau mapel lain punya urutannya sendiri.
     */
    public function test_nomor_kelompok_urut_per_semester_tingkat_dan_mapel(): void
    {
        $genap = $this->tahunAjaran->semester()->where('jenis', 'genap')->sole();
        $nomor = fn (array $data): int => $this->service()->buat($this->operator, $this->data($data))->nomor;

        $this->assertSame(
            [1, 2, 3, 1, 1, 1],
            [
                $nomor(['nama' => 'Biologi Reguler']),
                $nomor(['nama' => 'Biologi Lanjutan']),
                $nomor(['nama' => 'Biologi Akselerasi']),
                $nomor(['nama' => 'Biologi X', 'tingkat' => 10]),
                $nomor(['nama' => 'Kimia', 'mata_pelajaran_id' => $this->kimia->id]),
                $nomor(['nama' => 'Biologi Genap', 'semester_id' => $genap->id]),
            ],
        );
    }

    /**
     * Nomor baru = nomor tertinggi yang ada + 1: nomor tertinggi yang
     * dihapus dipakai lagi (kelompok yang boleh dihapus belum pernah
     * dipakai), celah di tengah tidak diisi.
     */
    public function test_nomor_baru_adalah_nomor_tertinggi_ditambah_satu(): void
    {
        $satu = $this->service()->buat($this->operator, $this->data(['nama' => 'A']));
        $dua = $this->service()->buat($this->operator, $this->data(['nama' => 'B']));
        $tiga = $this->service()->buat($this->operator, $this->data(['nama' => 'C']));

        $this->service()->hapus($this->operator, $tiga);
        $this->assertSame(3, $this->service()->buat($this->operator, $this->data(['nama' => 'D']))->nomor);

        $this->service()->hapus($this->operator, $dua);
        $this->assertSame(4, $this->service()->buat($this->operator, $this->data(['nama' => 'E']))->nomor);
        $this->assertSame([1, 3, 4], KelompokMapelPilihan::query()->orderBy('nomor')->pluck('nomor')->all());
        $this->assertSame(1, $satu->refresh()->nomor);
    }

    /**
     * Mengubah kelompok, termasuk namanya, tidak mengubah nomornya; nomor
     * dari data form diabaikan.
     */
    public function test_mengubah_kelompok_tidak_mengubah_nomornya(): void
    {
        $this->service()->buat($this->operator, $this->data(['nama' => 'Biologi 1']));
        $kelompok = $this->service()->buat($this->operator, $this->data(['nama' => 'Biologi 2']));

        $this->service()->ubah($this->operator, $kelompok, ['nama' => 'Biologi Unggulan', 'ptk_id' => $this->hafida->id, 'jp' => 4, 'nomor' => 9]);
        $this->service()->buat($this->operator, $this->data(['nama' => 'Biologi 0', 'nomor' => 7]));

        $this->assertSame(['Biologi 1' => 1, 'Biologi Unggulan' => 2, 'Biologi 0' => 3], KelompokMapelPilihan::query()->orderBy('nomor')->pluck('nomor', 'nama')->all());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function isianTidakSah(): array
    {
        return [
            'nama kosong' => ['nama', '   '],
            'nama 31 karakter' => ['nama', str_repeat('A', 31)],
            'jp 0' => ['jp', 0],
            'jp 61' => ['jp', 61],
            'kapasitas 0' => ['kapasitas', 0],
            'kapasitas 100' => ['kapasitas', 100],
        ];
    }

    #[DataProvider('isianTidakSah')]
    public function test_name_jp_and_capacity_are_checked(string $field, mixed $nilai): void
    {
        $this->assertValidationError($field, null, fn () => $this->service()->buat($this->operator, $this->data([$field => $nilai])));
    }

    public function test_an_earlier_semester_is_read_only(): void
    {
        $lama = $this->tahunAjaran('2025/2026')->semester()->where('jenis', 'genap')->sole();
        $this->assertValidationError('semester_id', 'Semester Genap 2025/2026 sudah lewat. Kelompok hanya bisa diubah untuk semester aktif atau sesudahnya.', fn () => $this->service()->buat($this->operator, $this->data(['semester_id' => $lama->id])));

        $kelompok = KelompokMapelPilihan::factory()->create(['semester_id' => $lama->id, 'mata_pelajaran_id' => $this->biologi->id, 'ptk_id' => $this->hafida->id]);
        $siswa = $this->siswa('Budi', $this->xia);

        foreach ([
            fn () => $this->service()->ubah($this->operator, $kelompok, ['nama' => 'BARU', 'ptk_id' => $this->hafida->id, 'jp' => 4, 'kapasitas' => null]),
            fn () => $this->service()->hapus($this->operator, $kelompok),
            fn () => $this->service()->tambahAnggota($this->operator, $kelompok, $siswa),
        ] as $aksi) {
            try {
                $aksi();
                $this->fail('A group of an earlier semester was changed.');
            } catch (PelanggaranAturanAkademik $exception) {
                $this->assertSame('Semester Genap 2025/2026 sudah lewat. Kelompoknya hanya bisa dilihat.', $exception->getMessage());
            }
        }
    }

    public function test_a_group_can_be_changed_but_its_capacity_not_below_its_active_members(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data(['kapasitas' => 3]));
        $darto = Ptk::factory()->for(User::factory()->state(['name' => 'Darto']))->create();
        foreach (['Budi', 'Citra'] as $nama) {
            $this->service()->tambahAnggota($this->operator, $kelompok, $this->siswa($nama, $this->xia));
        }

        $this->service()->ubah($this->operator, $kelompok, ['nama' => 'BIO A', 'ptk_id' => $darto->id, 'jp' => 3, 'kapasitas' => 2]);
        $this->assertSame(['BIO A', $darto->id, 3, 2], [$kelompok->fresh()->nama, $kelompok->fresh()->ptk_id, $kelompok->fresh()->jp, $kelompok->fresh()->kapasitas]);

        $this->assertValidationError('kapasitas', 'Kapasitas tidak boleh kurang dari jumlah anggota aktif (2).', fn () => $this->service()->ubah($this->operator, $kelompok, ['nama' => 'BIO A', 'ptk_id' => $darto->id, 'jp' => 3, 'kapasitas' => 1]));
    }

    public function test_a_group_with_members_cannot_be_deleted(): void
    {
        $kosong = $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 2']));
        $kelompok = $this->service()->buat($this->operator, $this->data());
        $this->service()->tambahAnggota($this->operator, $kelompok, $this->siswa('Budi', $this->xia));

        $this->service()->hapus($this->operator, $kosong);
        $this->assertNull($kosong->fresh());

        try {
            $this->service()->hapus($this->operator, $kelompok);
            $this->fail('A group with members was deleted.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Kelompok BIO 1 sudah punya 1 anggota dan tidak bisa dihapus. Keluarkan anggotanya dulu.', $exception->getMessage());
        }
    }

    public function test_a_member_copies_the_groups_semester_and_subject_and_is_logged(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data());
        $budi = $this->siswa('Budi', $this->xia);

        $anggota = $this->service()->tambahAnggota($this->operator, $kelompok, $budi);

        $this->assertSame([$kelompok->id, $this->ganjil->id, $this->biologi->id, $budi->id], [$anggota->kelompok_id, $anggota->semester_id, $anggota->mata_pelajaran_id, $anggota->siswa_id]);
        $log = Activity::query()->where('event', 'siswa_masuk_kelompok_pilihan')->sole();
        $this->assertTrue($log->causer->is($this->operator));
        $this->assertTrue($log->subject->is($budi));
        $this->assertSame(['kelompok' => 'BIO 1 BIO Ganjil 2026/2027'], $log->attribute_changes['attributes']);
    }

    public function test_a_member_must_be_an_active_student_of_the_same_tingkat_in_that_school_year(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data());
        $keluar = $this->siswa('Dewi', $this->xia);
        $keluar->update(['status' => StatusSiswa::Keluar, 'tanggal_keluar' => '2026-11-01']);
        $tanpaRombel = Siswa::factory()->for(User::factory()->state(['name' => 'Eko']))->create();

        foreach ([
            [$keluar, 'Dewi tidak aktif dan tidak bisa ditambahkan ke kelompok.'],
            [$tanpaRombel, 'Eko belum punya rombel di tahun ajaran 2026/2027.'],
            [$this->siswa('Fani', $this->xa), 'Fani ada di X-A, bukan tingkat XI.'],
        ] as [$siswa, $pesan]) {
            try {
                $this->service()->tambahAnggota($this->operator, $kelompok, $siswa);
                $this->fail("{$siswa->user->name} was added.");
            } catch (PelanggaranAturanAkademik $exception) {
                $this->assertSame($pesan, $exception->getMessage());
            }
        }

        $this->assertSame(0, AnggotaKelompokMapelPilihan::query()->count());
    }

    public function test_a_student_is_in_at_most_one_group_per_subject_and_may_take_any_number_of_subjects(): void
    {
        $bio1 = $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 1']));
        $bio2 = $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 2']));
        $kim1 = $this->service()->buat($this->operator, $this->data(['nama' => 'KIM 1', 'mata_pelajaran_id' => $this->kimia->id]));
        $budi = $this->siswa('Budi', $this->xia);
        $this->service()->tambahAnggota($this->operator, $bio1, $budi);

        try {
            $this->service()->tambahAnggota($this->operator, $bio2, $budi);
            $this->fail('A student joined two groups of one subject.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Budi sudah di kelompok BIO 1 untuk Biologi.', $exception->getMessage());
        }

        $this->service()->tambahAnggota($this->operator, $kim1, $budi);
        $this->assertSame(2, AnggotaKelompokMapelPilihan::query()->where('siswa_id', $budi->id)->count());
    }

    public function test_a_concurrent_join_of_the_same_subject_ends_as_a_clear_refusal(): void
    {
        $bio1 = $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 1']));
        $bio2 = $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 2']));
        $budi = $this->siswa('Budi', $this->xia);
        AnggotaKelompokMapelPilihan::creating(function (AnggotaKelompokMapelPilihan $anggota) use ($bio2): void {
            DB::table('anggota_kelompok_mapel_pilihan')->insert(['kelompok_id' => $bio2->id, 'semester_id' => $anggota->semester_id, 'mata_pelajaran_id' => $anggota->mata_pelajaran_id, 'siswa_id' => $anggota->siswa_id]);
        });

        try {
            $this->service()->tambahAnggota($this->operator, $bio1, $budi);
            $this->fail('The concurrent join was not refused.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Budi baru saja dimasukkan ke kelompok lain untuk mapel ini. Periksa daftar, lalu coba lagi.', $exception->getMessage());
        }
    }

    public function test_a_full_group_refuses_a_member_and_students_who_left_do_not_count(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data(['kapasitas' => 2]));
        $this->service()->tambahAnggota($this->operator, $kelompok, $this->siswa('Budi', $this->xia));
        $citra = $this->siswa('Citra', $this->xib);
        $this->service()->tambahAnggota($this->operator, $kelompok, $citra);

        try {
            $this->service()->tambahAnggota($this->operator, $kelompok, $this->siswa('Dewi', $this->xia));
            $this->fail('A full group took one more member.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Kelompok BIO 1 sudah penuh (2 siswa aktif). Naikkan kapasitasnya dulu.', $exception->getMessage());
        }

        $citra->update(['status' => StatusSiswa::Keluar, 'tanggal_keluar' => '2026-11-20']);
        $this->service()->tambahAnggota($this->operator, $kelompok, $this->siswa('Eko', $this->xia));

        $this->assertSame(3, AnggotaKelompokMapelPilihan::query()->where('kelompok_id', $kelompok->id)->count());
    }

    public function test_several_students_are_added_one_by_one_with_a_report_for_each_that_failed(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data(['kapasitas' => 2]));
        $budi = $this->siswa('Budi', $this->xia);
        $fani = $this->siswa('Fani', $this->xa);
        $citra = $this->siswa('Citra', $this->xib);
        $dewi = $this->siswa('Dewi', $this->xia);

        $hasil = $this->service()->tambahAnggotaBanyak($this->operator, $kelompok, [$budi, $fani, $citra, $dewi]);

        $this->assertSame([$budi->id, $citra->id], $hasil['berhasil']);
        $this->assertSame([
            $fani->id => 'Fani ada di X-A, bukan tingkat XI.',
            $dewi->id => 'Kelompok BIO 1 sudah penuh (2 siswa aktif). Naikkan kapasitasnya dulu.',
        ], $hasil['gagal']);
    }

    public function test_an_active_member_can_be_taken_out_and_a_member_who_left_stays_as_history(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data());
        $budi = $this->siswa('Budi', $this->xia);
        $citra = $this->siswa('Citra', $this->xia);
        $anggotaBudi = $this->service()->tambahAnggota($this->operator, $kelompok, $budi);
        $anggotaCitra = $this->service()->tambahAnggota($this->operator, $kelompok, $citra);
        $citra->update(['status' => StatusSiswa::Keluar, 'tanggal_keluar' => '2026-11-20']);

        $this->service()->keluarkanAnggota($this->operator, $anggotaBudi);
        $this->assertNull($anggotaBudi->fresh());
        $log = Activity::query()->where('event', 'siswa_keluar_kelompok_pilihan')->sole();
        $this->assertTrue($log->subject->is($budi));

        try {
            $this->service()->keluarkanAnggota($this->operator, $anggotaCitra);
            $this->fail('The membership of a student who left was removed.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Citra sudah tidak aktif. Keanggotaannya menjadi riwayat dan tidak bisa dihapus.', $exception->getMessage());
        }

        $this->assertNotNull($anggotaCitra->fresh());
    }

    public function test_adding_a_member_takes_no_identity_lock_and_counts_the_capacity_with_a_locking_join(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data(['kapasitas' => 30]));
        $budi = $this->siswa('Budi', $this->xia);
        $terkunci = [];
        DB::listen(function (QueryExecuted $query) use (&$terkunci): void {
            if (preg_match('/(for update|lock in share mode)$/i', $query->sql) === 1) {
                $terkunci[] = $query->sql;
            }
        });

        $this->service()->tambahAnggota($this->operator, $kelompok, $budi);

        $this->assertSame([], array_values(array_filter($terkunci, fn (string $sql): bool => str_contains($sql, 'kunci_identitas'))));
        $tabel = array_map(fn (string $sql): string => preg_match('/ from `(\w+)`/i', $sql, $cocok) === 1 ? $cocok[1] : '?', $terkunci);
        $this->assertSame(['semester', 'mata_pelajaran', 'kelompok_mapel_pilihan', 'siswa', 'penempatan_rombel', 'anggota_kelompok_mapel_pilihan'], array_values(array_unique($tabel)));
        $hitungan = array_values(array_filter($terkunci, fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'anggota_kelompok_mapel_pilihan')));
        $this->assertCount(1, $hitungan);
        $this->assertStringContainsString('inner join `siswa`', $hitungan[0]);
    }

    public function test_a_member_may_move_within_the_tingkat_but_not_to_another_or_lose_the_placement(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data());
        $budi = $this->siswa('Budi', $this->xia);
        $this->service()->tambahAnggota($this->operator, $kelompok, $budi);
        $penempatan = app(PenempatanRombelService::class);

        $penempatan->pindahkan($this->operator, $budi, $this->xib);

        foreach ([
            fn () => $penempatan->pindahkan($this->operator, $budi, $this->xa),
            fn () => $penempatan->hapus($this->operator, PenempatanRombel::query()->where('siswa_id', $budi->id)->sole()),
        ] as $aksi) {
            try {
                $aksi();
                $this->fail('A member of a group left its tingkat.');
            } catch (PelanggaranAturanAkademik $exception) {
                $this->assertSame('Budi masih anggota kelompok mapel pilihan tingkat XI: BIO 1. Keluarkan dulu dari kelompoknya.', $exception->getMessage());
            }
        }

        $this->assertSame($this->xib->id, PenempatanRombel::query()->where('siswa_id', $budi->id)->sole()->rombel_id);
    }

    public function test_reactivating_a_student_is_refused_when_one_of_their_groups_is_full(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data(['kapasitas' => 1]));
        $citra = $this->siswa('Citra', $this->xia);
        $this->service()->tambahAnggota($this->operator, $kelompok, $citra);
        $citra->update(['status' => StatusSiswa::Keluar, 'tanggal_keluar' => '2026-11-20']);
        $this->service()->tambahAnggota($this->operator, $kelompok, $this->siswa('Budi', $this->xia));

        try {
            app(SiswaService::class)->aktifkanKembali(User::factory()->superAdmin()->create(), $citra);
            $this->fail('A student came back into a full group.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Kelompok BIO 1 sudah penuh (1 siswa aktif). Naikkan kapasitasnya dulu.', $exception->getMessage());
        }

        $this->assertSame(StatusSiswa::Keluar, $citra->fresh()->status);
    }

    public function test_changing_a_group_locks_the_teacher_before_the_groups_of_its_subject(): void
    {
        $kelompok = $this->service()->buat($this->operator, $this->data(['kapasitas' => 30]));
        $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 2']));
        $terkunci = [];
        DB::listen(function (QueryExecuted $query) use (&$terkunci): void {
            if (preg_match('/ from `(\w+)`.*(for update|lock in share mode)$/is', $query->sql, $cocok) === 1) {
                $terkunci[] = $cocok[1];
            }
        });

        $this->service()->ubah($this->operator, $kelompok, ['nama' => 'BIO A', 'ptk_id' => $this->hafida->id, 'jp' => 4, 'kapasitas' => 30]);

        $this->assertSame(['semester', 'mata_pelajaran', 'ptk', 'kelompok_mapel_pilihan', 'anggota_kelompok_mapel_pilihan'], array_values(array_unique($terkunci)));
    }

    public function test_the_tingkat_of_a_rombel_whose_students_are_in_groups_stays(): void
    {
        $bio = $this->service()->buat($this->operator, $this->data(['nama' => 'BIO 1']));
        $kim = $this->service()->buat($this->operator, $this->data(['nama' => 'KIM 1', 'mata_pelajaran_id' => $this->kimia->id]));
        $budi = $this->siswa('Budi', $this->xia);
        $this->service()->tambahAnggota($this->operator, $bio, $budi);
        $this->service()->tambahAnggota($this->operator, $kim, $budi);
        $this->service()->tambahAnggota($this->operator, $kim, $this->siswa('Citra', $this->xia));
        $this->siswa('Dewi', $this->xia);
        $this->siswa('Eko', $this->xib);
        $rombel = app(RombelService::class);

        try {
            $rombel->update($this->xia, ['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'C', 'kapasitas' => null]);
            $this->fail('The tingkat of a rombel with group members was changed.');
        } catch (ValidationException $exception) {
            $this->assertSame(['2 siswa XI-A masih anggota kelompok BIO 1, KIM 1. Keluarkan dulu dari kelompoknya.'], $exception->errors()['tingkat']);
        }

        $this->assertSame(Tingkat::XI, $this->xia->fresh()->tingkat);

        $rombel->update($this->xia, ['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 11, 'penanda' => 'D', 'kapasitas' => 36]);
        $rombel->update($this->xib, ['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 12, 'penanda' => 'B', 'kapasitas' => null]);
        $this->assertSame(['XI-D', Tingkat::XII], [$this->xia->fresh()->nama, $this->xib->fresh()->tingkat]);
    }

    public function test_a_school_year_with_groups_cannot_be_deleted(): void
    {
        $lain = $this->tahunAjaran('2027/2028');
        KelompokMapelPilihan::factory()->create(['semester_id' => $lain->semester()->where('jenis', 'ganjil')->sole()->id, 'mata_pelajaran_id' => $this->biologi->id, 'ptk_id' => $this->hafida->id]);

        try {
            app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $lain);
            $this->fail('A school year with groups was deleted.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame('Tahun ajaran 2027/2028 sudah dipakai oleh 1 kelompok mapel pilihan. Hapus kelompoknya dulu.', $exception->getMessage());
        }
    }

    public function test_a_subject_with_groups_cannot_stop_being_pilihan(): void
    {
        $this->service()->buat($this->operator, $this->data());

        $this->assertValidationError('jenis', 'Biologi dipakai oleh 1 kelompok mapel pilihan, jadi harus tetap berjenis pilihan.', fn () => app(MataPelajaranService::class)->update($this->biologi, ['kode' => 'BIO', 'nama' => 'Biologi', 'jenis' => 'umum']));
        $this->assertSame('pilihan', $this->biologi->fresh()->jenis->value);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(array $override = []): array
    {
        return [
            'semester_id' => $this->ganjil->id,
            'tingkat' => 11,
            'mata_pelajaran_id' => $this->biologi->id,
            'nama' => 'BIO 1',
            'ptk_id' => $this->hafida->id,
            'jp' => 4,
            'kapasitas' => null,
            ...$override,
        ];
    }

    private function siswa(string $nama, Rombel $rombel): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        app(PenempatanRombelService::class)->tempatkan($this->operator, $siswa, $rombel);

        return $siswa;
    }

    private function tahunAjaran(string $nama, bool $aktif = false): TahunAjaran
    {
        $tahun = (int) substr($nama, 0, 4);
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => $nama, 'tanggal_mulai' => "{$tahun}-07-13", 'tanggal_selesai' => ($tahun + 1).'-06-26']);

        if ($aktif) {
            app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        }

        return $tahunAjaran;
    }

    private function service(): KelompokMapelPilihanService
    {
        return app(KelompokMapelPilihanService::class);
    }

    private function assertValidationError(string $field, ?string $pesan, callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), 'Errors: '.json_encode($exception->errors()));

            if ($pesan !== null) {
                $this->assertSame([$pesan], $exception->errors()[$field]);
            }

            return;
        }

        $this->fail("Expected a validation error on [{$field}].");
    }
}
