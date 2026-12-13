<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\PemicuPoin;
use App\Domains\Kesiswaan\Enums\SumberPoin;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * PoinService: satu-satunya penulis catatan poin manual dan ringkasan poin.
 * Hari ini 26 November 2026; semester aktif 13 Juli sampai 31 Desember 2026.
 */
class PoinServiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
    }

    public function test_a_violation_is_saved_with_the_copies_taken_at_that_moment(): void
    {
        $this->pelaku = $this->akunGuruBk();

        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.B.1'), '2026-11-20', '  Ketahuan membawa rokok  ');

        $catatan = $catatan->fresh();
        $this->assertSame(JenisPoin::Pelanggaran, $catatan->jenis);
        $this->assertSame($this->siswa->id, $catatan->siswa_id);
        $this->assertSame($this->rombel->id, $catatan->rombel_id);
        $this->assertSame($this->tahunAjaran->id, $catatan->tahun_ajaran_id);
        $this->assertSame($this->semester->id, $catatan->semester_id);
        $this->assertSame($this->aturan('I.B.1')->id, $catatan->aturan_poin_id);
        $this->assertSame('2026-11-20', $catatan->tanggal->toDateString());
        $this->assertSame(20, $catatan->poin);
        $this->assertTrue($catatan->rahasia);
        $this->assertSame(SumberPoin::Manual, $catatan->sumber);
        $this->assertNull($catatan->pemicu);
        $this->assertSame('Ketahuan membawa rokok', $catatan->keterangan);
        $this->assertSame($this->pelaku->id, $catatan->dicatat_oleh);
        $this->assertNull($catatan->dibatalkan_pada);
    }

    public function test_a_recorder_who_may_not_see_secrets_cannot_record_a_secret_rule(): void
    {
        $pembina = $this->akunGuru();
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->pembina_kesiswaan_ptk_id = $pembina->ptk->id;
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);

        foreach (['I.B.1', 'I.C.1', 'I.E.1', 'I.F.1'] as $kode) {
            $this->assertDitolak('aturan_poin_id', fn () => $this->service()->catatPelanggaran($pembina, $this->siswa, $this->aturan($kode), '2026-11-20', null));
        }
        $this->assertDitolak('aturan_poin_id', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.B.1'), '2026-11-20', null));
        $this->assertSame(0, CatatanPoin::query()->count());
        $this->assertSame(10, $this->service()->catatPelanggaran($pembina, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null)->poin);
    }

    public function test_the_bk_teacher_and_the_principal_may_record_a_secret_rule(): void
    {
        $kepala = $this->akunGuru();
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = $kepala->ptk->id;
        $pengaturan->save();
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);

        $olehBk = $this->service()->catatPelanggaran($this->akunGuruBk(), $this->siswa, $this->aturan('I.B.1'), '2026-11-20', null);
        $olehKepala = $this->service()->catatPelanggaran($kepala, $this->siswa, $this->aturan('I.F.1'), '2026-11-21', null);

        $this->assertTrue($olehBk->rahasia);
        $this->assertTrue($olehKepala->rahasia);
        $this->assertSame(2, CatatanPoin::query()->count());
    }

    public function test_a_violation_of_a_non_secret_sub_chapter_is_not_secret(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-26', null);

        $catatan = $catatan->fresh();
        $this->assertSame(10, $catatan->poin);
        $this->assertFalse($catatan->rahasia);
        $this->assertNull($catatan->keterangan);
        $this->assertSame('2026-11-26', $catatan->tanggal->toDateString());
    }

    public function test_the_rombel_saved_is_the_one_the_student_is_in_at_that_moment(): void
    {
        $pindah = Rombel::factory()->for($this->tahunAjaran)->create();
        PenempatanRombel::query()->where('siswa_id', $this->siswa->id)->update(['rombel_id' => $pindah->id]);

        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);

        $this->assertSame($pindah->id, $catatan->fresh()->rombel_id);
    }

    public function test_the_points_and_secrecy_are_copies_that_do_not_follow_later_changes_of_the_rule(): void
    {
        $pertama = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->assertSame(10, $this->ringkasan()->total_pelanggaran);

        $this->aturan('I.A.1')->update(['poin' => 30]);
        $this->aturan('I.A.1')->kategori->update(['rahasia' => true]);

        $this->assertSame(10, $pertama->fresh()->poin);
        $this->assertFalse($pertama->fresh()->rahasia);
        $this->assertSame(10, $this->ringkasan()->total_pelanggaran, 'Ringkasan tidak berubah sampai ada penulisan berikutnya.');

        // Kategori I.A sudah dijadikan rahasia di atas, jadi pencatatnya BK.
        $this->service()->catatPelanggaran($this->akunGuruBk(), $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null);

        $this->assertSame(20, $this->ringkasan()->total_pelanggaran, 'Hitung ulang memakai poin salinan: 10 + 10, bukan 30 + 10.');
    }

    public function test_a_rule_with_an_attendance_trigger_is_refused_for_a_manual_violation(): void
    {
        foreach (['II.A.1' => PemicuPoin::Terlambat, 'II.B.1' => PemicuPoin::Alpa, 'II.B.4' => PemicuPoin::Bolos] as $kode => $pemicu) {
            $this->assertSame($pemicu, $this->aturan($kode)->pemicu_otomatis);
            $this->assertDitolak('aturan_poin_id', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan($kode), '2026-11-20', null));
        }
    }

    public function test_the_opening_balance_rule_is_refused_for_a_manual_violation(): void
    {
        $this->assertDitolak('aturan_poin_id', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan(AturanPoin::KODE_SALDO_AWAL), '2026-11-20', null));
    }

    public function test_a_deactivated_rule_is_refused(): void
    {
        $this->aturan('I.A.1')->update(['dinonaktifkan_pada' => now()]);
        $this->aturan('P.1')->update(['dinonaktifkan_pada' => now()]);

        $this->assertDitolak('aturan_poin_id', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null));
        $this->assertDitolak('aturan_poin_id', fn () => $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.1'), '2026-11-20', null));
    }

    public function test_an_achievement_rule_is_refused_for_a_violation_and_a_violation_rule_for_an_achievement(): void
    {
        $this->assertDitolak('aturan_poin_id', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('P.1'), '2026-11-20', null));
        $this->assertDitolak('aturan_poin_id', fn () => $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null));
    }

    public function test_an_achievement_is_saved_as_an_achievement(): void
    {
        $catatan = $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.5'), '2026-11-20', 'Juara lomba');

        $catatan = $catatan->fresh();
        $this->assertSame(JenisPoin::Prestasi, $catatan->jenis);
        $this->assertSame(10, $catatan->poin);
        $this->assertFalse($catatan->rahasia);
        $this->assertSame(SumberPoin::Manual, $catatan->sumber);
        $this->assertSame($this->rombel->id, $catatan->rombel_id);
        $this->assertSame(10, $this->ringkasan()->total_prestasi);
        $this->assertSame(0, $this->ringkasan()->total_pelanggaran);
    }

    public function test_a_future_date_is_refused(): void
    {
        $this->assertDitolak('tanggal', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-27', null));
    }

    public function test_a_date_outside_the_active_semester_is_refused(): void
    {
        $this->assertDitolak('tanggal', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-07-12', null));
    }

    public function test_the_first_day_of_the_semester_and_today_are_allowed_and_a_date_object_is_accepted(): void
    {
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-07-13', null);
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-26', null);
        $objek = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), CarbonImmutable::parse('2026-11-25 23:30:00'), null);

        $this->assertSame('2026-11-25', $objek->fresh()->tanggal->toDateString());
        $this->assertSame(3, CatatanPoin::query()->count());
    }

    public function test_an_invalid_date_is_refused(): void
    {
        $this->assertDitolak('tanggal', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), 'kemarin', null));
        $this->assertDitolak('tanggal', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-02-30', null));
        $this->assertDitolak('tanggal', fn () => $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), null, null));
    }

    public function test_a_student_without_a_rombel_in_the_active_year_is_refused(): void
    {
        $tanpaRombel = Siswa::factory()->create();

        $this->assertDitolak('siswa_id', fn () => $this->service()->catatPelanggaran($this->pelaku, $tanpaRombel, $this->aturan('I.A.1'), '2026-11-20', null));
        $this->assertDitolak('siswa_id', fn () => $this->service()->catatSaldoAwal($this->pelaku, $tanpaRombel, 10, 'Dari aplikasi lama'));
    }

    public function test_a_student_whose_only_rombel_is_in_another_year_is_refused(): void
    {
        $lain = $this->tahunAjaranLain();
        $siswa = Siswa::factory()->create();
        PenempatanRombel::factory()->for($siswa)->for(Rombel::factory()->for($lain)->create())->create();

        $this->assertDitolak('siswa_id', fn () => $this->service()->catatPelanggaran($this->pelaku, $siswa, $this->aturan('I.A.1'), '2026-11-20', null));
    }

    public function test_the_total_counts_only_the_active_school_year_and_keeps_violations_and_achievements_apart(): void
    {
        // Fixture: catatan tahun ajaran lain dibuat langsung lewat model.
        $lain = $this->tahunAjaranLain();
        CatatanPoin::query()->create([
            'jenis' => JenisPoin::Pelanggaran, 'siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $lain->id,
            'semester_id' => Semester::query()->where('tahun_ajaran_id', $lain->id)->value('id'),
            'rombel_id' => Rombel::query()->where('tahun_ajaran_id', $lain->id)->value('id'),
            'aturan_poin_id' => $this->aturan('I.A.3')->id, 'tanggal' => '2025-09-01', 'poin' => 100,
            'rahasia' => false, 'sumber' => SumberPoin::Manual,
        ]);

        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null);
        $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.5'), '2026-11-22', null);

        $ringkasan = $this->ringkasan();
        $this->assertSame(20, $ringkasan->total_pelanggaran);
        $this->assertSame(10, $ringkasan->total_prestasi);
        $this->assertNull($ringkasan->tahap);
        $this->assertSame(1, RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->count());
        $this->assertSame(0, RingkasanPoin::query()->where('tahun_ajaran_id', $lain->id)->count());
    }

    public function test_the_stage_follows_the_violation_total_and_falls_back_when_a_record_is_cancelled(): void
    {
        $this->pelaku = $this->akunGuruBk();

        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.2'), '2026-11-21', null);
        $this->assertNull($this->ringkasan()->tahap);

        $kecil = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.4'), '2026-11-22', null);
        $this->assertSame(25, $this->ringkasan()->total_pelanggaran);
        $this->assertSame(TahapPoin::Tahap25, $this->ringkasan()->tahap);

        $this->service()->batal($this->pelaku, $kecil, 'Salah orang');
        $this->assertSame(20, $this->ringkasan()->total_pelanggaran);
        $this->assertNull($this->ringkasan()->tahap);
    }

    public function test_cancelling_requires_a_reason(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);

        $this->assertDitolak('alasan', fn () => $this->service()->batal($this->pelaku, $catatan, null));
        $this->assertDitolak('alasan', fn () => $this->service()->batal($this->pelaku, $catatan, '   '));

        $this->assertNull($catatan->fresh()->dibatalkan_pada);
        $this->assertSame(10, $this->ringkasan()->total_pelanggaran);
    }

    public function test_cancelling_records_who_when_and_why_lowers_the_total_and_is_logged_with_the_reason(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'Rahasia ruang kelas');
        $pembatal = $this->akunGuruBk();

        $hasil = $this->service()->batal($pembatal, $catatan, '  Salah orang  ');

        $segar = $catatan->fresh();
        $this->assertTrue($hasil->is($catatan));
        $this->assertTrue($segar->dibatalkan());
        $this->assertSame('2026-11-26 09:00:00', $segar->dibatalkan_pada->format('Y-m-d H:i:s'));
        $this->assertSame($pembatal->id, $segar->dibatalkan_oleh);
        $this->assertSame('Salah orang', $segar->alasan_batal);
        $this->assertSame(0, $this->ringkasan()->total_pelanggaran);

        $log = Activity::query()->where('event', 'catatan_dibatalkan')->sole();
        $this->assertSame('kesiswaan', $log->log_name);
        $this->assertTrue($log->causer->is($pembatal));
        $this->assertTrue($log->subject->is($this->siswa));
        $this->assertSame('Salah orang', $log->properties['alasan_batal']);
        $this->assertSame('I.A.1', $log->properties['kode']);
        $this->assertSame($catatan->id, $log->properties['catatan_poin_id']);
    }

    public function test_cancelling_a_secret_record_is_logged_without_code_description_or_reason(): void
    {
        $this->pelaku = $this->akunGuruBk();
        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.B.1'), '2026-11-20', 'Keterangan rahasia BK');

        $this->service()->batal($this->pelaku, $catatan, 'Alasan rahasia BK');

        $log = Activity::query()->where('causer_id', $this->pelaku->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame('catatan_rahasia_dibatalkan', $log->event);
        $this->assertSame('Catatan poin rahasia dibatalkan', $log->description);
        $this->assertSame(['rahasia' => true], $log->properties->all());
        $this->assertTrue($log->causer->is($this->pelaku));
        $this->assertTrue($log->subject->is($this->siswa));
        $this->assertNotNull($log->created_at);
        $this->assertSame(0, Activity::query()->where('event', 'catatan_dibatalkan')->count());
        $this->assertSame(0, $this->ringkasan()->total_pelanggaran);
        $this->assertTrue($catatan->fresh()->dibatalkan());
        $this->assertSame('Alasan rahasia BK', $catatan->fresh()->alasan_batal);
    }

    public function test_an_automatic_record_cannot_be_cancelled(): void
    {
        // Fixture: catatan otomatis dibuat langsung lewat model.
        $otomatis = CatatanPoin::query()->create([
            'jenis' => JenisPoin::Pelanggaran, 'siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $this->tahunAjaran->id,
            'semester_id' => $this->semester->id, 'rombel_id' => $this->rombel->id, 'aturan_poin_id' => $this->aturan('II.B.1')->id,
            'tanggal' => '2026-11-20', 'poin' => 15, 'rahasia' => false, 'sumber' => SumberPoin::Otomatis, 'pemicu' => PemicuPoin::Alpa,
        ]);

        try {
            $this->service()->batal($this->pelaku, $otomatis, 'Salah');
            $this->fail('Catatan otomatis seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame('Catatan otomatis tidak bisa dibatalkan di sini. Poin otomatis mengikuti koreksi presensi.', $e->errors()['alasan'][0]);
        }

        $this->assertNull($otomatis->fresh()->dibatalkan_pada);
    }

    public function test_a_record_cannot_be_cancelled_twice(): void
    {
        $this->pelaku = $this->akunGuruBk();
        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', null);
        $this->service()->batal($this->pelaku, $catatan, 'Salah orang');

        $this->assertDitolak('alasan', fn () => $this->service()->batal($this->pelaku, $catatan, 'Sekali lagi'));

        $this->assertSame('Salah orang', $catatan->fresh()->alasan_batal);
        $this->assertSame(1, Activity::query()->where('event', 'catatan_dibatalkan')->count());
    }

    public function test_an_opening_balance_counts_toward_the_total_and_the_stage(): void
    {
        $catatan = $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 30, '  Dari aplikasi lama  ');

        $catatan = $catatan->fresh();
        $this->assertSame(JenisPoin::Pelanggaran, $catatan->jenis);
        $this->assertSame($this->aturan(AturanPoin::KODE_SALDO_AWAL)->id, $catatan->aturan_poin_id);
        $this->assertSame(30, $catatan->poin);
        $this->assertFalse($catatan->rahasia);
        $this->assertSame(SumberPoin::Manual, $catatan->sumber);
        $this->assertSame('2026-11-26', $catatan->tanggal->toDateString());
        $this->assertSame('Dari aplikasi lama', $catatan->keterangan);
        $this->assertSame($this->rombel->id, $catatan->rombel_id);
        $this->assertSame($this->pelaku->id, $catatan->dicatat_oleh);
        $this->assertSame(30, $this->ringkasan()->total_pelanggaran);
        $this->assertSame(TahapPoin::Tahap25, $this->ringkasan()->tahap);
    }

    public function test_an_opening_balance_requires_a_note(): void
    {
        $this->assertDitolak('keterangan', fn () => $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 30, ''));
        $this->assertDitolak('keterangan', fn () => $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 30, '   '));
        $this->assertDitolak('keterangan', fn () => $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 30, null));
    }

    public function test_an_opening_balance_must_be_a_whole_number_from_1_to_100(): void
    {
        foreach ([0, 101, -5, '12,5', 'abc', null, 10.5] as $poin) {
            $this->assertDitolak('poin', fn () => $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, $poin, 'Dari aplikasi lama'));
        }

        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 100, 'Dari aplikasi lama');
        $this->assertSame(100, $this->ringkasan()->total_pelanggaran);
        $this->assertSame(TahapPoin::Tahap100, $this->ringkasan()->tahap);
    }

    public function test_only_one_active_opening_balance_per_student_and_year_and_a_cancelled_one_can_be_recorded_again(): void
    {
        $pertama = $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 30, 'Dari aplikasi lama');

        $this->assertDitolak('poin', fn () => $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 10, 'Dobel'));

        $this->service()->batal(User::factory()->operator()->create(), $pertama, 'Salah angka');
        $kedua = $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 35, 'Angka yang benar');

        $this->assertSame(35, $kedua->fresh()->poin);
        $this->assertSame(35, $this->ringkasan()->total_pelanggaran);
        $this->assertSame(2, CatatanPoin::query()->count());
    }

    public function test_another_student_can_have_an_opening_balance(): void
    {
        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 30, 'Dari aplikasi lama');
        $lain = $this->siswaBaru();

        $this->service()->catatSaldoAwal($this->pelaku, $lain, 20, 'Dari aplikasi lama');

        $this->assertSame(20, RingkasanPoin::query()->where('siswa_id', $lain->id)->sole()->total_pelanggaran);
        $this->assertSame(30, $this->ringkasan()->total_pelanggaran);
    }

    public function test_logging_a_violation_records_the_actor_the_student_and_the_rule_code(): void
    {
        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'Keributan');

        $log = Activity::query()->where('event', 'pelanggaran_dicatat')->sole();
        $this->assertSame('kesiswaan', $log->log_name);
        $this->assertSame('Pelanggaran poin dicatat', $log->description);
        $this->assertTrue($log->causer->is($this->pelaku));
        $this->assertTrue($log->subject->is($this->siswa));
        $this->assertSame([
            'catatan_poin_id' => $catatan->id,
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'poin' => 10,
            'rahasia' => false,
            'kode' => 'I.A.1',
        ], $log->properties->all());
    }

    public function test_logging_a_secret_record_has_neither_the_code_nor_the_description_nor_the_notes(): void
    {
        $this->pelaku = $this->akunGuruBk();
        $catatan = $this->service()->catatPelanggaran($this->pelaku, $this->siswa, $this->aturan('I.B.1'), '2026-11-20', 'Keterangan rahasia BK');
        $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.1'), '2026-11-21', 'Hafal surah');

        $log = Activity::query()->where('causer_id', $this->pelaku->id)->orderBy('id')->firstOrFail();
        $this->assertSame('catatan_rahasia_dicatat', $log->event);
        $this->assertSame('Catatan poin rahasia dicatat', $log->description);
        $this->assertSame(['rahasia' => true], $log->properties->all());
        $this->assertTrue($log->causer->is($this->pelaku));
        $this->assertTrue($log->subject->is($this->siswa));
        $this->assertNotNull($log->created_at);
        $this->assertSame(0, Activity::query()->where('event', 'pelanggaran_dicatat')->count());
        $this->assertTrue($catatan->rahasia);
        $semuaLog = json_encode(Activity::query()->where('causer_id', $this->pelaku->id)->orderBy('id')->limit(1)->get()->map(fn (Activity $baris): array => [$baris->description, $baris->properties->all()])->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('I.B.1', $semuaLog);
        $this->assertStringNotContainsString('rokok', $semuaLog);
        $this->assertStringNotContainsString('Keterangan rahasia BK', $semuaLog);
    }

    public function test_achievement_and_opening_balance_are_logged_too(): void
    {
        $this->service()->catatPrestasi($this->pelaku, $this->siswa, $this->aturan('P.1'), '2026-11-21', null);
        $this->service()->catatSaldoAwal($this->pelaku, $this->siswa, 12, 'Dari aplikasi lama');

        $this->assertSame(1, Activity::query()->where('event', 'prestasi_dicatat')->count());
        $saldo = Activity::query()->where('event', 'saldo_awal_dicatat')->sole();
        $this->assertSame(12, $saldo->properties['poin']);
        $this->assertSame('Saldo awal poin dicatat', $saldo->description);
    }

    private function ringkasan(): RingkasanPoin
    {
        return RingkasanPoin::query()->where('siswa_id', $this->siswa->id)->where('tahun_ajaran_id', $this->tahunAjaran->id)->sole();
    }

    /**
     * Tahun ajaran 2025/2026 yang tidak aktif, lengkap dengan semester dan
     * rombelnya.
     */
    private function tahunAjaranLain(): TahunAjaran
    {
        $lain = TahunAjaran::factory()->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        Semester::factory()->for($lain)->create();
        Rombel::factory()->for($lain)->create();

        return $lain;
    }

    /**
     * Pemanggilan ditolak dengan ValidationException pada kolom $kolom, dan
     * tidak ada catatan baru (selain $sudahAda yang sudah ditulis sebelumnya).
     */
    private function assertDitolak(string $kolom, callable $panggil): void
    {
        $sebelum = CatatanPoin::query()->count();

        try {
            $panggil();
            $this->fail("Seharusnya ditolak pada {$kolom}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($kolom, $e->errors());
        }

        $this->assertSame($sebelum, CatatanPoin::query()->count());
    }
}
