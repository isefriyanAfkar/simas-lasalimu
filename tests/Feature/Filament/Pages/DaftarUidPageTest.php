<?php

namespace Tests\Feature\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\BarisDaftarUid;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Filament\Pages\DaftarUid;
use Database\Seeders\PeranDanIzinSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DaftarUidPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $operator;

    private TahunAjaran $tahunAjaran;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        Filament::setCurrentPanel('admin');
        app()->setLocale('id');
        $this->operator = User::factory()->operator()->create();
        $this->tahunAjaran = TahunAjaran::factory()->create(['status_aktif' => true]);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'A']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bolehMembuka(): array
    {
        return [
            'operator' => ['operator'],
            'super admin' => ['super_admin'],
            'petugas presensi' => ['petugas'],
        ];
    }

    #[DataProvider('bolehMembuka')]
    public function test_operator_super_admin_dan_petugas_presensi_membuka_layar(string $siapa): void
    {
        $user = match ($siapa) {
            'operator' => $this->operator,
            'super_admin' => User::factory()->superAdmin()->create(),
            default => tap(Ptk::factory()->create()->user, fn (User $guru) => $guru->assignRole(Peran::PetugasPresensi->value)),
        };

        $this->actingAs($user)->get(DaftarUid::getUrl())->assertOk()->assertSee('Daftar UID');
    }

    public function test_guru_tanpa_izin_kartu_presensi_dan_perangkat_presensi_tidak_bisa_membuka_layar(): void
    {
        $this->actingAs(Ptk::factory()->create()->user)->get(DaftarUid::getUrl())->assertForbidden();

        $perangkat = User::factory()->create();
        $perangkat->assignRole(Peran::PerangkatPresensi->value);
        $this->actingAs($perangkat)->get(DaftarUid::getUrl())->assertForbidden();
    }

    public function test_pilihan_rombel_hanya_rombel_tahun_ajaran_aktif(): void
    {
        $rombelB = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']);
        Rombel::factory()->create(['tingkat' => Tingkat::X, 'penanda' => 'C']);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->assertViewHas('opsiRombel', [$this->rombel->id => 'X-A', $rombelB->id => 'X-B']);
    }

    public function test_memilih_rombel_menampilkan_siswa_aktif_berurut_dengan_tanda_sudah_dan_belum_punya_uid(): void
    {
        $budi = $this->siswa('Budi', '2026000007');
        $ani = $this->siswa('Ani', '2026000050');
        $this->siswa('Citra Alumni', '2026000001', StatusSiswa::Lulus);
        $this->kartu($ani, '0000000111');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->assertViewHas('daftar', fn (array $daftar): bool => array_map(fn (BarisDaftarUid $baris): array => [$baris->siswaId, $baris->uidAktif], $daftar) === [[$ani->id, '0000000111'], [$budi->id, null]])
            ->assertSeeInOrder(['Ani', '0000000111', 'Budi', 'Belum ada UID'])
            ->assertDontSee('Citra Alumni');
    }

    public function test_rombel_di_luar_tahun_ajaran_aktif_tidak_dipilih(): void
    {
        $rombelLain = Rombel::factory()->create(['tingkat' => Tingkat::X, 'penanda' => 'C']);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $rombelLain->id)
            ->assertSet('rombelId', null)
            ->assertViewHas('daftar', []);
    }

    public function test_bacaan_qr_stiker_memilih_siswa_yang_benar(): void
    {
        $budi = $this->siswa('Budi');
        $qr = $this->service()->tambah($this->operator, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->set('bacaan', strtolower($qr->kode))
            ->call('kirimBacaan')
            ->assertSet('pemegangId', $budi->id)
            ->assertSet('bacaan', '')
            ->assertHasNoErrors();
    }

    public function test_qr_siswa_rombel_lain_ditolak_dengan_pesan_dan_tidak_ada_yang_terpilih(): void
    {
        $rombelLain = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']);
        $eka = $this->siswa('Eka', rombel: $rombelLain);
        $qr = $this->service()->tambah($this->operator, ['kelompok' => 'siswa', 'pemegang_id' => $eka->id, 'jenis' => 'qr']);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->set('bacaan', $qr->kode)
            ->call('kirimBacaan')
            ->assertSet('pemegangId', null)
            ->assertHasErrors(['bacaan'])
            ->assertSee('Eka bukan anggota rombel X-A.');
    }

    public function test_siswa_terpilih_tampil_besar_dengan_nama_dan_foto(): void
    {
        $this->freezeTime();
        $budi = $this->siswa('Budi Santoso', foto: 'foto-pengguna/budi.jpg');
        $urlFoto = URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $budi->user_id]);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $budi->id)
            ->assertSet('pemegangId', $budi->id)
            ->assertSee('Budi Santoso')
            ->assertSeeHtml('src="'.e($urlFoto).'"');
    }

    public function test_siswa_terpilih_tanpa_foto_tetap_tampil_namanya(): void
    {
        $budi = $this->siswa('Budi Santoso');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $budi->id)
            ->assertSee('Budi Santoso')
            ->assertDontSeeHtml('presensi/foto');
    }

    public function test_uid_tersimpan_tanda_berubah_pindah_ke_siswa_berikutnya_dan_selesai_di_akhir(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $budi = $this->siswa('Budi', '2026000011');
        $citra = $this->siswa('Citra', '2026000012');
        $this->kartu($budi, '0000000111');

        $this->actingAs($this->operator);

        $halaman = Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '0000000222')
            ->call('kirimBacaan')
            ->assertHasNoErrors()
            ->assertSet('pemegangId', $citra->id)
            ->assertSet('bacaan', '')
            ->assertSee('UID 0000000222 tersimpan untuk Ani.')
            ->assertViewHas('daftar', fn (array $daftar): bool => $daftar[0]->uidAktif === '0000000222');

        $this->assertSame($ani->id, KartuPresensi::query()->where('kode', '0000000222')->whereNull('dinonaktifkan_pada')->sole()->siswa_id);

        $halaman
            ->set('bacaan', '0000000333')
            ->call('kirimBacaan')
            ->assertSet('pemegangId', null)
            ->assertSet('selesai', true)
            ->assertSee('Selesai. Semua siswa di rombel X-A sudah punya UID.');

        $this->assertSame($citra->id, KartuPresensi::query()->where('kode', '0000000333')->sole()->siswa_id);
    }

    public function test_uid_tanpa_siswa_terpilih_ditolak(): void
    {
        $this->siswa('Ani');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->set('bacaan', '0000000222')
            ->call('kirimBacaan')
            ->assertHasErrors(['bacaan'])
            ->assertSee('Pilih siswa dulu (pindai QR stiker atau cari)');

        $this->assertSame(0, KartuPresensi::query()->where('kode', '0000000222')->count());
    }

    public function test_uid_milik_siswa_aktif_lain_ditolak_dengan_menyebut_pemiliknya(): void
    {
        $ani = $this->siswa('Ani');
        $budi = $this->siswa('Budi');
        $this->kartu($budi, '0000000111');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '0000000111')
            ->call('kirimBacaan')
            ->assertHasErrors(['bacaan'])
            ->assertSet('pemegangId', $ani->id)
            ->assertSee('UID ini sudah dipakai Budi (rombel X-A).');

        $this->assertSame($budi->id, KartuPresensi::query()->where('kode', '0000000111')->sole()->siswa_id);
    }

    public function test_tawaran_ganti_tampil_lengkap_lalu_konfirmasi_menyimpan(): void
    {
        $ani = $this->siswa('Ani');
        $kartuLama = $this->kartu($ani, '0000000111');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '0000000222')
            ->call('kirimBacaan')
            ->assertSee('Ani')
            ->assertSee('0000000111')
            ->assertSee('0000000222')
            ->assertSee('Konfirmasi')
            ->call('konfirmasi')
            ->assertHasNoErrors()
            ->assertSet('tawaran', null)
            ->assertSee('UID 0000000222 tersimpan untuk Ani.');

        $this->assertFalse($kartuLama->refresh()->aktif());
        $this->assertSame($ani->id, KartuPresensi::query()->where('kode', '0000000222')->whereNull('dinonaktifkan_pada')->sole()->siswa_id);
    }

    public function test_batal_pada_tawaran_tidak_mengubah_apa_pun(): void
    {
        $ani = $this->siswa('Ani');
        $kartuLama = $this->kartu($ani, '0000000111');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '0000000222')
            ->call('kirimBacaan')
            ->call('batal')
            ->assertSet('tawaran', null)
            ->assertSet('pemegangId', $ani->id)
            ->assertDispatched('fokus-bacaan');

        $this->assertTrue($kartuLama->refresh()->aktif());
        $this->assertSame(0, KartuPresensi::query()->where('kode', '0000000222')->count());
    }

    public function test_tawaran_pindahkan_dari_alumni_tampil_lengkap_lalu_konfirmasi_menyimpan(): void
    {
        $budi = $this->siswa('Budi');
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        $kartuAlumni = $this->kartu($alumni, '0000000333');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $budi->id)
            ->set('bacaan', '0000000333')
            ->call('kirimBacaan')
            ->assertSee('Citra Lestari')
            ->assertSee('Lulus')
            ->assertSee('Pindahkan')
            ->call('konfirmasi')
            ->assertHasNoErrors()
            ->assertSee('UID 0000000333 tersimpan untuk Budi.');

        $this->assertFalse($kartuAlumni->refresh()->aktif());
        $this->assertSame($budi->id, KartuPresensi::query()->where('kode', '0000000333')->whereNull('dinonaktifkan_pada')->sole()->siswa_id);
    }

    public function test_konfirmasi_basi_ditolak_siswa_tetap_terpilih_dan_fokus_diminta_kembali(): void
    {
        $ani = $this->siswa('Ani');
        $kartuLama = $this->kartu($ani, '0000000111');

        $this->actingAs($this->operator);

        $halaman = Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '0000000222')
            ->call('kirimBacaan')
            ->assertSee('Konfirmasi');

        $this->service()->nonaktifkan($this->operator, $kartuLama, ['alasan' => 'hilang']);

        $halaman
            ->call('konfirmasi')
            ->assertHasErrors(['bacaan'])
            ->assertSee('Keadaan kartu berubah sejak konfirmasi diminta.')
            ->assertSet('tawaran', null)
            ->assertSet('pemegangId', $ani->id)
            ->assertDispatched('fokus-bacaan');

        $this->assertSame(0, KartuPresensi::query()->where('kode', '0000000222')->count());
    }

    public function test_tombol_lanjut_ke_siswa_berikutnya_melompati_yang_sudah_punya_uid(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $budi = $this->siswa('Budi', '2026000011');
        $citra = $this->siswa('Citra', '2026000012');
        $this->kartu($budi, '0000000111');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('lanjutKeBerikutnya')
            ->assertSet('pemegangId', $ani->id)
            ->call('lanjutKeBerikutnya')
            ->assertSet('pemegangId', $citra->id)
            ->call('lanjutKeBerikutnya')
            ->assertSet('pemegangId', null)
            ->assertSet('selesai', true)
            ->assertSee('Akhir daftar tercapai. Masih ada 2 siswa yang belum punya UID')
            ->call('lanjutKeBerikutnya')
            ->assertSet('pemegangId', $ani->id)
            ->assertSet('selesai', false);
    }

    public function test_akhir_daftar_tidak_disebut_selesai_kalau_masih_ada_siswa_di_depan_tanpa_uid(): void
    {
        $this->siswa('Ani', '2026000010');
        $budi = $this->siswa('Budi', '2026000011');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $budi->id)
            ->set('bacaan', '0000000222')
            ->call('kirimBacaan')
            ->assertSet('selesai', true)
            ->assertSee('Akhir daftar tercapai. Masih ada 1 siswa yang belum punya UID')
            ->assertDontSee('Selesai. Semua siswa');
    }

    public function test_cari_manual_nama_atau_nis_memilih_siswa_hanya_dari_rombel_terpilih(): void
    {
        $rombelLain = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']);
        $budi = $this->siswa('Budi Santoso', '2026000007');
        $budiLain = $this->siswa('Budi Lain', '2026000008', rombel: $rombelLain);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->set('cari', 'budi')
            ->assertViewHas('hasilCari', [$budi->id => 'Budi Santoso (NIS 2026000007)'])
            ->call('pilihPemegang', $budiLain->id)
            ->assertSet('pemegangId', null)
            ->call('pilihPemegang', $budi->id)
            ->assertSet('pemegangId', $budi->id)
            ->assertSet('cari', '');

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->set('cari', '2026000007')
            ->assertViewHas('hasilCari', [$budi->id => 'Budi Santoso (NIS 2026000007)']);
    }

    public function test_ptk_cari_pilih_lalu_uid_tersimpan(): void
    {
        $ptk = $this->ptk('Hafida');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('mode', 'ptk')
            ->set('cari', 'Hafida')
            ->assertSee('Hafida')
            ->call('pilihPemegang', $ptk->id)
            ->assertSet('pemegangId', $ptk->id)
            ->set('bacaan', '0000000444')
            ->call('kirimBacaan')
            ->assertHasNoErrors()
            ->assertSet('pemegangId', null)
            ->assertSee('tersimpan untuk');

        $this->assertSame($ptk->id, KartuPresensi::query()->where('kode', '0000000444')->sole()->ptk_id);
    }

    public function test_ptk_dengan_uid_milik_ptk_aktif_lain_ditolak(): void
    {
        $hafida = $this->ptk('Hafida');
        $lain = $this->ptk('Rina');
        KartuPresensi::factory()->create(['kode' => '0000000555', 'siswa_id' => null, 'ptk_id' => $lain->id]);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('mode', 'ptk')
            ->set('cari', 'Hafida')
            ->call('pilihPemegang', $hafida->id)
            ->set('bacaan', '0000000555')
            ->call('kirimBacaan')
            ->assertHasErrors(['bacaan'])
            ->assertSet('pemegangId', $hafida->id)
            ->assertSee('UID ini sudah dipakai');

        $this->assertSame($lain->id, KartuPresensi::query()->where('kode', '0000000555')->sole()->ptk_id);
    }

    public function test_bacaan_ditolak_sesudah_tersimpan_menghapus_pesan_berhasil_lama(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $this->siswa('Budi Pratama', '2026000011');
        $citra = $this->siswa('Citra', '2026000012');
        $this->kartu($citra, '0000000111');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '5544332211')
            ->call('kirimBacaan')
            ->assertSee('UID 5544332211 tersimpan untuk Ani.')
            ->set('bacaan', '0000000111')
            ->call('kirimBacaan')
            ->assertHasErrors(['bacaan'])
            ->assertSet('pesanBerhasil', null)
            ->assertSee('UID ini sudah dipakai Citra')
            ->assertDontSee('tersimpan untuk Ani');
    }

    public function test_bacaan_baru_yang_butuh_konfirmasi_menghapus_pesan_berhasil_lama(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $this->siswa('Budi', '2026000011');
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        $this->kartu($alumni, '0000000333');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '5544332211')
            ->call('kirimBacaan')
            ->assertSee('UID 5544332211 tersimpan untuk Ani.')
            ->set('bacaan', '0000000333')
            ->call('kirimBacaan')
            ->assertSet('pesanBerhasil', null)
            ->assertSee('Pindahkan')
            ->assertDontSee('tersimpan untuk Ani');
    }

    public function test_konfirmasi_basi_tidak_menyisakan_pesan_berhasil_lama(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $this->siswa('Budi', '2026000011');
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        $kartuAlumni = $this->kartu($alumni, '0000000333');

        $this->actingAs($this->operator);

        $halaman = Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '5544332211')
            ->call('kirimBacaan')
            ->assertSee('UID 5544332211 tersimpan untuk Ani.')
            ->set('bacaan', '0000000333')
            ->call('kirimBacaan')
            ->assertSee('Pindahkan');

        $this->service()->nonaktifkan($this->operator, $kartuAlumni, ['alasan' => 'hilang']);

        $halaman
            ->call('konfirmasi')
            ->assertHasErrors(['bacaan'])
            ->assertSet('pesanBerhasil', null)
            ->assertDontSee('tersimpan untuk Ani');
    }

    public function test_batal_menghapus_pesan_berhasil_lama(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $this->siswa('Budi', '2026000011');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '5544332211')
            ->call('kirimBacaan')
            ->assertSee('UID 5544332211 tersimpan untuk Ani.')
            ->call('batal')
            ->assertSet('pesanBerhasil', null)
            ->assertDontSee('tersimpan untuk Ani');
    }

    public function test_ganti_siswa_rombel_dan_mode_menghapus_pesan_berhasil_lama(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $budi = $this->siswa('Budi', '2026000011');
        $citra = $this->siswa('Citra', '2026000012');

        $this->actingAs($this->operator);

        $halaman = Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '5544332211')
            ->call('kirimBacaan')
            ->assertSee('UID 5544332211 tersimpan untuk Ani.')
            ->call('pilihPemegang', $budi->id)
            ->assertSet('pesanBerhasil', null)
            ->assertDontSee('tersimpan untuk Ani');

        $halaman
            ->set('bacaan', '6655443322')
            ->call('kirimBacaan')
            ->assertSee('UID 6655443322 tersimpan untuk Budi.')
            ->set('rombelId', (string) $this->rombel->id)
            ->assertSet('pesanBerhasil', null)
            ->assertDontSee('tersimpan untuk Budi');

        $halaman
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $citra->id)
            ->set('bacaan', '7766554433')
            ->call('kirimBacaan')
            ->assertSee('tersimpan untuk Citra.')
            ->set('mode', 'ptk')
            ->assertSet('pesanBerhasil', null)
            ->assertDontSee('tersimpan untuk Citra');
    }

    public function test_lanjut_ke_siswa_berikutnya_menghapus_pesan_berhasil_lama(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $this->siswa('Budi', '2026000011');
        $this->siswa('Citra', '2026000012');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '5544332211')
            ->call('kirimBacaan')
            ->assertSee('UID 5544332211 tersimpan untuk Ani.')
            ->call('lanjutKeBerikutnya')
            ->assertSet('pesanBerhasil', null)
            ->assertDontSee('tersimpan untuk Ani');
    }

    public function test_qr_dari_kamera_memilih_siswa_dan_meminta_fokus_ke_kolom_bacaan(): void
    {
        $budi = $this->siswa('Budi');
        $qr = $this->service()->tambah($this->operator, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pindaiKamera', $qr->kode)
            ->assertHasNoErrors()
            ->assertSet('pemegangId', $budi->id)
            ->assertSet('bacaan', '')
            ->assertDispatched('fokus-bacaan')
            ->assertSee('Budi');
    }

    public function test_qr_dari_kamera_siswa_rombel_lain_ditolak_dan_fokus_diminta_kembali(): void
    {
        $rombelLain = Rombel::factory()->create(['tahun_ajaran_id' => $this->tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'B']);
        $eka = $this->siswa('Eka', rombel: $rombelLain);
        $qr = $this->service()->tambah($this->operator, ['kelompok' => 'siswa', 'pemegang_id' => $eka->id, 'jenis' => 'qr']);

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pindaiKamera', $qr->kode)
            ->assertSet('pemegangId', null)
            ->assertHasErrors(['bacaan'])
            ->assertSee('Eka bukan anggota rombel X-A.')
            ->assertDispatched('fokus-bacaan');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function kodeKameraBukanQr(): array
    {
        return [
            'angka sepuluh digit seperti UID' => ['0000000222'],
            'barcode angka pendek' => ['8993175'],
            'teks bebas' => ['halo dunia'],
            'qr terlalu pendek' => ['ABC'],
        ];
    }

    #[DataProvider('kodeKameraBukanQr')]
    public function test_kode_kamera_yang_bukan_bentuk_qr_ditolak_dan_tidak_pernah_menjadi_uid(string $kode): void
    {
        $ani = $this->siswa('Ani');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->call('pindaiKamera', $kode)
            ->assertHasErrors(['bacaan'])
            ->assertSee('bukan QR stiker siswa')
            ->assertSet('pemegangId', $ani->id)
            ->assertDispatched('fokus-bacaan');

        $this->assertSame(0, KartuPresensi::query()->count());
    }

    public function test_qr_dari_kamera_menghapus_pesan_berhasil_tawaran_dan_galat_lama(): void
    {
        $ani = $this->siswa('Ani', '2026000010');
        $budi = $this->siswa('Budi', '2026000011');
        $this->siswa('Citra', '2026000012');
        $alumni = $this->siswa('Dewi Lestari', status: StatusSiswa::Lulus);
        $this->kartu($alumni, '0000000333');
        $qrBudi = $this->service()->tambah($this->operator, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);

        $this->actingAs($this->operator);

        $halaman = Livewire::test(DaftarUid::class)
            ->set('rombelId', (string) $this->rombel->id)
            ->call('pilihPemegang', $ani->id)
            ->set('bacaan', '5544332211')
            ->call('kirimBacaan')
            ->assertSee('UID 5544332211 tersimpan untuk Ani.')
            ->call('pindaiKamera', $qrBudi->kode)
            ->assertSet('pesanBerhasil', null)
            ->assertSet('pemegangId', $budi->id)
            ->assertDontSee('tersimpan untuk Ani');

        $halaman
            ->set('bacaan', '0000000333')
            ->call('kirimBacaan')
            ->assertSee('Pindahkan')
            ->call('pindaiKamera', $qrBudi->kode)
            ->assertSet('tawaran', null)
            ->assertDontSee('Pindahkan');

        $halaman
            ->set('bacaan', '0000000999')
            ->call('kirimBacaan')
            ->call('pindaiKamera', 'halo dunia')
            ->assertHasErrors(['bacaan'])
            ->call('pindaiKamera', $qrBudi->kode)
            ->assertHasNoErrors();
    }

    public function test_kamera_tidak_dipakai_di_tab_guru_dan_staf(): void
    {
        $budi = $this->siswa('Budi');
        $qr = $this->service()->tambah($this->operator, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);
        $hafida = $this->ptk('Hafida');

        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->set('mode', 'ptk')
            ->set('cari', 'Hafida')
            ->call('pilihPemegang', $hafida->id)
            ->call('pindaiKamera', $qr->kode)
            ->assertHasErrors(['bacaan'])
            ->assertSee('Kamera hanya dipakai untuk memilih siswa')
            ->assertSet('pemegangId', $hafida->id)
            ->assertDispatched('fokus-bacaan');

        $this->assertSame(0, KartuPresensi::query()->whereNotNull('ptk_id')->count());
    }

    public function test_halaman_memuat_pembaca_qr_bersama_dan_skrip_daftar_uid(): void
    {
        $this->actingAs($this->operator);

        $this->get(DaftarUid::getUrl())
            ->assertOk()
            ->assertSee('barcode-detector-3.2.5.ponyfill.iife.js', false)
            ->assertSee('window.kameraQr = function', false)
            ->assertSee('window.daftarUid = function', false)
            ->assertSee('daftarUid($el.dataset)', false)
            ->assertSee('zxing-wasm-3.1.8.reader.wasm', false);
    }

    public function test_tombol_kamera_tampil_hanya_di_tab_siswa_sesudah_rombel_dipilih(): void
    {
        $this->actingAs($this->operator);

        Livewire::test(DaftarUid::class)
            ->assertDontSeeHtml('x-on:click="tombolKamera()"')
            ->set('rombelId', (string) $this->rombel->id)
            ->assertSeeHtml('x-on:click="tombolKamera()"')
            ->assertSeeHtml('x-ref="video"')
            ->set('mode', 'ptk')
            ->assertDontSeeHtml('x-on:click="tombolKamera()"')
            ->assertDontSeeHtml('x-ref="video"');
    }

    private function siswa(string $nama, ?string $nis = null, StatusSiswa $status = StatusSiswa::Aktif, ?Rombel $rombel = null, ?string $foto = null): Siswa
    {
        $siswa = Siswa::factory()->create(array_filter(['user_id' => User::factory()->create(['name' => $nama, 'foto' => $foto])->id, 'status' => $status, 'nis' => $nis], fn (mixed $nilai): bool => $nilai !== null));
        PenempatanRombel::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => ($rombel ?? $this->rombel)->id]);

        return $siswa;
    }

    private function ptk(string $nama): Ptk
    {
        return Ptk::factory()->create(['user_id' => User::factory()->create(['name' => $nama])->id]);
    }

    private function kartu(Siswa $siswa, string $uid): KartuPresensi
    {
        return KartuPresensi::factory()->create(['kode' => $uid, 'siswa_id' => $siswa->id]);
    }

    private function service(): KartuPresensiService
    {
        return app(KartuPresensiService::class);
    }
}
