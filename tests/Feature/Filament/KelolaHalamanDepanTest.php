<?php

namespace Tests\Feature\Filament;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\HalamanDepan\Services\PengaturanHalamanDepanService;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\KelolaHalamanDepan;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Layar Halaman Depan di panel admin: akses tiap peran, simpan lewat form,
 * galat pada isiannya, isian sekolah yang hanya dibaca, dan daftar bagian
 * yang tidak tampil.
 */
class KelolaHalamanDepanTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $kepala;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->travelTo('2027-01-02 09:00:00');
        Filament::setCurrentPanel('admin');

        $this->kepala = Ptk::factory()->create();
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = (int) $this->kepala->getKey();
        $sekolah->nama_sekolah = 'SMA Negeri <b>Uji</b>';
        $sekolah->alamat = 'Jalan Poros Lasalimu';
        $sekolah->telepon = '0402-111222';
        $sekolah->email = 'kantor@sekolah.sch.id';
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);

        $this->operator = User::factory()->operator()->create();
    }

    public function test_hanya_operator_dan_super_admin_yang_membuka_lewat_url(): void
    {
        $url = KelolaHalamanDepan::getUrl(panel: 'admin');

        foreach ([$this->operator, User::factory()->superAdmin()->create()] as $akun) {
            $this->actingAs($akun)->get($url)->assertOk();
        }

        $lain = [
            'kepala sekolah' => $this->kepala->user,
            'guru' => Ptk::factory()->create()->user,
            'tendik' => Ptk::factory()->tendik()->create()->user,
            'siswa' => Siswa::factory()->create()->user,
            'akun tanpa peran' => User::factory()->create(),
            'operator nonaktif' => User::factory()->operator()->nonaktif()->create(),
        ];

        foreach ($lain as $nama => $akun) {
            $this->actingAs($akun)->get($url)->assertForbidden();
            $this->assertFalse(KelolaHalamanDepan::canAccess(), $nama);
        }
    }

    public function test_simpan_lewat_form_memproses_foto_dan_menyimpan_ulang_tidak_menggandakannya(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaHalamanDepan::class)
            ->fillForm([
                'slide1_judul' => 'Selamat datang',
                'slide1_foto' => UploadedFile::fake()->image('asli.png', 2000, 1000),
                'slide1_foto_keterangan' => 'Gedung sekolah',
                'whatsapp' => '0812 3456 7890',
                'pendaftaran_diaktifkan' => true,
                'pendaftaran_tanggal_mulai' => '2027-06-01',
                'pendaftaran_tanggal_selesai' => '2027-06-30',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $pengaturan = $this->pengaturan();
        $foto = (string) $pengaturan->slide1_foto;
        $this->assertStringStartsWith('halaman-depan/', $foto);
        $this->assertSame([$foto], Storage::disk('public')->allFiles());
        $this->assertSame(1280, (int) getimagesizefromstring((string) Storage::disk('public')->get($foto))[0]);
        $this->assertSame('6281234567890', $pengaturan->whatsapp);
        $this->assertSame('2027-06-30', $pengaturan->pendaftaran_tanggal_selesai);

        $log = Activity::query()->count();
        Livewire::test(KelolaHalamanDepan::class)->call('save')->assertHasNoFormErrors();

        $this->assertSame($foto, $this->pengaturan()->slide1_foto);
        $this->assertSame([$foto], Storage::disk('public')->allFiles());
        $this->assertSame($log, Activity::query()->count());

        Livewire::test(KelolaHalamanDepan::class)->fillForm(['slide1_foto' => null])->call('save')->assertHasNoFormErrors();

        $this->assertNull($this->pengaturan()->slide1_foto);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_galat_menempel_di_isian_yang_salah(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaHalamanDepan::class)
            ->fillForm([
                'slide2_foto' => UploadedFile::fake()->image('asli.jpg', 100, 50),
                'slide2_foto_keterangan' => 'Gedung',
                'whatsapp' => '12',
                'tautan_peta' => 'https://penipu.id/maps',
            ])
            ->call('save')
            ->assertHasFormErrors(['slide2_judul', 'whatsapp', 'tautan_peta']);

        $this->assertNull($this->pengaturan()->slide2_foto);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_isian_pengaturan_sekolah_hanya_dibaca_dan_teks_bantuan_tampil(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaHalamanDepan::class)
            ->assertSee('Jalan Poros Lasalimu')
            ->assertSee('0402-111222')
            ->assertSee('kantor@sekolah.sch.id')
            ->assertSee($this->kepala->nama_lengkap)
            ->assertSee('Diubah super admin di Pengaturan Sekolah.')
            ->assertSee('Pakai nomor milik sekolah. Nomor ini tampil untuk umum.')
            ->assertSee('Pastikan orang di dalam foto setuju fotonya tampil di internet.')
            ->assertFormFieldDoesNotExist('nama_sekolah')
            ->assertFormFieldDoesNotExist('kepala_sekolah_ptk_id');
    }

    public function test_slide_pertama_tanpa_isian_tombol_dan_keterangannya_lain(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(KelolaHalamanDepan::class)
            ->assertFormFieldDoesNotExist('slide1_tombol_teks')
            ->assertFormFieldDoesNotExist('slide1_tombol_tautan')
            ->assertFormFieldExists('slide2_tombol_teks')
            ->assertFormFieldExists('slide3_tombol_tautan')
            ->assertSee('Bila slide ini kosong, nama sekolah yang tampil sebagai judul. Tombolnya diatur otomatis.');
    }

    public function test_petunjuk_foto_sambutan_meminta_foto_tegak(): void
    {
        $this->actingAs($this->operator);

        $html = Livewire::test(KelolaHalamanDepan::class)->html();

        // Tiga slide dan pendaftaran mendatar; hanya sambutan yang tegak.
        $this->assertSame(4, substr_count($html, 'Foto mendatar.'));
        $this->assertSame(1, substr_count($html, 'Foto tegak.'));
    }

    public function test_daftar_yang_tidak_tampil_dan_peringatan_mesin_pencari(): void
    {
        $this->actingAs($this->operator);
        $peringatan = 'Mesin pencari belum diizinkan di server ini.';

        config(['simas.izinkan_mesin_pencari' => false]);
        Livewire::test(KelolaHalamanDepan::class)
            ->assertSee('Slide 2: judul belum diisi.')
            ->assertDontSee('Slide 1: judul belum diisi.')
            ->assertSee('Pendaftaran: dimatikan atau tanggalnya belum lengkap.')
            ->assertSee($peringatan);

        config(['simas.izinkan_mesin_pencari' => true]);
        Livewire::test(KelolaHalamanDepan::class)->assertDontSee($peringatan);
    }

    public function test_isian_berisi_html_tampil_sebagai_teks(): void
    {
        app(PengaturanHalamanDepanService::class)->simpan($this->operator, [
            'slide1_judul' => '<script>alert(1)</script>',
            'sambutan_teks' => '</textarea><img src=x onerror=alert(2)>',
        ]);

        $this->actingAs($this->operator)
            ->get(KelolaHalamanDepan::getUrl(panel: 'admin'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x', false)
            ->assertDontSee('<b>Uji</b>', false);
    }

    public function test_log_aktivitas_menyebut_objeknya(): void
    {
        app(PengaturanHalamanDepanService::class)->simpan($this->operator, ['slide1_judul' => 'Judul']);
        $this->actingAs(User::factory()->superAdmin()->create());

        Livewire::test(ListActivityLogs::class)
            ->assertTableColumnStateSet('objek', 'Pengaturan halaman depan', Activity::query()->latest('id')->firstOrFail());
    }

    private function pengaturan(): PengaturanHalamanDepan
    {
        return app(PengaturanHalamanDepan::class)->refresh();
    }
}
