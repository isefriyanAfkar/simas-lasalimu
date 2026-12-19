<?php

namespace Tests\Feature\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PengaturanSekolahServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    public function test_super_admin_saves_settings(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->service()->simpan($superAdmin, $this->validData());

        $settings = $this->freshSettings();
        $this->assertSame('SMA Negeri 1 Lasalimu', $settings->nama_sekolah);
        $this->assertSame('40201234', $settings->npsn);
        $this->assertSame(Jenjang::Sma, $settings->jenjang);
        $this->assertSame('Jl. Pendidikan No. 1', $settings->alamat);
        $this->assertSame('0402123456', $settings->telepon);
        $this->assertSame('tu@sman1lasalimu.sch.id', $settings->email);
    }

    public function test_logs_only_changed_fields_with_old_and_new_values(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, $this->validData());

        $this->service()->simpan($superAdmin, [...$this->validData(), 'nama_sekolah' => 'SMA Negeri 2 Lasalimu', 'jenjang' => 'SMK']);

        $activity = Activity::query()->where('event', 'pengaturan_sekolah_diubah')->latest('id')->firstOrFail();
        $this->assertSame('pengaturan', $activity->log_name);
        $this->assertTrue($activity->causer->is($superAdmin));
        $this->assertSameKeysAndValues(['nama_sekolah' => 'SMA Negeri 2 Lasalimu', 'jenjang' => 'SMK'], $activity->attribute_changes['attributes']);
        $this->assertSameKeysAndValues(['nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'jenjang' => 'SMA'], $activity->attribute_changes['old']);
    }

    public function test_first_save_logs_previous_null_values(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->service()->simpan($superAdmin, ['nama_sekolah' => 'SMA Negeri 1 Lasalimu']);

        $activity = Activity::query()->where('event', 'pengaturan_sekolah_diubah')->sole();
        $this->assertSame(['nama_sekolah' => 'SMA Negeri 1 Lasalimu'], $activity->attribute_changes['attributes']);
        $this->assertSame(['nama_sekolah' => null], $activity->attribute_changes['old']);
    }

    public function test_saving_without_changes_writes_no_log(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, $this->validData());

        $this->service()->simpan($superAdmin, $this->validData());

        $this->assertSame(1, Activity::query()->where('event', 'pengaturan_sekolah_diubah')->count());
    }

    public function test_rejects_operator_without_saving_or_logging(): void
    {
        $operator = User::factory()->operator()->create();

        try {
            $this->service()->simpan($operator, $this->validData());
            $this->fail('Operator was allowed to save the school settings.');
        } catch (AuthorizationException) {
        }

        $this->assertNull($this->freshSettings()->nama_sekolah);
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_rejects_empty_school_name(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertValidationError('nama_sekolah', fn () => $this->service()->simpan($superAdmin, [...$this->validData(), 'nama_sekolah' => '']));

        $this->assertNull($this->freshSettings()->nama_sekolah);
    }

    #[DataProvider('invalidNpsn')]
    public function test_rejects_npsn_that_is_not_exactly_eight_digits(string $npsn): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertValidationError('npsn', fn () => $this->service()->simpan($superAdmin, [...$this->validData(), 'npsn' => $npsn]));

        $this->assertNull($this->freshSettings()->npsn);
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_optional_fields_may_be_empty(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->service()->simpan($superAdmin, [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'npsn' => null,
            'jenjang' => null,
            'alamat' => null,
            'telepon' => null,
            'email' => null,
            'logo' => null,
        ]);

        $settings = $this->freshSettings();
        $this->assertSame('SMA Negeri 1 Lasalimu', $settings->nama_sekolah);
        $this->assertNull($settings->npsn);
        $this->assertNull($settings->jenjang);
    }

    public function test_deletes_the_old_logo_when_it_is_replaced(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-sekolah/lama.png', 'lama');
        Storage::disk('public')->put('logo-sekolah/baru.png', 'baru');
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/lama.png']);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/baru.png']);

        Storage::disk('public')->assertMissing('logo-sekolah/lama.png');
        Storage::disk('public')->assertExists('logo-sekolah/baru.png');
        $this->assertSame('logo-sekolah/baru.png', $this->freshSettings()->logo);
    }

    public function test_deletes_the_old_logo_when_it_is_removed(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-sekolah/lama.png', 'lama');
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/lama.png']);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => null]);

        Storage::disk('public')->assertMissing('logo-sekolah/lama.png');
    }

    public function test_keeps_the_old_logo_when_saving_fails(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-sekolah/lama.png', 'lama');
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/lama.png']);

        $this->assertValidationError('npsn', fn () => $this->service()->simpan($superAdmin, [...$this->validData(), 'npsn' => '123', 'logo' => 'logo-sekolah/baru.png']));

        Storage::disk('public')->assertExists('logo-sekolah/lama.png');
        $this->assertSame('logo-sekolah/lama.png', $this->freshSettings()->logo);
    }

    public function test_keeps_the_logo_when_it_is_not_changed(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-sekolah/logo.png', 'logo');
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/logo.png']);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'alamat' => 'Jl. Baru No. 2', 'logo' => 'logo-sekolah/logo.png']);

        Storage::disk('public')->assertExists('logo-sekolah/logo.png');
        $this->assertSame('logo-sekolah/logo.png', $this->freshSettings()->logo);
    }

    /**
     * The old file may only go once the change is committed: if the
     * surrounding transaction rolls back after the service returns, the
     * current logo must still be on disk.
     */
    public function test_deletes_the_old_logo_only_after_the_transaction_commits(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-sekolah/lama.png', 'lama');
        Storage::disk('public')->put('logo-sekolah/baru.png', 'baru');
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/lama.png']);

        try {
            DB::transaction(function () use ($superAdmin): void {
                $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/baru.png']);

                Storage::disk('public')->assertExists('logo-sekolah/lama.png');

                throw new RuntimeException('dibatalkan sebelum commit');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('dibatalkan sebelum commit', $exception->getMessage());
        }

        Storage::disk('public')->assertExists('logo-sekolah/lama.png');
        $this->assertSame('logo-sekolah/lama.png', $this->freshSettings()->logo);
    }

    #[DataProvider('foreignLogoPaths')]
    public function test_rejects_a_logo_path_outside_the_logo_folder_or_missing_from_disk(string $path): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('lain/rahasia.pdf', 'rahasia');
        Storage::disk('public')->put('logo-sekolah/lama.png', 'lama');
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/lama.png']);

        $this->assertValidationError('logo', fn () => $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => $path]));

        $this->assertSame('logo-sekolah/lama.png', $this->freshSettings()->logo);
        Storage::disk('public')->assertExists('lain/rahasia.pdf');
        Storage::disk('public')->assertExists('logo-sekolah/lama.png');
    }

    public function test_never_deletes_an_old_logo_that_lies_outside_the_logo_folder(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('lain/rahasia.pdf', 'rahasia');
        $settings = $this->freshSettings();
        $settings->nama_sekolah = 'SMA Negeri 1 Lasalimu';
        $settings->logo = 'lain/rahasia.pdf';
        $settings->save();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => null]);

        Storage::disk('public')->assertExists('lain/rahasia.pdf');
        $this->assertNull($this->freshSettings()->logo);
    }

    /**
     * Pengaturan cetak: kepala sekolah (PTK aktif), tempat tanda tangan,
     * baris kop (baris kosong dibuang, spasi tepi dipangkas), dan logo
     * instansi, disimpan dan dicatat seperti isian lain.
     */
    public function test_pengaturan_cetak_tersimpan_dan_dicatat(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-instansi/pemda.png', 'pemda');
        $superAdmin = User::factory()->superAdmin()->create();
        $kepala = $this->ptk('Hafida', StatusPtk::Aktif);

        $this->service()->simpan($superAdmin, [
            ...$this->validData(),
            'kepala_sekolah_ptk_id' => $kepala->id,
            'tempat_tanda_tangan' => 'Lasalimu',
            'kop_instansi' => ['  PEMERINTAH PROVINSI SULAWESI TENGGARA ', '', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'],
            'logo_instansi' => 'logo-instansi/pemda.png',
        ]);

        $settings = $this->freshSettings();
        $this->assertSame($kepala->id, $settings->kepala_sekolah_ptk_id);
        $this->assertSame('Lasalimu', $settings->tempat_tanda_tangan);
        $this->assertSame(['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'], $settings->kop_instansi);
        $this->assertSame('logo-instansi/pemda.png', $settings->logo_instansi);
        $perubahan = Activity::query()->where('event', 'pengaturan_sekolah_diubah')->sole()->attribute_changes['attributes'];
        $this->assertSame([$kepala->id, 'Lasalimu', ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'], 'logo-instansi/pemda.png'], [
            $perubahan['kepala_sekolah_ptk_id'], $perubahan['tempat_tanda_tangan'], $perubahan['kop_instansi'], $perubahan['logo_instansi'],
        ]);
    }

    public function test_kepala_sekolah_harus_guru_aktif(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $pensiun = $this->ptk('Darto', StatusPtk::Pensiun);
        $tendik = $this->ptk('Sari', StatusPtk::Aktif, ['jenis_ptk' => JenisPtk::Tendik]);

        foreach ([$pensiun->id, $tendik->id, 999999, 'abc'] as $id) {
            try {
                $this->service()->simpan($superAdmin, [...$this->validData(), 'kepala_sekolah_ptk_id' => $id]);
                $this->fail("Kepala sekolah {$id} diterima.");
            } catch (ValidationException $exception) {
                $this->assertSame(['Kepala sekolah harus guru yang berstatus aktif.'], $exception->errors()['kepala_sekolah_ptk_id']);
            }
        }

        $this->assertNull($this->freshSettings()->kepala_sekolah_ptk_id);
    }

    public function test_guru_aktif_diterima_sebagai_kepala_sekolah(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $guru = $this->ptk('Hafida', StatusPtk::Aktif);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'kepala_sekolah_ptk_id' => $guru->id]);

        $this->assertSame($guru->id, $this->freshSettings()->kepala_sekolah_ptk_id);
        $this->assertFalse($this->service()->kepalaSekolahBukanGuruAktif());
    }

    /**
     * Kepala sekolah tersimpan yang kini tendik atau nonaktif tidak
     * menghalangi penyimpanan isian lain, tetapi ditandai dan tetap muncul
     * di pilihan.
     */
    public function test_kepala_sekolah_tersimpan_yang_kini_tendik_tetap_tersimpan_saat_form_disimpan(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $sari = $this->ptk('Sari', StatusPtk::Aktif);
        $this->service()->simpan($superAdmin, [...$this->validData(), 'kepala_sekolah_ptk_id' => $sari->id]);
        Ptk::query()->whereKey($sari->id)->update(['jenis_ptk' => JenisPtk::Tendik->value]);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'telepon' => '0402888888', 'kepala_sekolah_ptk_id' => (string) $sari->id]);

        $this->assertSame(['0402888888', $sari->id], [$this->freshSettings()->telepon, $this->freshSettings()->kepala_sekolah_ptk_id]);
        $this->assertTrue($this->service()->kepalaSekolahBukanGuruAktif());
        $this->assertFalse($this->service()->kepalaSekolahTidakAktif());
        $this->assertSame([$sari->id => 'Sari'], $this->service()->opsiKepalaSekolah());
    }

    /**
     * Pembaca nilai tersimpan memakai syarat PTK aktif (guru atau tendik);
     * hanya pemilih dan validasi perubahan yang memakai syarat guru aktif.
     */
    public function test_kontrak_membedakan_ptk_aktif_dan_guru_aktif(): void
    {
        $kontrak = app(CalonKepalaSekolah::class);
        $guru = $this->ptk('Hafida', StatusPtk::Aktif);
        $tendik = $this->ptk('Budi', StatusPtk::Aktif, ['jenis_ptk' => JenisPtk::Tendik]);
        $pensiun = $this->ptk('Darto', StatusPtk::Pensiun);

        $this->assertSame([true, true, false, false], [$kontrak->aktif($guru->id), $kontrak->aktif($tendik->id), $kontrak->aktif($pensiun->id), $kontrak->aktif(999999)]);
        $this->assertSame([true, false, false, false], [$kontrak->guruAktif($guru->id), $kontrak->guruAktif($tendik->id), $kontrak->guruAktif($pensiun->id), $kontrak->guruAktif(999999)]);
    }

    public function test_kepala_sekolah_bukan_guru_aktif_hanya_kalau_tersimpan_dan_tidak_memenuhi(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $this->assertFalse($this->service()->kepalaSekolahBukanGuruAktif());

        $guru = $this->ptk('Hafida', StatusPtk::Aktif);
        $this->service()->simpan($superAdmin, [...$this->validData(), 'kepala_sekolah_ptk_id' => $guru->id]);
        $this->assertFalse($this->service()->kepalaSekolahBukanGuruAktif());

        Ptk::query()->whereKey($guru->id)->update(['status' => StatusPtk::Pensiun->value, 'tanggal_keluar' => '2026-11-30']);
        $this->assertTrue($this->service()->kepalaSekolahBukanGuruAktif());
    }

    /**
     * Kepala sekolah hanya diperiksa kalau isiannya diubah: kepala sekolah
     * tersimpan yang kemudian pensiun tidak menghalangi penyimpanan isian
     * lain, tetapi ditandai tidak aktif dan tetap muncul di pilihan.
     */
    public function test_isian_lain_tetap_tersimpan_saat_kepala_sekolah_tersimpan_sudah_pensiun(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $hafida = $this->ptk('Hafida', StatusPtk::Aktif);
        $this->service()->simpan($superAdmin, [...$this->validData(), 'kepala_sekolah_ptk_id' => $hafida->id]);
        $this->assertFalse($this->service()->kepalaSekolahTidakAktif());
        Ptk::query()->whereKey($hafida->id)->update(['status' => StatusPtk::Pensiun->value, 'tanggal_keluar' => '2026-11-30']);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'telepon' => '0402999999', 'kepala_sekolah_ptk_id' => (string) $hafida->id]);

        $this->assertSame(['0402999999', $hafida->id], [$this->freshSettings()->telepon, $this->freshSettings()->kepala_sekolah_ptk_id]);
        $this->assertTrue($this->service()->kepalaSekolahTidakAktif());
        $this->assertSame([$hafida->id => 'Hafida (tidak aktif)'], $this->service()->opsiKepalaSekolah());
    }

    /**
     * Foundation tidak bergantung pada People: kepala sekolah dibaca lewat
     * kontrak CalonKepalaSekolah yang diisi People.
     */
    public function test_pengaturan_sekolah_tidak_memakai_kelas_people(): void
    {
        foreach (['app/Domains/Foundation/Services/PengaturanSekolahService.php', 'app/Domains/Foundation/Settings/PengaturanSekolah.php'] as $berkas) {
            $this->assertStringNotContainsString('App\\Domains\\People', (string) file_get_contents(base_path($berkas)), $berkas);
        }
    }

    public function test_kop_paling_banyak_lima_baris_masing_masing_150_huruf(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertValidationError('kop_instansi', fn () => $this->service()->simpan($superAdmin, [...$this->validData(), 'kop_instansi' => ['A', 'B', 'C', 'D', 'E', 'F']]));
        $this->assertValidationError('kop_instansi.0', fn () => $this->service()->simpan($superAdmin, [...$this->validData(), 'kop_instansi' => [str_repeat('A', 151)]]));
        $this->assertValidationError('kop_instansi', fn () => $this->service()->simpan($superAdmin, [...$this->validData(), 'kop_instansi' => 'bukan daftar']));
        $this->assertSame([], $this->freshSettings()->kop_instansi);
    }

    /**
     * Logo instansi mengikuti aturan logo sekolah, di foldernya sendiri:
     * path harus di logo-instansi dan ada di disk; logo lama dihapus sesudah
     * commit, dan hanya kalau ada di folder itu.
     */
    public function test_logo_instansi_divalidasi_dan_yang_lama_dihapus_dari_foldernya_saja(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-instansi/lama.png', 'lama');
        Storage::disk('public')->put('logo-instansi/baru.png', 'baru');
        Storage::disk('public')->put('logo-sekolah/sekolah.png', 'sekolah');
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo_instansi' => 'logo-instansi/lama.png']);

        foreach (['logo-sekolah/sekolah.png', 'logo-instansi/tidak-ada.png', 'logo-instansi/../logo-sekolah/sekolah.png'] as $path) {
            $this->assertValidationError('logo_instansi', fn () => $this->service()->simpan($superAdmin, [...$this->validData(), 'logo_instansi' => $path]));
        }

        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo_instansi' => 'logo-instansi/baru.png']);

        Storage::disk('public')->assertMissing('logo-instansi/lama.png');
        Storage::disk('public')->assertExists('logo-instansi/baru.png');
        Storage::disk('public')->assertExists('logo-sekolah/sekolah.png');
        $this->assertSame('logo-instansi/baru.png', $this->freshSettings()->logo_instansi);
    }

    public function test_pilihan_kepala_sekolah_hanya_guru_aktif_urut_nama_bergelar(): void
    {
        $sari = $this->ptk('Sari', StatusPtk::Aktif);
        $hafida = $this->ptk('Hafida', StatusPtk::Aktif, ['gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.']);
        $this->ptk('Darto', StatusPtk::Pensiun);
        $this->ptk('Budi', StatusPtk::Aktif, ['jenis_ptk' => JenisPtk::Tendik]);

        $this->assertSame([$hafida->id => 'Dra. Hafida, S.Pd.', $sari->id => 'Sari'], $this->service()->opsiKepalaSekolah());
    }

    public function test_pembina_kesiswaan_tersimpan_dan_dicatat_dengan_nilai_lama_dan_baru(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $lama = $this->ptk('Hafida', StatusPtk::Aktif);
        $baru = $this->ptk('Sari', StatusPtk::Aktif);

        $this->assertNull($this->freshSettings()->pembina_kesiswaan_ptk_id);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'pembina_kesiswaan_ptk_id' => $lama->id]);
        $this->service()->simpan($superAdmin, [...$this->validData(), 'pembina_kesiswaan_ptk_id' => (string) $baru->id]);

        $this->assertSame($baru->id, $this->freshSettings()->pembina_kesiswaan_ptk_id);
        $log = Activity::query()->where('event', 'pengaturan_sekolah_diubah')->latest('id')->firstOrFail();
        $this->assertSame($baru->id, $log->attribute_changes['attributes']['pembina_kesiswaan_ptk_id']);
        $this->assertSame($lama->id, $log->attribute_changes['old']['pembina_kesiswaan_ptk_id']);
    }

    public function test_pembina_kesiswaan_harus_guru_aktif(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $tendik = $this->ptk('Sari', StatusPtk::Aktif, ['jenis_ptk' => JenisPtk::Tendik]);
        $nonaktif = $this->ptk('Darto', StatusPtk::Pensiun);

        foreach ([$tendik->id, $nonaktif->id, 999999, 'abc'] as $id) {
            try {
                $this->service()->simpan($superAdmin, [...$this->validData(), 'pembina_kesiswaan_ptk_id' => $id]);
                $this->fail("Pembina kesiswaan {$id} diterima.");
            } catch (ValidationException $exception) {
                $this->assertSame(['Pembina kesiswaan harus guru yang berstatus aktif.'], $exception->errors()['pembina_kesiswaan_ptk_id']);
            }
        }

        $this->assertNull($this->freshSettings()->pembina_kesiswaan_ptk_id);
    }

    public function test_pembina_kesiswaan_boleh_dikosongkan_dan_yang_tersimpan_tidak_aktif_boleh_tetap(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $guru = $this->ptk('Hafida', StatusPtk::Aktif);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'pembina_kesiswaan_ptk_id' => $guru->id]);
        $guru->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'telepon' => '0402999999', 'pembina_kesiswaan_ptk_id' => $guru->id]);
        $this->assertSame($guru->id, $this->freshSettings()->pembina_kesiswaan_ptk_id);
        $this->assertSame([$guru->id => 'Hafida (tidak aktif)'], $this->service()->opsiPembinaKesiswaan());

        $this->service()->simpan($superAdmin, [...$this->validData(), 'pembina_kesiswaan_ptk_id' => null]);
        $this->assertNull($this->freshSettings()->pembina_kesiswaan_ptk_id);
    }

    public function test_pilihan_pembina_kesiswaan_hanya_guru_aktif_urut_nama_bergelar(): void
    {
        $sari = $this->ptk('Sari', StatusPtk::Aktif);
        $hafida = $this->ptk('Hafida', StatusPtk::Aktif, ['gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.']);
        $this->ptk('Darto', StatusPtk::Pensiun);
        $this->ptk('Budi', StatusPtk::Aktif, ['jenis_ptk' => JenisPtk::Tendik]);

        $this->assertSame([$hafida->id => 'Dra. Hafida, S.Pd.', $sari->id => 'Sari'], $this->service()->opsiPembinaKesiswaan());
    }

    public function test_petugas_persuratan_kosong_sampai_diisi(): void
    {
        $this->assertSame([], $this->freshSettings()->petugas_persuratan_ptk_ids);
    }

    public function test_petugas_persuratan_guru_dan_tendik_aktif_tersimpan_dan_dicatat(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $guru = $this->ptk('Hafida', StatusPtk::Aktif);
        $tendik = $this->ptk('Budi', StatusPtk::Aktif, ['jenis_ptk' => JenisPtk::Tendik]);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'petugas_persuratan_ptk_ids' => [$tendik->id, (string) $guru->id]]);

        $tersimpan = $this->freshSettings()->petugas_persuratan_ptk_ids;
        $this->assertEqualsCanonicalizing([$guru->id, $tendik->id], $tersimpan);
        $log = Activity::query()->where('event', 'pengaturan_sekolah_diubah')->latest('id')->firstOrFail();
        $this->assertEqualsCanonicalizing([$guru->id, $tendik->id], $log->attribute_changes['attributes']['petugas_persuratan_ptk_ids']);
        $this->assertSame([], $log->attribute_changes['old']['petugas_persuratan_ptk_ids']);
    }

    public function test_petugas_persuratan_harus_ptk_aktif(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $nonaktif = $this->ptk('Darto', StatusPtk::Pensiun);

        foreach ([$nonaktif->id, 999999, 'abc'] as $id) {
            try {
                $this->service()->simpan($superAdmin, [...$this->validData(), 'petugas_persuratan_ptk_ids' => [$id]]);
                $this->fail("Petugas persuratan {$id} diterima.");
            } catch (ValidationException $exception) {
                $this->assertSame(['Petugas Persuratan harus PTK yang berstatus aktif.'], $exception->errors()['petugas_persuratan_ptk_ids.0']);
            }
        }

        $this->assertSame([], $this->freshSettings()->petugas_persuratan_ptk_ids);
    }

    public function test_petugas_persuratan_tanpa_duplikat(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $guru = $this->ptk('Hafida', StatusPtk::Aktif);

        try {
            $this->service()->simpan($superAdmin, [...$this->validData(), 'petugas_persuratan_ptk_ids' => [$guru->id, (string) $guru->id]]);
            $this->fail('Duplikat diterima.');
        } catch (ValidationException $exception) {
            $this->assertContains('Petugas Persuratan tidak boleh dipilih dua kali.', array_merge(...array_values($exception->errors())));
        }

        $this->assertSame([], $this->freshSettings()->petugas_persuratan_ptk_ids);
    }

    public function test_petugas_persuratan_boleh_kosong_dan_yang_tersimpan_tidak_aktif_boleh_tetap(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $guru = $this->ptk('Hafida', StatusPtk::Aktif);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'petugas_persuratan_ptk_ids' => [$guru->id]]);
        $guru->update(['status' => StatusPtk::Pensiun, 'tanggal_keluar' => '2026-11-02']);

        $this->service()->simpan($superAdmin, [...$this->validData(), 'telepon' => '0402999999', 'petugas_persuratan_ptk_ids' => [$guru->id]]);
        $this->assertSame([$guru->id], $this->freshSettings()->petugas_persuratan_ptk_ids);
        $this->assertSame([$guru->id => 'Hafida (tidak aktif)'], $this->service()->opsiPetugasPersuratan());

        $this->service()->simpan($superAdmin, [...$this->validData(), 'petugas_persuratan_ptk_ids' => []]);
        $this->assertSame([], $this->freshSettings()->petugas_persuratan_ptk_ids);
    }

    public function test_pilihan_petugas_persuratan_guru_dan_tendik_aktif_urut_nama_bergelar(): void
    {
        $sari = $this->ptk('Sari', StatusPtk::Aktif);
        $hafida = $this->ptk('Hafida', StatusPtk::Aktif, ['gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.']);
        $budi = $this->ptk('Budi', StatusPtk::Aktif, ['jenis_ptk' => JenisPtk::Tendik]);
        $this->ptk('Darto', StatusPtk::Pensiun);

        $this->assertSame([$budi->id => 'Budi', $hafida->id => 'Dra. Hafida, S.Pd.', $sari->id => 'Sari'], $this->service()->opsiPetugasPersuratan());
    }

    public function test_panel_name_is_null_before_the_settings_are_first_saved(): void
    {
        $this->assertNull($this->service()->namaPanel());
    }

    public function test_panel_name_and_logo_follow_the_saved_settings(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo-sekolah/logo.png', 'logo');
        $superAdmin = User::factory()->superAdmin()->create();
        $this->service()->simpan($superAdmin, [...$this->validData(), 'logo' => 'logo-sekolah/logo.png']);

        $this->assertSame('SMA Negeri 1 Lasalimu', $this->service()->namaPanel());
        $this->assertSame('/storage/logo-sekolah/logo.png', $this->service()->urlLogo());
    }

    public function test_panel_name_and_logo_are_null_when_the_settings_table_is_missing(): void
    {
        config(['settings.repositories.database.table' => 'tabel_pengaturan_tidak_ada']);

        $this->assertNull($this->service()->namaPanel());
        $this->assertNull($this->service()->urlLogo());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function foreignLogoPaths(): array
    {
        return [
            'file lain di disk public' => ['lain/rahasia.pdf'],
            'keluar folder dengan ..' => ['logo-sekolah/../lain/rahasia.pdf'],
            'di folder logo tapi tidak ada' => ['logo-sekolah/tidak-ada.png'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidNpsn(): array
    {
        return [
            '7 digit' => ['1234567'],
            '9 digit' => ['123456789'],
            'ada huruf' => ['1234567a'],
            'ada spasi' => ['1234 567'],
        ];
    }

    private function service(): PengaturanSekolahService
    {
        return app(PengaturanSekolahService::class);
    }

    private function freshSettings(): PengaturanSekolah
    {
        app()->forgetInstance(PengaturanSekolah::class);

        return app(PengaturanSekolah::class)->refresh();
    }

    /**
     * @return array<string, string>
     */
    /**
     * @param  array<string, mixed>  $atribut
     */
    private function ptk(string $nama, StatusPtk $status, array $atribut = []): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create([
            'status' => $status,
            'tanggal_keluar' => $status === StatusPtk::Aktif ? null : '2026-11-02',
            'gelar_depan' => null,
            'gelar_belakang' => null,
            ...$atribut,
        ]);
    }

    private function validData(): array
    {
        return [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'npsn' => '40201234',
            'jenjang' => 'SMA',
            'alamat' => 'Jl. Pendidikan No. 1',
            'telepon' => '0402123456',
            'email' => 'tu@sman1lasalimu.sch.id',
        ];
    }

    private function assertValidationError(string $field, callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());

            return;
        }

        $this->fail("Expected a validation error on [{$field}].");
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     */
    private function assertSameKeysAndValues(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);

        $this->assertSame($expected, $actual);
    }
}
