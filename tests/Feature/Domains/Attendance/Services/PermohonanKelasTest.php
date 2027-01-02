<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PenutupanPresensiService;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\IsiJurnal;
use Carbon\CarbonImmutable;
use Database\Seeders\AturanPoinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\Feature\Domains\Attendance\TapKios;
use Tests\TestCase;
use Throwable;

/**
 * Permohonan izin dan sakit terhadap kehadiran kelas dan poin otomatis.
 * Jadwal contoh JadwalMengajarContoh: Senin 7 Desember 2026, jam sekolah
 * 07.10; Andi, Budi, dan Citra di X-A, jam ke-1 diajar Hafida dan Darto.
 */
class PermohonanKelasTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;
    use TapKios;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $this->seed(AturanPoinSeeder::class);

        foreach (['mulai_berlaku', 'jurnal_mulai_berlaku', 'poin_mulai_berlaku'] as $kolom) {
            $pengaturan = app(PengaturanPresensi::class);
            $pengaturan->{$kolom} = '2026-12-07';
            $pengaturan->save();
        }

        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
    }

    public function test_guru_menandai_tidak_hadir_lalu_izin_dicatat_siang_tidak_menghasilkan_poin_alpa_maupun_bolos(): void
    {
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);

        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));
        app(PermohonanPresensiService::class)->catat($this->sari->user, [
            'siswa_id' => $this->andi->id, 'jenis' => 'izin', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'alasan' => 'Acara keluarga',
        ]);

        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['izin'], $this->statusKelas($this->andi));
        $this->assertSame([], $this->poinAktif($this->andi));
    }

    public function test_tidak_hadir_dari_guru_menjadi_alpa_tanpa_poin_bila_izin_dibatalkan_sesudah_penutupan(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        // Guru tidak melihat Andi dan mengganti bawaan "Izin" menjadi tidak hadir.
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->assertSame(['izin'], $this->statusKelas($this->andi));

        $this->pukul('2026-12-08 09:00:00');
        app(PermohonanPresensiService::class)->batalkan($this->operator, $permohonan);

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertSame(['terlambat'], $this->poinAktif($this->andi));

        $rekap = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();
        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Lupa tap']);

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertSame([], $this->poinAktif($this->andi));
    }

    public function test_tidak_hadir_dari_guru_menjadi_alpa_tanpa_poin_bila_izin_dibatalkan_sebelum_penutupan(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        $this->pukul('2026-12-07 09:00:00');

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertSame(['terlambat'], $this->poinAktif($this->andi));
    }

    public function test_tidak_hadir_sebelum_izin_dicatat_menjadi_alpa_saat_siswa_tap_sesudah_pembatalan(): void
    {
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        $permohonan = $this->catat($this->andi);
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);
        $this->assertSame(['tidak_hadir'], $this->statusKelas($this->andi));

        $this->tapKios($this->andi, '2026-12-07 07:20:00');

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertSame(['terlambat'], $this->poinAktif($this->andi));
    }

    public function test_menyimpan_ulang_jurnal_tidak_mengubah_alpa_sesudah_pembatalan_menjadi_bolos(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        // Form guru menampilkan alpa sebagai tidak hadir dan mengirimnya kembali apa adanya.
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertSame(['terlambat'], $this->poinAktif($this->andi));
    }

    public function test_status_gerbang_belum_ada_dibiarkan_sampai_siswa_tap(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $this->pukul('2026-12-07 07:30:00');

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        $this->assertSame(['izin'], $this->statusKelas($this->andi));

        $this->tapKios($this->andi, '2026-12-07 07:50:00');

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $this->assertNotContains('bolos', $this->poinAktif($this->andi));
    }

    public function test_blok_yang_berakhir_sebelum_jam_tap_menjadi_alpa(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $this->pukul('2026-12-07 07:30:00');
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        // Jam ke-1 sampai ke-2 berakhir 08.30.
        $this->tapKios($this->andi, '2026-12-07 08:30:00');

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertSame(['terlambat'], $this->poinAktif($this->andi));
    }

    public function test_tap_yang_ditolak_membuat_kelas_hadir_saat_dibatalkan(): void
    {
        $permohonan = $this->catat($this->andi, 'sakit');
        $this->isi($this->hafida);
        $this->assertSame(['sakit'], $this->statusKelas($this->andi));
        $this->tapKios($this->andi, '2026-12-07 07:20:00');

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $log = Activity::query()->where('event', 'kehadiran_kelas_dibetulkan_izin')->sole();
        $this->assertSame(
            [$this->sari->user_id, ['status' => 'sakit'], ['status' => 'hadir']],
            [$log->causer_id, $log->attribute_changes['old'], $log->attribute_changes['attributes']],
        );
        $this->assertStringNotContainsString('Acara keluarga', (string) $log->properties);
    }

    public function test_gerbang_sudah_ditutup_tanpa_tap_kelas_menjadi_alpa(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $this->tutupGerbang('2026-12-07 18:00:00');

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertSame(['alpa'], $this->poinAktif($this->andi));
    }

    public function test_baris_yang_diubah_atau_dipilih_guru_tidak_disentuh(): void
    {
        // Budi: guru memilih "Izin" sendiri sebelum wali kelas mencatatnya.
        // Andi: sesudah izin tercatat, guru mengubahnya menjadi hadir.
        $this->isi($this->hafida, [$this->budi->id => 'izin']);
        $andi = $this->catat($this->andi);
        $this->isi($this->hafida, [$this->andi->id => 'hadir']);
        $budi = $this->catat($this->budi);
        $this->tutupGerbang('2026-12-07 18:00:00');

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $andi);
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $budi);

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $this->assertSame(['izin'], $this->statusKelas($this->budi));
    }

    public function test_izin_pilihan_guru_yang_disimpan_ulang_sesudah_permohonan_ikut_dibetulkan(): void
    {
        $this->isi($this->hafida, [$this->budi->id => 'izin']);
        $budi = $this->catat($this->budi);
        // Disimpan ulang tanpa diubah: penanda barisnya kini izin, sama dengan gerbang.
        $this->isi($this->hafida);
        $this->tutupGerbang('2026-12-07 18:00:00');

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $budi);

        $this->assertSame(['alpa'], $this->statusKelas($this->budi));
    }

    public function test_penutupan_jurnal_membetulkan_yang_gerbangnya_masih_kosong(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $this->pukul('2026-12-07 09:00:00');
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        // Penutupan gerbang hari itu tidak jalan; jurnal ditutup lebih dulu.
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertNotContains('bolos', $this->poinAktif($this->andi));
    }

    public function test_koreksi_gerbang_sesudahnya_tetap_tidak_menghasilkan_bolos(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');
        app(PermohonanPresensiService::class)->batalkan($this->operator, $permohonan);
        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $rekap = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();

        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Lupa tap']);

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $this->assertSame([], $this->poinAktif($this->andi));
    }

    public function test_sesudah_semester_berakhir_kelas_tidak_diubah_lagi(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);
        $rekap = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();

        $this->pukul('2027-01-04 09:00:00');
        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'alpa', 'alasan' => 'Salah catat']);

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
    }

    public function test_galat_pembetulan_kelas_tidak_menggagalkan_tap_dan_masuk_log_tanpa_alasan_izin(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);
        $this->partialMock(PenutupanJurnalService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('betulkanPembatalanIzin')->once()->andThrow(new RuntimeException('Basis data sibuk.'));
        });
        $log = [];
        Event::listen(MessageLogged::class, function (MessageLogged $pesan) use (&$log): void {
            $konteks = array_map(fn (mixed $nilai): string => $nilai instanceof Throwable ? $nilai->getMessage() : (string) json_encode($nilai), $pesan->context);
            $log[] = $pesan->message.' '.implode(' ', $konteks);
        });

        $this->assertTrue($this->tapKios($this->andi, '2026-12-07 07:10:00')->diterima);

        $this->assertSame(1, PresensiHarian::query()->where('siswa_id', $this->andi->id)->count());
        $semua = implode("\n", $log);
        $this->assertStringContainsString('Kehadiran kelas sesudah izin dibatalkan gagal dibetulkan.', $semua);
        $this->assertStringNotContainsString('Acara keluarga', $semua);
    }

    public function test_isian_dari_halaman_yang_dibuka_sebelum_izin_dibatalkan_ditolak(): void
    {
        $permohonan = $this->catat($this->andi);
        $halaman = $this->halamanJurnal()
            ->set('materi', 'Persamaan kuadrat')
            ->set('kehadiran.'.$this->andi->id, 'tidak_hadir')
            ->upload('foto', [$this->fotoContoh()]);
        $this->tapKios($this->andi, '2026-12-07 07:10:00');
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        $halaman->call('simpan')->assertHasErrors(['kehadiran' => 'Izin atau sakit Andi dibatalkan sejak halaman ini dibuka. Muat ulang halaman, lalu simpan lagi.']);
        $this->assertSame(0, PertemuanKelas::query()->count());

        $this->halamanJurnal()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()])->call('simpan')->assertHasNoErrors();
        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
    }

    public function test_halaman_lama_tidak_menimpa_kehadiran_yang_dibetulkan_pembatalan(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $this->tapKios($this->andi, '2026-12-07 07:10:00');
        $halaman = $this->halamanJurnal();
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);
        $this->assertSame(['hadir'], $this->statusKelas($this->andi));

        $halaman->call('simpan')->assertHasErrors('kehadiran');

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
    }

    /**
     * Skrip halaman hanya memulihkan draf yang data-versi-nya sama.
     */
    public function test_draf_di_hp_dari_sebelum_pembatalan_tidak_dipulihkan(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->assertStringContainsString('data-versi=""', $this->halamanJurnal()->html());

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        $this->assertStringContainsString('data-versi="|batal:'.$this->andi->id.'"', $this->halamanJurnal()->html());
    }

    public function test_mode_tukar_juga_menolak_halaman_lama_sesudah_izin_dibatalkan(): void
    {
        WaliKelas::factory()->create(['rombel_id' => $this->xb->id, 'ptk_id' => $this->darto->id]);
        $this->pukul('2026-12-07 10:50:00');
        $permohonan = app(PermohonanPresensiService::class)->catat($this->darto->user, [
            'siswa_id' => $this->eka->id, 'jenis' => 'sakit', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'alasan' => 'Demam',
        ]);
        $halaman = $this->halamanJurnal([
            'tukar' => 'r'.$this->xb->id.'-m'.$this->mtk->id, 'dari' => 6, 'sampai' => 6,
            'asli' => '2026-12-07|'.$this->blokContoh($this->hafida, 3)->kunci(),
        ])->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()]);
        app(PermohonanPresensiService::class)->batalkan($this->darto->user, $permohonan);

        $halaman->call('simpan')->assertHasErrors(['kehadiran' => 'Izin atau sakit Eka dibatalkan sejak halaman ini dibuka. Muat ulang halaman, lalu simpan lagi.']);

        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_skorsing_dibatalkan_lalu_izin_dibatalkan_tidak_menghasilkan_bolos(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $skorsing = $this->skors($this->andi);
        app(SkorsingService::class)->batal($this->sari->user, $skorsing, 'Salah catat');

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $this->assertNotContains('bolos', $this->poinAktif($this->andi));
    }

    public function test_izin_dibatalkan_saat_skorsing_lalu_skorsing_dibatalkan_tidak_menghasilkan_bolos(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $skorsing = $this->skors($this->andi);

        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);
        app(SkorsingService::class)->batal($this->sari->user, $skorsing, 'Salah catat');
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $this->assertNotContains('bolos', $this->poinAktif($this->andi));
    }

    public function test_izin_dibatalkan_lalu_skorsing_dicatat_dan_dibatalkan_tidak_menghasilkan_bolos(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);

        app(SkorsingService::class)->batal($this->sari->user, $this->skors($this->andi), 'Salah catat');
        $this->tapKios($this->andi, '2026-12-07 07:20:00');
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $this->assertNotContains('bolos', $this->poinAktif($this->andi));
    }

    public function test_skorsing_dibatalkan_sesudah_hari_ditutup_lalu_koreksi_tidak_menghasilkan_bolos(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $skorsing = $this->skors($this->andi);
        app(PermohonanPresensiService::class)->batalkan($this->sari->user, $permohonan);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->pukul('2026-12-08 09:00:00');
        app(SkorsingService::class)->batal($this->sari->user, $skorsing, 'Salah catat');
        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $rekap = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();

        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Lupa tap']);

        $this->assertSame(['hadir'], $this->statusKelas($this->andi));
        $this->assertNotContains('bolos', $this->poinAktif($this->andi));
    }

    public function test_izin_dibatalkan_sesudah_skorsing_dibatalkan_pada_hari_tertutup_tetap_mengikuti_aturan_izin(): void
    {
        $permohonan = $this->catat($this->andi);
        $this->isi($this->hafida);
        $skorsing = $this->skors($this->andi);
        $this->tutupGerbang('2026-12-07 18:00:00');
        $this->tutupJurnal('2026-12-08 00:10:00');
        $this->pukul('2026-12-08 09:00:00');
        app(SkorsingService::class)->batal($this->sari->user, $skorsing, 'Salah catat');
        $this->assertSame(['izin'], $this->statusKelas($this->andi));
        app(PermohonanPresensiService::class)->batalkan($this->operator, $permohonan);
        $rekap = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();

        // Masuk sesudah blok jam ke-1 sampai ke-2 berakhir: pada pembatalan izin blok itu tetap Alpa.
        app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'hadir', 'jam_masuk' => '08:45', 'alasan' => 'Lupa tap']);

        $this->assertSame(['alpa'], $this->statusKelas($this->andi));
        $this->assertNotContains('bolos', $this->poinAktif($this->andi));
    }

    /**
     * Skorsing hari ini, dicatat Sari sebagai guru BK.
     */
    private function skors(Siswa $siswa): SkorsingSiswa
    {
        MataPelajaran::query()->where('kode', 'BK')->update(['layanan' => LayananMapel::Bk->value]);

        return app(SkorsingService::class)->catat($this->sari->user, [
            'siswa_id' => $siswa->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07',
        ]);
    }

    /**
     * Halaman Isi jurnal yang dibuka Hafida, bawaannya blok jam ke-1 hari
     * ini.
     *
     * @param  array<string, mixed>|null  $parameter
     */
    private function halamanJurnal(?array $parameter = null): Testable
    {
        Filament::setCurrentPanel('guru');
        $this->actingAs($this->hafida->user);

        return Livewire::withQueryParams($parameter ?? ['blok' => $this->blokPada($this->hafida, 1, '2026-12-07')->kunci()])->test(IsiJurnal::class);
    }

    private function catat(Siswa $siswa, string $jenis = 'izin'): PermohonanPresensi
    {
        return app(PermohonanPresensiService::class)->catat($this->sari->user, [
            'siswa_id' => $siswa->id, 'jenis' => $jenis, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-07', 'alasan' => 'Acara keluarga',
        ]);
    }

    private function pukul(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
    }

    /**
     * @param  array<int, string>  $kehadiran
     */
    private function isi(Ptk $guru, array $kehadiran = [], string $tanggal = '2026-12-07', int $jamKe = 1): PertemuanKelas
    {
        $blok = $this->blokPada($guru, $jamKe, $tanggal);

        return app(JurnalMengajarService::class)->isi($guru->user, [
            'tanggal' => $tanggal,
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => $kehadiran,
        ], $this->fotoContoh());
    }

    private function blokPada(Ptk $guru, int $jamKe, string $tanggal): BlokPertemuan
    {
        foreach (app(PertemuanGuru::class)->pada($guru, $tanggal)->blok as $blok) {
            if ($blok->jamMulaiKe === $jamKe) {
                return $blok;
            }
        }

        $this->fail("Tidak ada blok jam ke-{$jamKe} pada {$tanggal}.");
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }

    private function tutupGerbang(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
        app(PenutupanPresensiService::class)->jalankan();
    }

    private function tutupJurnal(string $waktu): void
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));
        app(PenutupanJurnalService::class)->jalankan();
    }

    /**
     * Status kehadiran kelas siswa, urut baris.
     *
     * @return list<string>
     */
    private function statusKelas(Siswa $siswa): array
    {
        return KehadiranKelas::query()->where('siswa_id', $siswa->id)->orderBy('id')->get()
            ->map(fn (KehadiranKelas $baris): string => $baris->status->value)->all();
    }

    /**
     * Pemicu catatan poin aktif siswa itu.
     *
     * @return list<string>
     */
    private function poinAktif(Siswa $siswa): array
    {
        return CatatanPoin::query()->where('siswa_id', $siswa->id)->whereNull('dibatalkan_pada')->orderBy('id')->get()
            ->map(fn (CatatanPoin $catatan): string => (string) $catatan->pemicu?->value)->all();
    }
}
