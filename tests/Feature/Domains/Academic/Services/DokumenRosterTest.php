<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\DokumenRoster;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * DokumenRoster::untuk menyusun isi cetak roster tanpa HTML: kop dari
 * Pengaturan Sekolah, judul, kolom per tingkat, baris per hari (hari dari
 * jadwal mingguan, upacara dan istirahat sebagai pemisah), sel berisi kode
 * mapel dan nomor guru (ptk.kode), legenda, dan tanda tangan kepala
 * sekolah. Hari ini Senin 7 Desember 2026 pukul 06.30 WIB.
 *
 * Versi berlaku mulai 30 November: Senin jam 1 X-A Matematika (Hafida,
 * kode 3), Senin jam 2 X-B Matematika (Hafida), Selasa jam 1 kelompok
 * PJOK 1 (Sari, kode 7, anggota Budi dari X-A).
 */
class DokumenRosterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $superAdmin;

    private Semester $ganjil;

    private Rombel $xa;

    private Rombel $xb;

    private MataPelajaran $mtk;

    private Ptk $hafida;

    private Ptk $sari;

    private VersiRoster $berlaku;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 06:30:00', 'Asia/Jakarta'));
        Storage::fake('public');
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->jenjang = Jenjang::Sma;
        $pengaturan->save();

        $this->superAdmin = User::factory()->superAdmin()->create();
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate($this->superAdmin, $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->xb = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);
        $this->mtk = MataPelajaran::factory()->create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $this->hafida = $this->guru('Hafida', '3', ['gelar_depan' => 'Dra.', 'gelar_belakang' => 'S.Pd.', 'nip' => '197001011995122001']);
        $this->sari = $this->guru('Sari', '7');

        $reguler = app(PolaJamService::class)->buat($this->superAdmin, ['nama' => 'Reguler', 'slot' => [
            ['jenis' => 'upacara', 'mulai' => '06:30', 'selesai' => '07:00'],
            ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
            ['jenis' => 'pelajaran', 'mulai' => '07:45', 'selesai' => '08:30'],
            ['jenis' => 'istirahat', 'mulai' => '08:30', 'selesai' => '08:45'],
            ['jenis' => 'pelajaran', 'mulai' => '08:45', 'selesai' => '09:30'],
        ]]);

        foreach ([Hari::Senin, Hari::Selasa, Hari::Rabu, Hari::Kamis, Hari::Jumat] as $hari) {
            PolaJamMingguan::query()->create(['hari' => $hari, 'berlaku_mulai' => '2026-11-02', 'pola_jam_id' => $reguler->id]);
        }

        $pjok = KelompokMapelPilihan::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tingkat' => Tingkat::X,
            'mata_pelajaran_id' => MataPelajaran::factory()->pilihan()->create(['kode' => 'PJOK', 'nama' => 'Pendidikan Jasmani'])->id,
            'nama' => 'PJOK 1',
            'ptk_id' => $this->sari->id,
            'jp' => 1,
        ]);
        $budi = Siswa::factory()->for(User::factory()->state(['name' => 'Budi']))->create();
        app(PenempatanRombelService::class)->tempatkan($this->superAdmin, $budi, $this->xa);
        app(KelompokMapelPilihanService::class)->tambahAnggota($this->superAdmin, $pjok, $budi);

        $this->berlaku = $this->versi('2026-11-30', [
            [Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)],
            [Hari::Senin, 2, $this->penugasan($this->xb, $this->mtk, $this->hafida)],
            [Hari::Selasa, 1, $pjok],
        ]);

        Storage::disk('public')->put('logo-sekolah/sekolah.png', 'sekolah');
        app(PengaturanSekolahService::class)->simpan($this->superAdmin, [
            'nama_sekolah' => 'SMA Negeri 1 Lasalimu',
            'npsn' => '40201234',
            'jenjang' => Jenjang::Sma->value,
            'alamat' => 'Jl. Pendidikan No. 1',
            'logo' => 'logo-sekolah/sekolah.png',
            'kepala_sekolah_ptk_id' => $this->hafida->id,
            'tempat_tanda_tangan' => 'Lasalimu',
            'kop_instansi' => ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'],
        ]);
    }

    public function test_menyusun_kop_judul_tabel_legenda_dan_tanda_tangan(): void
    {
        $isi = app(DokumenRoster::class)->untuk($this->berlaku);

        $this->assertSame(['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'], $isi->kop['baris']);
        $this->assertSame(['SMA Negeri 1 Lasalimu', 'Jl. Pendidikan No. 1 · NPSN 40201234'], [$isi->kop['nama_sekolah'], $isi->kop['keterangan']]);
        $this->assertSame([null, Storage::disk('public')->path('logo-sekolah/sekolah.png')], [$isi->kop['logo_kiri'], $isi->kop['logo_kanan']]);
        $this->assertSame(['ROSTER PELAJARAN SEMESTER GANJIL TAHUN AJARAN 2026/2027', 'Berlaku mulai 30 November 2026'], [$isi->judul, $isi->subjudul]);
        $this->assertSame([['nama' => 'X', 'rombel' => ['X-A', 'X-B']]], $isi->tingkat);
        $this->assertSame(['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat'], array_column($isi->minggu, 'nama'));
        $this->assertSame([
            ['jenis' => 'pemisah', 'label' => 'Upacara', 'pukul' => '06.30–07.00'],
            ['jenis' => 'jam', 'jam' => 'I', 'pukul' => '07.00–07.45', 'sel' => [$this->petak(0, ['A3']), $this->petak(1)]],
            ['jenis' => 'jam', 'jam' => 'II', 'pukul' => '07.45–08.30', 'sel' => [$this->petak(0), $this->petak(1, ['A3'])]],
            ['jenis' => 'pemisah', 'label' => 'Istirahat', 'pukul' => '08.30–08.45'],
            ['jenis' => 'jam', 'jam' => 'III', 'pukul' => '08.45–09.30', 'sel' => [$this->petak(0), $this->petak(1)]],
        ], $isi->minggu[0]['baris']);
        $this->assertSame([$this->petak(0, kelompok: ['PJOK (7)'], mc: true), $this->petak(1)], $isi->minggu[1]['baris'][1]['sel'] ?? null);

        $this->assertSame(['A' => 'Matematika'], $isi->kodeMapel);
        $this->assertSame(['3' => 'Dra. Hafida, S.Pd.', '7' => 'Sari'], $isi->guru);
        $this->assertSame([
            'tempat' => 'Lasalimu',
            'tanggal' => '7 Desember 2026',
            'jabatan' => 'Kepala Sekolah',
            'nama' => 'Dra. Hafida, S.Pd.',
            'nip' => '197001011995122001',
        ], $isi->tandaTangan);
    }

    /**
     * Nomor guru adalah ptk.kode: sama di setiap sel dan tercantum sekali di
     * legenda, urut nomor (natural); hanya guru yang mengajar di versi itu.
     */
    public function test_nomor_guru_stabil_satu_nomor_untuk_satu_guru(): void
    {
        $darto = $this->guru('Darto', '12');
        $this->guru('Tanpa Jadwal', '1');
        $versi = $this->versi(null, [
            [Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $darto)],
            [Hari::Senin, 2, $this->penugasan($this->xb, MataPelajaran::factory()->create(['kode' => 'ENG', 'nama' => 'Bahasa Inggris']), $this->hafida)],
            [Hari::Rabu, 1, $this->penugasan($this->xa, MataPelajaran::factory()->create(['kode' => 'FIS', 'nama' => 'Fisika']), $this->hafida)],
        ]);

        $isi = app(DokumenRoster::class)->untuk($versi);

        $this->assertSame(['C12'], $isi->minggu[0]['baris'][1]['sel'][0]['pelajaran'] ?? null);
        $this->assertSame(['A3'], $isi->minggu[0]['baris'][2]['sel'][1]['pelajaran'] ?? null);
        $this->assertSame(['B3'], $isi->minggu[2]['baris'][1]['sel'][0]['pelajaran'] ?? null);
        $this->assertSame(['3' => 'Dra. Hafida, S.Pd.', '12' => 'Darto'], $isi->guru);
        $this->assertSame(['A' => 'Bahasa Inggris', 'B' => 'Fisika', 'C' => 'Matematika'], $isi->kodeMapel);
        $this->assertSame('DRAF · belum diterbitkan', $isi->subjudul);
    }

    /**
     * Cetak tegak: setiap mapel dalam versi (pelajaran rombel dan kelompok)
     * diberi kode huruf berurutan menurut urutan mapel yang diatur sekolah,
     * yang tanpa urutan di belakang urut nama; sel berisi kode huruf dan
     * nomor guru. Kelompok ditulis "kode mapel nomor (nomor guru)" di kolom
     * rombel yang siswanya ikut kelompok; nomornya tidak ditulis kalau
     * hanya ada satu kelompok untuk tingkat dan mapel itu di versi ini. Kolom tanpa Pilihan, jam ke- Romawi, pemisah
     * dengan label dan pukul terpisah.
     */
    public function test_cetak_tegak_kode_huruf_mengikuti_urutan_mapel_lalu_nama(): void
    {
        $pai = MataPelajaran::factory()->create(['kode' => 'PAI', 'nama' => 'Pendidikan Agama', 'urutan' => 1]);
        $bin = MataPelajaran::factory()->create(['kode' => 'BIN', 'nama' => 'Bahasa Indonesia', 'urutan' => 3]);
        $eng = MataPelajaran::factory()->create(['kode' => 'ENG', 'nama' => 'Bahasa Inggris']);
        $versi = $this->versi(null, [
            [Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)],
            [Hari::Senin, 2, $this->penugasan($this->xa, $bin, $this->hafida)],
            [Hari::Senin, 2, $this->penugasan($this->xb, $pai, $this->sari)],
            [Hari::Rabu, 1, $this->penugasan($this->xb, $eng, $this->hafida)],
            [Hari::Selasa, 1, KelompokMapelPilihan::query()->where('nama', 'PJOK 1')->sole()],
        ]);

        $isi = app(DokumenRoster::class)->untuk($versi);

        $this->assertSame([['nama' => 'X', 'rombel' => ['X-A', 'X-B']]], $isi->tingkat);
        $this->assertSame(['A' => 'Pendidikan Agama', 'B' => 'Bahasa Indonesia', 'C' => 'Bahasa Inggris', 'D' => 'Matematika'], $isi->kodeMapel);
        $this->assertSame(['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat'], array_column($isi->minggu, 'nama'));
        $this->assertSame([
            ['jenis' => 'pemisah', 'label' => 'Upacara', 'pukul' => '06.30–07.00'],
            ['jenis' => 'jam', 'jam' => 'I', 'pukul' => '07.00–07.45', 'sel' => [$this->petak(0, ['D3']), $this->petak(1)]],
            ['jenis' => 'jam', 'jam' => 'II', 'pukul' => '07.45–08.30', 'sel' => [$this->petak(0, ['B3']), $this->petak(1, ['A7'])]],
            ['jenis' => 'pemisah', 'label' => 'Istirahat', 'pukul' => '08.30–08.45'],
            ['jenis' => 'jam', 'jam' => 'III', 'pukul' => '08.45–09.30', 'sel' => [$this->petak(0), $this->petak(1)]],
        ], $isi->minggu[0]['baris'] ?? null);
        $this->assertSame([$this->petak(0, kelompok: ['PJOK (7)'], mc: true), $this->petak(1)], $isi->minggu[1]['baris'][1]['sel'] ?? null);
        $this->assertSame([$this->petak(0), $this->petak(1, ['C3'])], $isi->minggu[2]['baris'][1]['sel'] ?? null);
        $this->assertSame([['jenis' => 'kelompok', 'tingkat' => 0]], $isi->keterangan);
    }

    /**
     * Mapel berjenis Kegiatan tidak mendapat kode huruf: tercetak dengan
     * kode mapel SIMAS-nya ("P5"), tanpa nomor guru, dan sel yang sama di
     * kolom bersebelahan dan jam berurutan digabung (aturan PetakRoster).
     * Legenda mencantumkannya dengan kode itu, sesudah huruf pelajaran.
     * Kegiatan yang berbagi sel dengan pelajaran lain (bentrok) tercetak
     * dengan kode SIMAS dan nomor gurunya.
     */
    public function test_cetak_tegak_kegiatan_tanpa_nomor_guru_dan_digabung(): void
    {
        $p5 = MataPelajaran::factory()->create(['kode' => 'P5', 'nama' => 'Projek Penguatan Profil Pelajar Pancasila', 'jenis' => JenisMapel::Kegiatan, 'urutan' => 1]);
        $p5a = $this->penugasan($this->xa, $p5, $this->sari);
        $p5b = $this->penugasan($this->xb, $p5, $this->hafida);
        $versi = $this->versi(null, [
            [Hari::Rabu, 1, $p5a], [Hari::Rabu, 1, $p5b],
            [Hari::Rabu, 2, $p5a], [Hari::Rabu, 2, $p5b],
            [Hari::Rabu, 3, $p5a],
            [Hari::Kamis, 1, $p5a], [Hari::Kamis, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)],
        ]);

        $isi = app(DokumenRoster::class)->untuk($versi);
        $rabu = $isi->minggu[2]['baris'] ?? [];

        $this->assertSame([$this->petak(0, kegiatan: 'P5', lebar: 2, tinggi: 2)], $rabu[1]['sel'] ?? null);
        $this->assertSame([], $rabu[2]['sel'] ?? null);
        $this->assertSame([$this->petak(0, kegiatan: 'P5'), $this->petak(1)], $rabu[4]['sel'] ?? null);
        $this->assertSame([$this->petak(0, ['A3', 'P5 7']), $this->petak(1)], $isi->minggu[3]['baris'][1]['sel'] ?? null);
        $this->assertSame(['A' => 'Matematika', 'P5' => 'Projek Penguatan Profil Pelajar Pancasila'], $isi->kodeMapel);
        $this->assertSame([['jenis' => 'kegiatan', 'tingkat' => 0]], $isi->keterangan);
    }

    /**
     * Huruf pelajaran melewati huruf yang sudah dipakai kode Kegiatan:
     * Kegiatan berkode "A" membuat pelajaran pertama berhuruf "B", supaya
     * legenda tidak bertabrakan.
     */
    public function test_huruf_pelajaran_melewati_kode_kegiatan(): void
    {
        $kegiatan = MataPelajaran::factory()->create(['kode' => 'A', 'nama' => 'Apel Literasi', 'jenis' => JenisMapel::Kegiatan]);
        $versi = $this->versi(null, [
            [Hari::Senin, 1, $this->penugasan($this->xa, $kegiatan, $this->sari)],
            [Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->hafida)],
        ]);

        $isi = app(DokumenRoster::class)->untuk($versi);

        $this->assertSame([$this->petak(0, kegiatan: 'A'), $this->petak(1, ['B3'])], $isi->minggu[0]['baris'][1]['sel'] ?? null);
        $this->assertSame(['B' => 'Matematika', 'A' => 'Apel Literasi'], $isi->kodeMapel);
    }

    public function test_guru_tanpa_kode_membuat_cetak_ditolak_dengan_namanya(): void
    {
        $versi = $this->versi(null, [
            [Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->guru('Darto', null))],
            [Hari::Senin, 2, $this->penugasan($this->xb, $this->mtk, $this->guru('Ani', null))],
        ]);

        $this->expectException(PelanggaranAturanAkademik::class);
        $this->expectExceptionMessage('Guru berikut belum punya kode (nomor guru): Ani dan Darto. Isi kodenya di halaman Guru dan Staf.');

        app(DokumenRoster::class)->untuk($versi);
    }

    /**
     * Pengaturan cetak yang belum lengkap menolak cetak dengan pesan yang
     * menunjuk Pengaturan Sekolah.
     */
    public function test_kepala_sekolah_belum_diatur_atau_tidak_aktif_membuat_cetak_ditolak(): void
    {
        Ptk::query()->whereKey($this->hafida->id)->update(['status' => StatusPtk::Pensiun->value, 'tanggal_keluar' => '2026-11-30']);

        $this->assertDitolak('Kepala sekolah yang tersimpan sudah tidak aktif. Pilih kepala sekolah baru di Pengaturan Sekolah.');

        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->kepala_sekolah_ptk_id = null;
        $pengaturan->save();

        $this->assertDitolak('Kepala sekolah belum diatur. Pilih kepala sekolah di Pengaturan Sekolah.');
    }

    /**
     * Kepala sekolah tersimpan yang kini tendik tetap boleh dicetak selama
     * PTK-nya aktif: syarat guru hanya berlaku saat memilih yang baru.
     */
    public function test_kepala_sekolah_tersimpan_tendik_aktif_tetap_bisa_dicetak(): void
    {
        Ptk::query()->whereKey($this->hafida->id)->update(['jenis_ptk' => JenisPtk::Tendik->value]);

        try {
            $isi = app(DokumenRoster::class)->untuk($this->berlaku);
        } catch (PelanggaranAturanAkademik $exception) {
            $this->fail("Cetak ditolak: {$exception->getMessage()}");
        }

        $this->assertSame(['jabatan' => 'Kepala Sekolah', 'nama' => 'Dra. Hafida, S.Pd.'], ['jabatan' => $isi->tandaTangan['jabatan'], 'nama' => $isi->tandaTangan['nama']]);
    }

    public function test_tempat_tanda_tangan_kosong_membuat_cetak_ditolak(): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->tempat_tanda_tangan = null;
        $pengaturan->save();

        $this->assertDitolak('Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah.');

        $pengaturan->tempat_tanda_tangan = '   ';
        $pengaturan->save();

        $this->assertDitolak('Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah.');
    }

    private function assertDitolak(string $pesan): void
    {
        try {
            app(DokumenRoster::class)->untuk($this->berlaku);
            $this->fail("Cetak diterima, padahal seharusnya: {$pesan}");
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    /**
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function versi(?string $berlakuMulai, array $isi): VersiRoster
    {
        $versi = ($berlakuMulai === null ? VersiRoster::factory() : VersiRoster::factory()->terbit($berlakuMulai))->create(['semester_id' => $this->ganjil->id]);

        foreach ($isi as [$hari, $jamKe, $sumber]) {
            EntriRoster::query()->create([
                'versi_roster_id' => $versi->id,
                'hari' => $hari,
                'jam_ke' => $jamKe,
                'penugasan_mengajar_id' => $sumber instanceof PenugasanMengajar ? $sumber->id : null,
                'kelompok_mapel_pilihan_id' => $sumber instanceof KelompokMapelPilihan ? $sumber->id : null,
            ]);
        }

        return $versi;
    }

    private function penugasan(Rombel $rombel, MataPelajaran $mapel, Ptk $ptk): PenugasanMengajar
    {
        $ada = PenugasanMengajar::query()
            ->where(['semester_id' => $this->ganjil->id, 'rombel_id' => $rombel->id, 'mata_pelajaran_id' => $mapel->id, 'ptk_id' => $ptk->id])
            ->first();

        return $ada ?? PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => 2,
        ]);
    }

    /**
     * Petak satu kolom kelas X (tingkat 0).
     *
     * @param  list<string>  $pelajaran
     * @param  list<string>  $kelompok
     * @return array{kolom: int, lebar: int, tinggi: int, tingkat: int, pelajaran: list<string>, kelompok: list<string>, mc: bool, kegiatan: ?string}
     */
    private function petak(int $kolom, array $pelajaran = [], array $kelompok = [], bool $mc = false, ?string $kegiatan = null, int $lebar = 1, int $tinggi = 1): array
    {
        return ['kolom' => $kolom, 'lebar' => $lebar, 'tinggi' => $tinggi, 'tingkat' => 0, 'pelajaran' => $pelajaran, 'kelompok' => $kelompok, 'mc' => $mc, 'kegiatan' => $kegiatan];
    }

    /**
     * @param  array<string, mixed>  $atribut
     */
    private function guru(string $nama, ?string $kode, array $atribut = []): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama]))->create(['kode' => $kode, ...$atribut]);
    }
}
