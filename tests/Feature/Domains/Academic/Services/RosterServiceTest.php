<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\StatusVersiRoster;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\JadwalPelajaran;
use App\Domains\Academic\Services\KejadianPelajaran;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * RosterService: versi roster per semester (draf lalu terbit) dan entrinya.
 * Hari ini Senin 7 Desember 2026 pukul 06.30 WIB, di dalam Ganjil 2026/2027
 * (semester aktif, sampai 31 Desember); Genap mulai 1 Januari 2027. Senin
 * sampai Jumat memakai pola Reguler (6 jam pelajaran, jam pertama 07.00);
 * Sabtu dan Minggu tanpa pelajaran.
 */
class RosterServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private TahunAjaran $tahunAjaran;

    private Semester $ganjil;

    private Semester $genap;

    private Rombel $xa;

    private Rombel $xb;

    private MataPelajaran $mtk;

    private MataPelajaran $eng;

    private MataPelajaran $pjok;

    private Ptk $hafida;

    private Ptk $darto;

    private Ptk $sari;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        $this->seed(PeranDanIzinSeeder::class);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->operator = User::factory()->operator()->create();
        $this->tahunAjaran = $this->tahunAjaran('2026/2027', aktif: true);
        $this->ganjil = $this->tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->genap = $this->tahunAjaran->semester()->where('jenis', 'genap')->sole();
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->xb = app(RombelService::class)->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);
        $this->mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->eng = MataPelajaran::factory()->create(['kode' => 'ENG', 'nama' => 'Bahasa Inggris']);
        $this->pjok = MataPelajaran::factory()->pilihan()->create(['kode' => 'PJOK', 'nama' => 'Pendidikan Jasmani']);
        $this->hafida = $this->guru('Hafida');
        $this->darto = $this->guru('Darto');
        $this->sari = $this->guru('Sari');

        $reguler = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'pelajaran', 'mulai' => '08:30', 'selesai' => '09:15'],
            ['jenis' => 'pelajaran', 'mulai' => '09:15', 'selesai' => '10:00'],
            ['jenis' => 'istirahat', 'mulai' => '10:00', 'selesai' => '10:15'],
            ['jenis' => 'pelajaran', 'mulai' => '10:15', 'selesai' => '11:00'],
            ['jenis' => 'pelajaran', 'mulai' => '11:00', 'selesai' => '11:45'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }
    }

    public function test_the_database_refuses_an_entry_without_a_source(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('entri_roster_tepat_satu_sumber');

        DB::table('entri_roster')->insert(['versi_roster_id' => $draf->id, 'hari' => 1, 'jam_ke' => 1, 'penugasan_mengajar_id' => null, 'kelompok_mapel_pilihan_id' => null]);
    }

    public function test_the_database_refuses_an_entry_with_two_sources(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $kelompok = $this->kelompok('PJOK 1', $this->sari);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('entri_roster_tepat_satu_sumber');

        DB::table('entri_roster')->insert(['versi_roster_id' => $draf->id, 'hari' => 1, 'jam_ke' => 1, 'penugasan_mengajar_id' => $penugasan->id, 'kelompok_mapel_pilihan_id' => $kelompok->id]);
    }

    public function test_the_database_keeps_one_draft_per_semester(): void
    {
        $this->service()->buatDraf($this->operator, $this->ganjil);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('versi_roster')->insert(['semester_id' => $this->ganjil->id, 'status' => 'draf']);
    }

    public function test_the_database_keeps_one_published_version_per_date(): void
    {
        DB::table('versi_roster')->insert(['semester_id' => $this->genap->id, 'status' => 'terbit', 'berlaku_mulai' => '2027-01-04']);
        DB::table('versi_roster')->insert(['semester_id' => $this->genap->id, 'status' => 'draf', 'berlaku_mulai' => null]);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('versi_roster')->insert(['semester_id' => $this->genap->id, 'status' => 'terbit', 'berlaku_mulai' => '2027-01-04']);
    }

    public function test_an_empty_draft_is_created_and_logged(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);

        $this->assertSame([$this->ganjil->id, StatusVersiRoster::Draf, null, null, 0], [$draf->semester_id, $draf->status, $draf->berlaku_mulai, $draf->disalin_dari_id, $draf->entri()->count()]);
        $log = Activity::query()->where('event', 'roster_draf_dibuat')->sole();
        $this->assertSame('Draf roster dibuat', $log->description);
        $this->assertSame('Roster Ganjil 2026/2027 (draf)', $log->getProperty('label'));
        $this->assertSame(['disalin_dari' => null, 'jumlah_jam' => 0], $log->attribute_changes['attributes']);
        $this->assertTrue($log->causer->is($this->operator));
    }

    public function test_a_semester_has_at_most_one_draft(): void
    {
        $this->service()->buatDraf($this->operator, $this->ganjil);

        $this->assertPelanggaran('Semester Ganjil 2026/2027 sudah punya draf roster. Lanjutkan draf itu atau hapus dulu.', fn () => $this->service()->buatDraf($this->operator, $this->ganjil));
        $this->assertSame(1, VersiRoster::query()->count());
    }

    public function test_a_draft_is_only_for_the_active_semester_or_later(): void
    {
        $lalu = $this->tahunAjaran('2025/2026')->semester()->where('jenis', 'genap')->sole();

        $this->assertPelanggaran('Semester Genap 2025/2026 sudah lewat. Roster hanya bisa dibuat untuk semester aktif atau sesudahnya.', fn () => $this->service()->buatDraf($this->operator, $lalu));
        $this->assertInstanceOf(VersiRoster::class, $this->service()->buatDraf($this->operator, $this->genap));
    }

    public function test_a_copy_takes_the_entries_of_the_latest_published_version(): void
    {
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $lama = $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $penugasan]]);
        $baru = $this->terbit($this->ganjil, '2026-12-14', [[Hari::Senin, 1, $penugasan], [Hari::Selasa, 2, $penugasan]], salinDari: $lama);

        $draf = $this->service()->buatDraf($this->operator, $this->ganjil, salin: true);

        $this->assertSame($baru->id, $draf->disalin_dari_id);
        $this->assertSame([[1, 1, $penugasan->id, null], [2, 2, $penugasan->id, null]], $this->isi($draf));
        $this->assertSame(['disalin_dari' => 'Roster Ganjil 2026/2027 mulai 2026-12-14', 'jumlah_jam' => 2], Activity::query()->where('event', 'roster_draf_dibuat')->latest('id')->first()->attribute_changes['attributes']);
    }

    public function test_a_copy_moves_an_ended_assignment_to_its_one_running_replacement(): void
    {
        $lama = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $tetap = $this->penugasan($this->xb, $this->mtk, $this->hafida);
        $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $lama], [Hari::Senin, 2, $tetap]]);
        $lama->update(['tanggal_selesai' => '2026-12-06', 'catatan_selesai' => 'Pindah tugas']);
        $pengganti = $this->penugasan($this->xa, $this->mtk, $this->darto);

        $draf = $this->service()->buatDraf($this->operator, $this->ganjil, salin: true);

        $this->assertSame([[1, 1, $pengganti->id, null], [1, 2, $tetap->id, null]], $this->isi($draf));
    }

    public function test_a_copy_keeps_an_ended_assignment_without_exactly_one_replacement(): void
    {
        $lama = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $lama]]);
        $lama->update(['tanggal_selesai' => '2026-12-06', 'catatan_selesai' => 'Pindah tugas']);
        $this->penugasan($this->xa, $this->mtk, $this->darto);
        $this->penugasan($this->xa, $this->mtk, $this->sari);

        $draf = $this->service()->buatDraf($this->operator, $this->ganjil, salin: true);

        $this->assertSame([[1, 1, $lama->id, null]], $this->isi($draf));
    }

    public function test_a_copy_needs_a_published_version(): void
    {
        $this->assertPelanggaran('Semester Ganjil 2026/2027 belum punya roster terbit untuk disalin.', fn () => $this->service()->buatDraf($this->operator, $this->ganjil, salin: true));
    }

    public function test_an_entry_is_filled_and_emptied_on_a_draft_and_logged(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);
        $kelompok = $this->kelompok('PJOK 1', $this->sari);

        $entri = $this->service()->aturEntri($this->operator, $draf, Hari::Rabu, 3, $kelompok);

        $this->assertSame([[3, 3, null, $kelompok->id]], $this->isi($draf));
        $this->assertSame(['hari' => 'Rabu', 'jam_ke' => 3, 'isi' => 'kelompok PJOK 1 (–) · PJOK 1 (Sari)'], Activity::query()->where('event', 'roster_jam_diisi')->sole()->attribute_changes['attributes']);

        $this->service()->hapusEntri($this->operator, $entri);

        $this->assertSame([], $this->isi($draf));
        $this->assertSame('Jam roster dikosongkan', Activity::query()->where('event', 'roster_jam_dikosongkan')->sole()->description);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function jamKeTidakSah(): array
    {
        return [
            'nol' => [0],
            'lebih dari 20' => [21],
        ];
    }

    #[DataProvider('jamKeTidakSah')]
    public function test_an_entry_needs_a_lesson_number_from_1_to_20(int $jamKe): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);

        $this->assertValidasi('jam_ke', ['Jam ke- harus bilangan bulat 1 sampai 20.'], fn () => $this->service()->aturEntri($this->operator, $draf, Hari::Senin, $jamKe, $this->penugasan($this->xa, $this->mtk, $this->hafida)));
    }

    public function test_an_entry_takes_an_assignment_of_the_same_semester(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);
        $genap = $this->penugasan($this->xa, $this->mtk, $this->hafida, semester: $this->genap);

        $this->assertValidasi('sumber', ['X-A Matematika (Hafida) bukan dari semester Ganjil 2026/2027.'], fn () => $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 1, $genap));
    }

    public function test_an_entry_takes_a_group_of_the_same_semester(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);
        $genap = $this->kelompok('PJOK 1', $this->sari, semester: $this->genap);

        $this->assertValidasi('sumber', ['kelompok PJOK 1 (–) · PJOK 1 (Sari) bukan dari semester Ganjil 2026/2027.'], fn () => $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 1, $genap));
    }

    public function test_an_entry_does_not_take_an_ended_assignment(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $penugasan->update(['tanggal_selesai' => '2026-12-01', 'catatan_selesai' => 'Pindah tugas']);

        $this->assertValidasi('sumber', ['Penugasan X-A Matematika (Hafida) sudah berakhir pada 2026-12-01.'], fn () => $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 1, $penugasan));
    }

    public function test_the_same_entry_twice_is_refused(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 1, $penugasan);

        $this->assertValidasi('sumber', ['Senin jam ke-1 sudah berisi X-A Matematika (Hafida).'], fn () => $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 1, $penugasan));
    }

    public function test_a_published_version_never_changes(): void
    {
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $versi = $this->terbit($this->ganjil, '2026-12-14', [[Hari::Senin, 1, $penugasan]]);
        $pesan = 'Roster yang sudah terbit tidak bisa diubah. Buat draf baru untuk revisi.';

        $this->assertPelanggaran($pesan, fn () => $this->service()->aturEntri($this->operator, $versi, Hari::Selasa, 1, $penugasan));
        $this->assertPelanggaran($pesan, fn () => $this->service()->hapusEntri($this->operator, $versi->entri()->sole()));
        $this->assertPelanggaran($pesan, fn () => $this->service()->terbitkan($this->operator, $versi, ['berlaku_mulai' => '2026-12-21', 'konfirmasi' => true]));
        $this->assertPelanggaran($pesan, fn () => $this->service()->hapusDraf($this->operator, $versi));
        $this->assertSame([[1, 1, $penugasan->id, null]], $this->isi($versi));
    }

    public function test_a_draft_is_published_from_its_date_and_logged(): void
    {
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 2);
        $draf = $this->draf($this->ganjil, [[Hari::Senin, 1, $penugasan], [Hari::Kamis, 4, $penugasan]]);

        $versi = $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14']);

        $this->assertSame([StatusVersiRoster::Terbit, '2026-12-14'], [$versi->status, $versi->berlaku_mulai?->toDateString()]);
        $log = Activity::query()->where('event', 'roster_diterbitkan')->sole();
        $this->assertSame('Roster diterbitkan', $log->description);
        $this->assertSame('Roster Ganjil 2026/2027 mulai 2026-12-14', $log->getProperty('label'));
        $this->assertSame(['berlaku_mulai' => '2026-12-14', 'jumlah_jam' => 2], $log->attribute_changes['attributes']);
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function tanggalBerlakuGenap(): array
    {
        return [
            'sehari sebelum semester' => ['2026-12-31', '06:30:00', 'Tanggal berlaku harus di dalam semester (2027-01-01 sampai 2027-06-26).'],
            'hari pertama semester' => ['2027-01-01', '06:30:00', null],
            'hari terakhir semester' => ['2027-06-26', '06:30:00', null],
            'sehari sesudah semester' => ['2027-06-27', '06:30:00', 'Tanggal berlaku harus di dalam semester (2027-01-01 sampai 2027-06-26).'],
        ];
    }

    #[DataProvider('tanggalBerlakuGenap')]
    public function test_the_date_lies_inside_the_semester(string $tanggal, string $jam, ?string $galat): void
    {
        $this->assertTanggalBerlaku($this->genap, $tanggal, $jam, $galat);
    }

    /**
     * Hari ini Senin; jam pertama mulai 07.00.
     *
     * @return array<string, array{string, string, string|null}>
     */
    public static function tanggalBerlakuHariIni(): array
    {
        return [
            'kemarin' => ['2026-12-06', '06:30:00', 'Roster baru berlaku paling cepat 2026-12-07.'],
            'hari ini sebelum jam pertama' => ['2026-12-07', '06:30:00', null],
            'hari ini sesudah jam pertama mulai' => ['2026-12-07', '07:10:00', 'Roster baru berlaku paling cepat 2026-12-08.'],
            'besok sesudah jam pertama hari ini' => ['2026-12-08', '07:10:00', null],
        ];
    }

    #[DataProvider('tanggalBerlakuHariIni')]
    public function test_the_date_follows_the_rule_of_today(string $tanggal, string $jam, ?string $galat): void
    {
        $this->assertTanggalBerlaku($this->ganjil, $tanggal, $jam, $galat);
    }

    public function test_a_date_already_taken_by_a_published_version_is_refused(): void
    {
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1);
        $this->terbit($this->ganjil, '2026-12-14', [[Hari::Senin, 1, $penugasan]]);
        $draf = $this->draf($this->ganjil, [[Hari::Senin, 2, $penugasan]]);

        $this->assertValidasi('berlaku_mulai', ['Sudah ada roster mulai 2026-12-14. Batalkan dulu atau pilih tanggal lain.'], fn () => $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14', 'konfirmasi' => true]));
    }

    public function test_an_empty_draft_is_not_published(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);

        $this->assertValidasi('entri', ['Draf ini belum berisi jam pelajaran.'], fn () => $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14']));
    }

    public function test_an_assignment_ended_before_the_date_is_refused(): void
    {
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1);
        $draf = $this->draf($this->ganjil, [[Hari::Senin, 1, $penugasan]]);
        $penugasan->update(['tanggal_selesai' => '2026-12-11', 'catatan_selesai' => 'Pindah tugas']);

        $this->assertGalatTerbit(['Senin jam ke-1: penugasan X-A Matematika (Hafida) sudah berakhir pada 2026-12-11.'], $draf, '2026-12-14');
    }

    public function test_a_teacher_in_two_places_at_once_is_refused(): void
    {
        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Selasa, 2, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)],
            [Hari::Selasa, 2, $this->penugasan($this->xb, $this->mtk, $this->hafida, jp: 1)],
        ]);

        $this->assertGalatTerbit(['Selasa jam ke-2: Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.'], $draf, '2026-12-14');
    }

    public function test_a_teacher_of_a_group_and_a_rombel_at_once_is_refused(): void
    {
        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Selasa, 2, $this->penugasan($this->xa, $this->mtk, $this->sari, jp: 1)],
            [Hari::Selasa, 2, $this->kelompok('PJOK 1', $this->sari, jp: 1)],
        ]);

        $this->assertGalatTerbit(['Selasa jam ke-2: Sari mengajar X-A Matematika dan kelompok PJOK 1 (–) · PJOK 1 sekaligus.'], $draf, '2026-12-14');
    }

    public function test_a_rombel_with_two_subjects_at_once_is_refused(): void
    {
        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Rabu, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)],
            [Hari::Rabu, 1, $this->penugasan($this->xa, $this->eng, $this->darto, jp: 1)],
        ]);

        $this->assertGalatTerbit(['Rabu jam ke-1: X-A mendapat dua pelajaran sekaligus, Bahasa Inggris dan Matematika.'], $draf, '2026-12-14');
    }

    /**
     * Team teaching: dua guru untuk rombel dan mapel yang sama pada jam yang
     * sama adalah satu pertemuan, jadi siswanya tidak bentrok.
     */
    public function test_team_teaching_in_one_slot_is_one_meeting(): void
    {
        $this->siswa('Andi', $this->xa);
        $draf = $this->draf($this->ganjil, [
            [Hari::Rabu, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)],
            [Hari::Rabu, 1, $this->penugasan($this->xa, $this->mtk, $this->darto, jp: 1)],
        ]);

        $versi = $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14']);

        $this->assertSame(StatusVersiRoster::Terbit, $versi->status);
    }

    public function test_team_teaching_is_named_once_in_a_student_clash(): void
    {
        $andi = $this->siswa('Andi', $this->xa);
        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Kamis, 3, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)],
            [Hari::Kamis, 3, $this->penugasan($this->xa, $this->mtk, $this->darto, jp: 1)],
            [Hari::Kamis, 3, $this->kelompok('PJOK 1', $this->sari, jp: 1, anggota: [$andi])],
        ]);

        $this->assertGalatTerbit(['Kamis jam ke-3: 1 siswa ada di X-A Matematika dan kelompok PJOK 1 (–) · PJOK 1 sekaligus (Andi).'], $draf, '2026-12-14');
    }

    public function test_a_group_member_with_a_rombel_lesson_at_once_is_refused(): void
    {
        $andi = $this->siswa('Andi', $this->xa);
        $budi = $this->siswa('Budi', $this->xa);
        $this->siswa('Citra', $this->xa);
        $kelompok = $this->kelompok('PJOK 1', $this->sari, jp: 1, anggota: [$budi, $andi]);
        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Kamis, 3, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)],
            [Hari::Kamis, 3, $kelompok],
        ]);

        $this->assertGalatTerbit(['Kamis jam ke-3: 2 siswa ada di X-A Matematika dan kelompok PJOK 1 (–) · PJOK 1 sekaligus (Andi, Budi).'], $draf, '2026-12-14');
    }

    public function test_a_member_of_two_groups_at_once_is_refused(): void
    {
        $andi = $this->siswa('Andi', $this->xa);
        $seni = MataPelajaran::factory()->pilihan()->create(['kode' => 'SBK', 'nama' => 'Seni Budaya']);
        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Kamis, 3, $this->kelompok('PJOK 1', $this->sari, jp: 1, anggota: [$andi])],
            [Hari::Kamis, 3, $this->kelompok('SBK 1', $this->darto, jp: 1, anggota: [$andi], mapel: $seni)],
        ]);

        $this->assertGalatTerbit(['Kamis jam ke-3: 1 siswa ada di kelompok PJOK 1 (–) · PJOK 1 dan kelompok SBK 1 (–) · SBK 1 sekaligus (Andi).'], $draf, '2026-12-14');
    }

    /**
     * Kelompok lintas rombel: anggota dari X-A dan X-B. Pelajaran X-B pada
     * jam yang sama hanya bentrok dengan anggota dari X-B.
     */
    public function test_a_group_across_rombel_clashes_only_with_its_members_rombel(): void
    {
        $andi = $this->siswa('Andi', $this->xa);
        $dewi = $this->siswa('Dewi', $this->xb);
        $kelompok = $this->kelompok('PJOK 1', $this->sari, jp: 1, anggota: [$andi, $dewi]);
        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Jumat, 2, $kelompok],
            [Hari::Jumat, 2, $this->penugasan($this->xb, $this->eng, $this->darto, jp: 1)],
        ]);

        $this->assertGalatTerbit(['Jumat jam ke-2: 1 siswa ada di X-B Bahasa Inggris dan kelompok PJOK 1 (–) · PJOK 1 sekaligus (Dewi).'], $draf, '2026-12-14');
    }

    public function test_a_clash_names_at_most_five_students(): void
    {
        $anggota = [];

        foreach (['Andi', 'Budi', 'Citra', 'Dedi', 'Eka', 'Fajar', 'Gita'] as $nama) {
            $anggota[] = $this->siswa($nama, $this->xa);
        }

        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Kamis, 3, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)],
            [Hari::Kamis, 3, $this->kelompok('PJOK 1', $this->sari, jp: 1, anggota: $anggota)],
        ]);

        $this->assertGalatTerbit(['Kamis jam ke-3: 7 siswa ada di X-A Matematika dan kelompok PJOK 1 (–) · PJOK 1 sekaligus (Andi, Budi, Citra, Dedi, Eka, dan 2 lainnya).'], $draf, '2026-12-14');
    }

    /**
     * Jumlah jam dibaca dari jadwal mingguan pada minggu mulai berlakunya,
     * jadi libur pada minggu itu tidak membuat entri ditolak.
     */
    public function test_a_lesson_number_the_day_does_not_have_is_refused(): void
    {
        HariLibur::factory()->create(['nama' => 'Libur', 'tanggal_mulai' => '2026-12-14', 'tanggal_selesai' => '2026-12-18', 'kelompok' => null]);
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 3);
        $draf = $this->draf($this->ganjil, [
            [Hari::Jumat, 6, $penugasan],
            [Hari::Jumat, 7, $penugasan],
            [Hari::Sabtu, 1, $penugasan],
        ]);

        $this->assertGalatTerbit([
            'Jumat jam ke-7: hari Jumat hanya punya 6 jam pelajaran.',
            'Sabtu jam ke-1: hari Sabtu tidak punya jam pelajaran.',
        ], $draf, '2026-12-14');
    }

    public function test_hours_that_differ_from_the_jp_need_a_confirmation(): void
    {
        $kurang = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 2);
        $this->penugasan($this->xb, $this->eng, $this->darto, jp: 2);
        $kelompok = $this->kelompok('PJOK 1', $this->sari, jp: 1);
        $draf = $this->draf($this->ganjil, [
            [Hari::Senin, 1, $kurang],
            [Hari::Senin, 2, $kelompok],
            [Hari::Selasa, 2, $kelompok],
        ]);

        $peringatan = [
            'X-A Matematika (Hafida): 1 jam di roster, JP 2.',
            'X-B Bahasa Inggris (Darto): belum ada di roster, JP 2.',
            'kelompok PJOK 1 (–) · PJOK 1 (Sari): 2 jam di roster, JP 1.',
        ];
        $this->assertValidasi('konfirmasi', $peringatan, fn () => $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14']));
        $this->assertSame(StatusVersiRoster::Draf, $draf->fresh()->status);

        $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14', 'konfirmasi' => true]);

        $this->assertSame(StatusVersiRoster::Terbit, $draf->fresh()->status);
        $this->assertSame($peringatan, Activity::query()->where('event', 'roster_diterbitkan')->sole()->getProperty('peringatan'));
    }

    /**
     * Minggu pertama diperiksa keras (lihat di atas). Jadwal mingguan yang
     * sudah dijadwalkan berubah sesudahnya diperingatkan: Senin memakai pola
     * Pendek (3 jam) mulai 21 Desember, jadi jam ke-5 dan ke-6 roster hilang
     * mulai tanggal itu.
     */
    public function test_a_later_scheduled_weekly_change_that_drops_roster_hours_needs_a_confirmation(): void
    {
        $pendek = app(PolaJamService::class)->buat($this->operator, ['nama' => 'Pendek', 'slot' => [
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:30'],
            ['jenis' => 'pelajaran', 'mulai' => '07:30', 'selesai' => '08:00'],
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:30'],
        ]]);
        PolaJamMingguan::query()->create(['hari' => Hari::Senin, 'berlaku_mulai' => '2026-12-21', 'pola_jam_id' => $pendek->id]);
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 2);
        $draf = $this->draf($this->ganjil, [[Hari::Senin, 5, $penugasan], [Hari::Senin, 6, $penugasan]]);
        $peringatan = ['Roster: Senin jam ke-5 dan ke-6 (X-A Matematika) tidak ada mulai 2026-12-21.'];

        $this->assertSame(['galat' => [], 'peringatan' => $peringatan], $this->service()->pratinjauTerbit($draf, '2026-12-14'));
        $this->assertValidasi('konfirmasi', $peringatan, fn () => $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14']));

        $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14', 'konfirmasi' => true]);

        $this->assertSame(StatusVersiRoster::Terbit, $draf->fresh()->status);
    }

    public function test_a_scheduled_version_is_cancelled_and_logged(): void
    {
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1);
        $berlaku = $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $penugasan]]);
        $terjadwal = $this->terbit($this->ganjil, '2026-12-14', [[Hari::Senin, 2, $penugasan]], salinDari: $berlaku);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));

        $this->service()->batalkan($this->operator, $terjadwal);

        $this->assertSame([$berlaku->id], VersiRoster::query()->pluck('id')->all());
        $this->assertSame(1, EntriRoster::query()->count());
        $log = Activity::query()->where('event', 'roster_dibatalkan')->sole();
        $this->assertSame(['Roster dibatalkan', 'Roster Ganjil 2026/2027 mulai 2026-12-14'], [$log->description, $log->getProperty('label')]);
        $this->assertSame(['berlaku_mulai' => '2026-12-14', 'jumlah_jam' => 1], $log->attribute_changes['attributes']);
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function pembatalanHariIni(): array
    {
        return [
            'sebelum jam pertama' => ['06:30:00', null],
            'sesudah jam pertama mulai' => ['07:10:00', 'Roster ini sudah mulai berlaku pada 2026-12-07, jadi tidak bisa dibatalkan. Terbitkan revisi untuk mengubahnya.'],
        ];
    }

    #[DataProvider('pembatalanHariIni')]
    public function test_a_version_of_today_is_cancelled_only_before_the_first_lesson(string $jam, ?string $galat): void
    {
        $versi = $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)]]);
        $this->travelTo(CarbonImmutable::parse("2026-12-07 {$jam}", 'Asia/Jakarta'));

        if ($galat !== null) {
            $this->assertPelanggaran($galat, fn () => $this->service()->batalkan($this->operator, $versi));
            $this->assertTrue($versi->exists());

            return;
        }

        $this->service()->batalkan($this->operator, $versi);
        $this->assertSame(0, VersiRoster::query()->count());
    }

    public function test_a_draft_is_deleted_not_cancelled(): void
    {
        $draf = $this->draf($this->ganjil, [[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)]]);

        $this->assertPelanggaran('Draf belum terbit, jadi tidak perlu dibatalkan. Hapus drafnya kalau tidak dipakai.', fn () => $this->service()->batalkan($this->operator, $draf));

        $this->service()->hapusDraf($this->operator, $draf);

        $this->assertSame([0, 0], [VersiRoster::query()->count(), EntriRoster::query()->count()]);
        $log = Activity::query()->where('event', 'roster_draf_dihapus')->sole();
        $this->assertSame(['Draf roster dihapus', 'Roster Ganjil 2026/2027 (draf)', ['jumlah_jam' => 1]], [$log->description, $log->getProperty('label'), $log->attribute_changes['attributes']]);
    }

    public function test_an_assignment_in_the_roster_cannot_be_deleted(): void
    {
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $this->draf($this->ganjil, [[Hari::Senin, 1, $penugasan], [Hari::Selasa, 1, $penugasan], [Hari::Rabu, 1, $penugasan]]);

        $this->assertPelanggaran('Penugasan ini sudah dipakai oleh 3 jam di roster dan tidak bisa dihapus. Akhiri saja penugasannya.', fn () => app(PenugasanMengajarService::class)->hapus($this->operator, $penugasan));
    }

    public function test_a_group_in_the_roster_cannot_be_deleted(): void
    {
        $kelompok = $this->kelompok('PJOK 1', $this->sari);
        $this->draf($this->ganjil, [[Hari::Senin, 1, $kelompok], [Hari::Selasa, 1, $kelompok]]);

        $this->assertPelanggaran('Kelompok PJOK 1 sudah dipakai oleh 2 jam di roster dan tidak bisa dihapus.', fn () => app(KelompokMapelPilihanService::class)->hapus($this->operator, $kelompok));
    }

    /**
     * @return array<string, array{int, int, string}>
     */
    public static function rosterTahunAjaran(): array
    {
        return [
            'draf saja' => [1, 0, 'Tahun ajaran 2027/2028 sudah dipakai oleh 1 draf roster. Hapus drafnya dulu di halaman Roster Pelajaran.'],
            'terbit saja' => [0, 2, 'Tahun ajaran 2027/2028 sudah dipakai oleh 2 roster terbit. Batalkan dulu di halaman Roster Pelajaran; roster yang sudah mulai berlaku tidak bisa dibatalkan.'],
            'draf dan terbit' => [1, 1, 'Tahun ajaran 2027/2028 sudah dipakai oleh 1 draf roster dan 1 roster terbit. Hapus drafnya dan batalkan roster terbitnya dulu di halaman Roster Pelajaran; roster yang sudah mulai berlaku tidak bisa dibatalkan.'],
        ];
    }

    #[DataProvider('rosterTahunAjaran')]
    public function test_a_school_year_with_a_roster_cannot_be_deleted(int $draf, int $terbit, string $pesan): void
    {
        $lain = $this->tahunAjaran('2027/2028');
        $semester = $lain->semester()->orderBy('tanggal_mulai')->get();

        if ($draf > 0) {
            VersiRoster::factory()->create(['semester_id' => $semester[0]->id]);
        }

        foreach (array_slice(['2027-08-02', '2028-01-03'], 0, $terbit) as $nomor => $tanggal) {
            VersiRoster::factory()->terbit($tanggal)->create(['semester_id' => $semester[$nomor]->id]);
        }

        $this->assertPelanggaran($pesan, fn () => app(TahunAjaranService::class)->delete(User::factory()->superAdmin()->create(), $lain));
    }

    /**
     * Rekan team teaching yang dipakai versi itu bukan pengganti: A dan B
     * mengajar X-A Matematika bersama, A berakhir tanpa penugasan baru, jadi
     * jam A tetap disalin apa adanya (tampil tanpa guru), sama seperti
     * JadwalPelajaran.
     */
    public function test_a_copy_does_not_take_a_team_teaching_partner_as_replacement(): void
    {
        $hafida = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1);
        $darto = $this->penugasan($this->xa, $this->mtk, $this->darto, jp: 1);
        $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $hafida], [Hari::Senin, 1, $darto]]);
        $hafida->update(['tanggal_selesai' => '2026-12-06', 'catatan_selesai' => 'Pindah tugas']);

        $draf = $this->service()->buatDraf($this->operator, $this->ganjil, salin: true);

        $this->assertEqualsCanonicalizing([[1, 1, $hafida->id, null], [1, 1, $darto->id, null]], $this->isi($draf));
        $guru = array_map(fn (KejadianPelajaran $kejadian): ?string => $kejadian->ptk?->user->name, app(JadwalPelajaran::class)->untuk('2026-12-07'));
        $this->assertEqualsCanonicalizing([null, 'Darto'], $guru);
    }

    /**
     * Dua penugasan yang berakhir pada jam yang sama dan digantikan penugasan
     * yang sama akan membuat jam itu berisi penugasan pengganti dua kali.
     * Indeks unik menolaknya; pengguna mendapat pesan, bukan galat 500.
     */
    public function test_a_copy_that_would_hold_one_assignment_twice_is_refused_readably(): void
    {
        $hafida = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1);
        $sari = $this->penugasan($this->xa, $this->mtk, $this->sari, jp: 1);
        $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $hafida], [Hari::Senin, 1, $sari]]);
        $hafida->update(['tanggal_selesai' => '2026-12-06', 'catatan_selesai' => 'Pindah tugas']);
        $sari->update(['tanggal_selesai' => '2026-12-06', 'catatan_selesai' => 'Pindah tugas']);
        $this->penugasan($this->xa, $this->mtk, $this->darto, jp: 1);

        $this->assertPelanggaran(
            'Roster tidak bisa disalin karena dua penugasan yang sudah berakhir pada jam yang sama digantikan oleh satu penugasan yang sama. Buat draf kosong, lalu isi ulang jam itu.',
            fn () => $this->service()->buatDraf($this->operator, $this->ganjil, salin: true),
        );
        $this->assertSame(1, VersiRoster::query()->count());
    }

    /**
     * "Hari ini" salinan dibaca lewat WaktuSekolah (zona waktu sekolah),
     * bukan today() zona waktu bawaan PHP: Senin 7 Desember pukul 00.30 WIB
     * masih Minggu 6 Desember menurut UTC. Penugasan yang selesai 6 Desember
     * sudah berakhir pada hari sekolah itu, jadi dialihkan ke penggantinya.
     */
    public function test_a_copy_reads_today_through_the_school_clock(): void
    {
        $lama = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $lama]]);
        $lama->update(['tanggal_selesai' => '2026-12-06', 'catatan_selesai' => 'Pindah tugas']);
        $pengganti = $this->penugasan($this->xa, $this->mtk, $this->darto);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 00:30:00', 'Asia/Jakarta'));
        $zonaAsal = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            $draf = $this->service()->buatDraf($this->operator, $this->ganjil, salin: true);
        } finally {
            date_default_timezone_set($zonaAsal);
        }

        $this->assertSame([[1, 1, $pengganti->id, null]], $this->isi($draf));
    }

    public function test_the_operator_manages_rosters_and_other_roles_do_not(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);
        $petugas = User::factory()->create();
        $petugas->assignRole(Peran::PetugasPresensi->value);

        foreach (['viewAny', 'create'] as $kemampuan) {
            $this->assertTrue($this->operator->can($kemampuan, VersiRoster::class), $kemampuan);
            $this->assertFalse($petugas->can($kemampuan, VersiRoster::class), $kemampuan);
        }

        foreach (['view', 'update', 'delete'] as $kemampuan) {
            $this->assertTrue($this->operator->can($kemampuan, $draf), $kemampuan);
            $this->assertFalse($petugas->can($kemampuan, $draf), $kemampuan);
        }
    }

    public function test_publishing_locks_in_one_order_without_an_identity_lock(): void
    {
        $andi = $this->siswa('Andi', $this->xa);
        $draf = $this->draf($this->ganjil, [
            [Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)],
            [Hari::Senin, 2, $this->kelompok('PJOK 1', $this->sari, jp: 1, anggota: [$andi])],
        ]);

        $this->assertUrutanKunci(['tahun_ajaran', 'semester', 'penugasan_mengajar', 'kelompok_mapel_pilihan', 'versi_roster', 'entri_roster'], fn () => $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14']));
    }

    public function test_filling_an_entry_locks_in_the_same_order(): void
    {
        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida);

        $this->assertUrutanKunci(['tahun_ajaran', 'semester', 'penugasan_mengajar', 'versi_roster', 'entri_roster'], fn () => $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 1, $penugasan));
    }

    public function test_copying_locks_in_the_same_order(): void
    {
        $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)]]);

        $this->assertUrutanKunci(['tahun_ajaran', 'semester', 'penugasan_mengajar', 'versi_roster', 'entri_roster'], fn () => $this->service()->buatDraf($this->operator, $this->ganjil, salin: true));
    }

    public function test_the_semester_choices_are_the_active_one_and_later(): void
    {
        $this->tahunAjaran('2025/2026');
        $berikutnya = $this->tahunAjaran('2027/2028');

        $this->assertSame([
            $this->ganjil->id => 'Ganjil 2026/2027',
            $this->genap->id => 'Genap 2026/2027',
            $berikutnya->semester()->where('jenis', 'ganjil')->sole()->id => 'Ganjil 2027/2028',
            $berikutnya->semester()->where('jenis', 'genap')->sole()->id => 'Genap 2027/2028',
        ], $this->service()->opsiSemester());
    }

    /**
     * Terjadwal: belum mulai (tidak sebelum tanggalBerlakuTerawal, jadi
     * versi hari ini tetap terjadwal sampai jam pertama). Berlaku: versi
     * terbit terakhir sebelum itu. Sisanya sudah lewat.
     */
    public function test_each_version_has_a_status_by_date(): void
    {
        $lama = VersiRoster::factory()->terbit('2026-11-02')->create(['semester_id' => $this->ganjil->id]);
        $berlaku = VersiRoster::factory()->terbit('2026-11-30')->create(['semester_id' => $this->ganjil->id]);
        $hariIni = VersiRoster::factory()->terbit('2026-12-07')->create(['semester_id' => $this->ganjil->id]);
        $nanti = VersiRoster::factory()->terbit('2026-12-14')->create(['semester_id' => $this->ganjil->id]);
        $draf = VersiRoster::factory()->create(['semester_id' => $this->ganjil->id]);

        $this->assertSame([
            $lama->id => 'Sudah lewat',
            $berlaku->id => 'Berlaku',
            $hariIni->id => 'Terjadwal',
            $nanti->id => 'Terjadwal',
            $draf->id => 'Draf',
        ], $this->service()->statusVersi($this->ganjil));

        $this->travelTo(CarbonImmutable::parse('2026-12-07 07:10:00', 'Asia/Jakarta'));

        $this->assertSame([
            $lama->id => 'Sudah lewat',
            $berlaku->id => 'Sudah lewat',
            $hariIni->id => 'Berlaku',
            $nanti->id => 'Terjadwal',
            $draf->id => 'Draf',
        ], $this->service()->statusVersi($this->ganjil));
    }

    /**
     * Daftar versi untuk layar: versi semester itu saja, urut tanggal
     * berlaku dengan draf terakhir, masing-masing dengan jumlah jamnya.
     */
    public function test_the_versions_of_a_semester_are_listed_by_date_with_their_hours(): void
    {
        $penugasan = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 2);
        $nanti = $this->terbit($this->ganjil, '2026-12-14', [[Hari::Senin, 1, $penugasan]]);
        $berlaku = $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $penugasan], [Hari::Selasa, 1, $penugasan]]);
        $draf = VersiRoster::factory()->create(['semester_id' => $this->ganjil->id]);
        VersiRoster::factory()->terbit('2027-01-04')->create(['semester_id' => $this->genap->id]);

        $daftar = $this->service()->daftarVersi($this->ganjil)->get();

        $this->assertSame([[$berlaku->id, 2], [$nanti->id, 1], [$draf->id, 0]], $daftar->map(fn (VersiRoster $versi): array => [$versi->id, (int) $versi->getAttribute('entri_count')])->all());
    }

    /**
     * Pilihan versi untuk Lihat Jadwal: urut daftarVersi, label menyebut
     * keadaan dan tanggal mulai; bawaannya versi yang berlaku, lalu yang
     * terjadwal paling awal, lalu draf. Tanggal jadwal jam yang dipakai:
     * hari ini untuk versi yang berlaku, tanggal mulai untuk versi terbit
     * lain, tanggal terbit paling awal untuk draf.
     */
    public function test_pilihan_versi_dengan_keadaan_bawaan_dan_tanggal_acuannya(): void
    {
        $nanti = VersiRoster::factory()->terbit('2026-12-14')->create(['semester_id' => $this->ganjil->id]);
        $draf = VersiRoster::factory()->create(['semester_id' => $this->ganjil->id]);

        $this->assertSame([$nanti->id => 'Terjadwal · mulai 14 Des 2026', $draf->id => 'Draf'], $this->service()->opsiVersi($this->ganjil));
        $this->assertSame($nanti->id, $this->service()->versiBawaan($this->ganjil));

        $lama = VersiRoster::factory()->terbit('2026-11-02')->create(['semester_id' => $this->ganjil->id]);
        $berlaku = VersiRoster::factory()->terbit('2026-11-30')->create(['semester_id' => $this->ganjil->id]);

        $this->assertSame([
            $lama->id => 'Sudah lewat · mulai 2 Nov 2026',
            $berlaku->id => 'Berlaku · mulai 30 Nov 2026',
            $nanti->id => 'Terjadwal · mulai 14 Des 2026',
            $draf->id => 'Draf',
        ], $this->service()->opsiVersi($this->ganjil));
        $this->assertSame($berlaku->id, $this->service()->versiBawaan($this->ganjil));
        $this->assertSame(['2026-11-02', '2026-12-07', '2026-12-14', '2026-12-07'], [
            $this->service()->tanggalAcuanVersi($lama),
            $this->service()->tanggalAcuanVersi($berlaku),
            $this->service()->tanggalAcuanVersi($nanti),
            $this->service()->tanggalAcuanVersi($draf),
        ]);
        $this->assertNull($this->service()->versiBawaan($this->genap));
    }

    public function test_every_version_of_an_ended_semester_has_passed(): void
    {
        $lalu = $this->tahunAjaran('2025/2026')->semester()->where('jenis', 'genap')->sole();
        $versi = VersiRoster::factory()->terbit('2026-01-05')->create(['semester_id' => $lalu->id]);

        $this->assertSame([$versi->id => 'Sudah lewat'], $this->service()->statusVersi($lalu));
    }

    public function test_the_earliest_publish_date_is_inside_the_semester_and_follows_today(): void
    {
        $this->assertSame(['2026-12-07', '2027-01-01'], [$this->service()->tanggalTerbitTerawal($this->ganjil), $this->service()->tanggalTerbitTerawal($this->genap)]);

        $this->travelTo(CarbonImmutable::parse('2026-12-07 07:10:00', 'Asia/Jakarta'));

        $this->assertSame('2026-12-08', $this->service()->tanggalTerbitTerawal($this->ganjil));
    }

    public function test_a_draft_can_be_made_while_the_semester_is_open_and_has_none(): void
    {
        $lalu = $this->tahunAjaran('2025/2026')->semester()->where('jenis', 'genap')->sole();

        $this->assertSame([true, false, false], [$this->service()->bisaBuatDraf($this->ganjil), $this->service()->bisaSalin($this->ganjil), $this->service()->bisaBuatDraf($lalu)]);

        $this->terbit($this->ganjil, '2026-12-07', [[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)]]);
        $this->assertSame([true, true], [$this->service()->bisaBuatDraf($this->ganjil), $this->service()->bisaSalin($this->ganjil)]);

        $this->service()->buatDraf($this->operator, $this->ganjil, salin: true);
        $this->assertSame([false, true], [$this->service()->bisaBuatDraf($this->ganjil), $this->service()->bisaBuatDraf($this->genap)]);
    }

    public function test_the_publish_preview_shows_the_errors_and_warnings_of_a_date(): void
    {
        $draf = $this->drafBentrok($this->ganjil, [
            [Hari::Selasa, 2, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1)],
            [Hari::Selasa, 2, $this->penugasan($this->xb, $this->mtk, $this->hafida, jp: 2)],
        ]);

        $this->assertSame([
            'galat' => ['Selasa jam ke-2: Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.'],
            'peringatan' => ['X-B Matematika (Hafida): 1 jam di roster, JP 2.'],
        ], $this->service()->pratinjauTerbit($draf, '2026-12-14'));
        $this->assertSame(['galat' => [], 'peringatan' => []], $this->service()->pratinjauTerbit($draf, 'bukan tanggal'));
        $this->assertSame(['galat' => ['Draf ini belum berisi jam pelajaran.'], 'peringatan' => []], $this->service()->pratinjauTerbit($this->service()->buatDraf($this->operator, $this->genap), '2027-01-04'));
    }

    public function test_the_content_of_a_version_is_listed_per_day(): void
    {
        $andi = $this->siswa('Andi', $this->xb);
        $versi = $this->draf($this->ganjil, [
            [Hari::Selasa, 1, $this->penugasan($this->xa, $this->eng, $this->darto)],
            [Hari::Senin, 2, $this->kelompok('PJOK 1', $this->sari, anggota: [$andi])],
            [Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->darto)],
            [Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)],
        ]);

        $this->assertSame([
            'Senin' => ['Jam ke-1: X-A Matematika (Hafida); X-B Matematika (Darto)', 'Jam ke-2: kelompok PJOK 1 (–) · PJOK 1 (Sari)'],
            'Selasa' => ['Jam ke-1: X-A Bahasa Inggris (Darto)'],
        ], $this->service()->isiPerHari($versi));
    }

    private function assertTanggalBerlaku(Semester $semester, string $tanggal, string $jam, ?string $galat): void
    {
        $draf = $this->draf($semester, [[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 1, semester: $semester)]]);
        $this->travelTo(CarbonImmutable::parse("2026-12-07 {$jam}", 'Asia/Jakarta'));

        if ($galat !== null) {
            $this->assertValidasi('berlaku_mulai', [$galat], fn () => $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => $tanggal, 'konfirmasi' => true]));
            $this->assertSame(StatusVersiRoster::Draf, $draf->fresh()->status);

            return;
        }

        $versi = $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => $tanggal, 'konfirmasi' => true]);
        $this->assertSame($tanggal, $versi->berlaku_mulai?->toDateString());
    }

    /**
     * @param  list<string>  $galat
     */
    private function assertGalatTerbit(array $galat, VersiRoster $draf, string $tanggal): void
    {
        $this->assertValidasi('entri', $galat, fn () => $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => $tanggal, 'konfirmasi' => true]));
        $this->assertSame(StatusVersiRoster::Draf, $draf->fresh()->status);
    }

    /**
     * @param  list<string>  $pesan
     */
    private function assertValidasi(string $field, array $pesan, Closure $operasi): void
    {
        try {
            $operasi();
            $this->fail("No validation error on {$field}.");
        } catch (ValidationException $exception) {
            $this->assertSame($pesan, $exception->errors()[$field] ?? $exception->errors());
        }
    }

    private function assertPelanggaran(string $pesan, Closure $operasi): void
    {
        try {
            $operasi();
            $this->fail("Not refused: {$pesan}");
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    /**
     * Tabel dari setiap baca berkunci, sesuai urutan kunci pertamanya, dan
     * tidak pernah kunci identitas.
     *
     * @param  list<string>  $harapan
     */
    private function assertUrutanKunci(array $harapan, Closure $operasi): void
    {
        $tabel = [];
        DB::listen(function (QueryExecuted $query) use (&$tabel): void {
            if (preg_match('/(for update|lock in share mode)\s*$/i', $query->sql) === 1 && preg_match('/\bfrom `(\w+)`/', $query->sql, $cocok) === 1 && ! in_array($cocok[1], $tabel, true)) {
                $tabel[] = $cocok[1];
            }
        });

        $operasi();

        $this->assertNotContains('kunci_identitas', $tabel);
        $this->assertSame($harapan, $tabel);
    }

    /**
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function draf(Semester $semester, array $isi): VersiRoster
    {
        $draf = $this->service()->buatDraf($this->operator, $semester);

        foreach ($isi as [$hari, $jamKe, $sumber]) {
            $this->service()->aturEntri($this->operator, $draf, $hari, $jamKe, $sumber);
        }

        return $draf;
    }

    /**
     * Draf berisi bentrok, seperti salinan versi lama: entri ditulis langsung
     * karena aturEntri menolak isian yang menambah bentrok. Pemeriksaan
     * terbitkan tetap harus menolaknya.
     *
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function drafBentrok(Semester $semester, array $isi): VersiRoster
    {
        $draf = $this->service()->buatDraf($this->operator, $semester);

        foreach ($isi as [$hari, $jamKe, $sumber]) {
            EntriRoster::query()->create([
                'versi_roster_id' => $draf->id,
                'hari' => $hari,
                'jam_ke' => $jamKe,
                'penugasan_mengajar_id' => $sumber instanceof PenugasanMengajar ? $sumber->id : null,
                'kelompok_mapel_pilihan_id' => $sumber instanceof KelompokMapelPilihan ? $sumber->id : null,
            ]);
        }

        return $draf;
    }

    /**
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function terbit(Semester $semester, string $tanggal, array $isi, ?VersiRoster $salinDari = null): VersiRoster
    {
        if ($salinDari === null) {
            $draf = $this->draf($semester, $isi);
        } else {
            $draf = $this->service()->buatDraf($this->operator, $semester, salin: true);
            EntriRoster::query()->where('versi_roster_id', $draf->id)->delete();

            foreach ($isi as [$hari, $jamKe, $sumber]) {
                $this->service()->aturEntri($this->operator, $draf, $hari, $jamKe, $sumber);
            }
        }

        return $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => $tanggal, 'konfirmasi' => true]);
    }

    /**
     * @return list<array{int, int, int|null, int|null}>
     */
    private function isi(VersiRoster $versi): array
    {
        return EntriRoster::query()->where('versi_roster_id', $versi->id)->orderBy('hari')->orderBy('jam_ke')->get()
            ->map(fn (EntriRoster $entri): array => [$entri->hari->value, $entri->jam_ke, $entri->penugasan_mengajar_id, $entri->kelompok_mapel_pilihan_id])
            ->all();
    }

    private function penugasan(Rombel $rombel, MataPelajaran $mapel, Ptk $ptk, int $jp = 2, ?Semester $semester = null): PenugasanMengajar
    {
        $semester ??= $this->ganjil;

        return PenugasanMengajar::factory()->create([
            'semester_id' => $semester->id,
            'tahun_ajaran_id' => $semester->tahun_ajaran_id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => $jp,
        ]);
    }

    /**
     * @param  list<Siswa>  $anggota
     */
    private function kelompok(string $nama, Ptk $ptk, int $jp = 2, array $anggota = [], ?Semester $semester = null, ?MataPelajaran $mapel = null): KelompokMapelPilihan
    {
        $kelompok = KelompokMapelPilihan::factory()->create([
            'semester_id' => ($semester ?? $this->ganjil)->id,
            'tingkat' => Tingkat::X,
            'mata_pelajaran_id' => ($mapel ?? $this->pjok)->id,
            'nama' => $nama,
            'ptk_id' => $ptk->id,
            'jp' => $jp,
        ]);

        foreach ($anggota as $siswa) {
            app(KelompokMapelPilihanService::class)->tambahAnggota($this->operator, $kelompok, $siswa);
        }

        return $kelompok;
    }

    private function siswa(string $nama, Rombel $rombel): Siswa
    {
        $siswa = Siswa::factory()->for(User::factory()->state(['name' => $nama]))->create();
        app(PenempatanRombelService::class)->tempatkan($this->operator, $siswa, $rombel);

        return $siswa;
    }

    private function guru(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create();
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

    private function service(): RosterService
    {
        return app(RosterService::class);
    }
}
