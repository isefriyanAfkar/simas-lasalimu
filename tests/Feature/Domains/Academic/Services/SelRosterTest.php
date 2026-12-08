<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\JadwalPelajaran;
use App\Domains\Academic\Services\KekuranganJam;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\PilihanSel;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Jenjang;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Aturan sel roster untuk kisi penyusun: pilihan per sel (pilihanSel),
 * penolakan bentrok saat mengisi, blok jam (aturBlok), panel belum
 * terjadwal, dan pesan yang bisa dibaca saat isi jam sudah dihapus orang
 * lain. Hari ini Senin 7 Desember 2026 pukul 06.30 WIB, di dalam Ganjil
 * 2026/2027. Senin sampai Jumat memakai pola Reguler: jam ke-1 sampai ke-4,
 * istirahat, lalu jam ke-5 dan ke-6. Sabtu dan Minggu tanpa pola.
 */
class SelRosterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string ACUAN = '2026-12-07';

    private User $operator;

    private Semester $ganjil;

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
        $tahunAjaran = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate(User::factory()->superAdmin()->create(), $tahunAjaran);
        $this->ganjil = $tahunAjaran->semester()->where('jenis', 'ganjil')->sole();
        $this->xa = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'A']);
        $this->xb = app(RombelService::class)->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => 10, 'penanda' => 'B']);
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

    public function test_guru_yang_sudah_mengajar_di_rombel_lain_tidak_tersedia_dengan_alasan(): void
    {
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 4);
        $engXa = $this->penugasan($this->xa, $this->eng, $this->darto);
        $draf = $this->draf([[Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->hafida)], [Hari::Selasa, 1, $mtkXa]]);

        $pilihan = $this->ringkas($this->service()->pilihanSel($draf, Hari::Senin, 1, $this->xa));

        $this->assertSame([
            ['X-A Bahasa Inggris (Darto)', 0, 2, []],
            ['X-A Matematika (Hafida)', 1, 4, ['Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.']],
        ], $pilihan);
    }

    public function test_mapel_kedua_di_rombel_tidak_tersedia_tetapi_team_teaching_tersedia(): void
    {
        $this->penugasan($this->xa, $this->eng, $this->darto);
        $this->penugasan($this->xa, $this->mtk, $this->sari);
        $draf = $this->draf([[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)]]);

        $pilihan = $this->ringkas($this->service()->pilihanSel($draf, Hari::Senin, 1, $this->xa));

        $this->assertSame([
            ['X-A Bahasa Inggris (Darto)', 0, 2, ['X-A mendapat dua pelajaran sekaligus, Bahasa Inggris dan Matematika.']],
            ['X-A Matematika (Hafida)', 1, 2, ['Sudah ada di jam ini.']],
            ['X-A Matematika (Sari)', 0, 2, []],
        ], $pilihan);
    }

    public function test_rombel_yang_siswanya_di_kelompok_tidak_bisa_diisi_pelajaran_rombel_dan_sebaliknya(): void
    {
        $budi = $this->siswa('Budi', $this->xa);
        $pjok1 = $this->kelompok('PJOK 1', $this->sari, anggota: [$budi]);
        $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $draf = $this->draf([[Hari::Senin, 1, $pjok1], [Hari::Senin, 2, $this->penugasan($this->xb, $this->eng, $this->darto)]]);

        $this->assertSame(
            [['X-A Matematika (Hafida)', 0, 2, ['1 siswa ada di X-A Matematika dan kelompok PJOK 1 (–) · PJOK 1 sekaligus (Budi).']]],
            $this->ringkas($this->service()->pilihanSel($draf, Hari::Senin, 1, $this->xa)),
        );

        $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 3, PenugasanMengajar::query()->where('rombel_id', $this->xa->id)->sole());

        $this->assertSame(
            [['kelompok PJOK 1 (–) · PJOK 1 (Sari)', 1, 2, ['1 siswa ada di X-A Matematika dan kelompok PJOK 1 (–) · PJOK 1 sekaligus (Budi).']]],
            $this->ringkas($this->service()->pilihanSel($draf, Hari::Senin, 3, Tingkat::X)),
        );
    }

    public function test_satu_slot_bisa_memuat_tiga_kelompok_yang_tidak_berbagi_guru_dan_siswa(): void
    {
        $bio = MataPelajaran::factory()->pilihan()->create(['kode' => 'BIO', 'nama' => 'Biologi']);
        $fis = MataPelajaran::factory()->pilihan()->create(['kode' => 'FIS', 'nama' => 'Fisika']);
        $jer1 = $this->kelompok('JER 1', $this->sari, anggota: [$this->siswa('Ani', $this->xa)]);
        $bio2 = $this->kelompok('BIO 2', $this->hafida, anggota: [$this->siswa('Budi', $this->xa)], mapel: $bio);
        $fisika = $this->kelompok('FIS', $this->darto, anggota: [$this->siswa('Citra', $this->xb)], mapel: $fis);
        $draf = $this->draf([[Hari::Rabu, 1, $jer1], [Hari::Rabu, 1, $bio2]]);

        $pilihan = $this->ringkas($this->service()->pilihanSel($draf, Hari::Rabu, 1, Tingkat::X));
        $this->service()->aturEntri($this->operator, $draf, Hari::Rabu, 1, $fisika);

        $this->assertSame([
            ['kelompok BIO 1 (–) · BIO 2 (Hafida)', 1, 2, ['Sudah ada di jam ini.']],
            ['kelompok FIS 1 (–) · FIS (Darto)', 0, 2, []],
            ['kelompok PJOK 1 (–) · JER 1 (Sari)', 1, 2, ['Sudah ada di jam ini.']],
        ], $pilihan);
        $this->assertSame(3, EntriRoster::query()->where('versi_roster_id', $draf->id)->where('hari', Hari::Rabu->value)->where('jam_ke', 1)->count());
    }

    public function test_alasan_pilihan_sama_dengan_galat_terbit(): void
    {
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $draf = $this->draf([[Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->hafida)]]);
        EntriRoster::query()->create(['versi_roster_id' => $draf->id, 'hari' => Hari::Senin, 'jam_ke' => 2, 'penugasan_mengajar_id' => $mtkXa->id]);
        EntriRoster::query()->create(['versi_roster_id' => $draf->id, 'hari' => Hari::Senin, 'jam_ke' => 2, 'penugasan_mengajar_id' => PenugasanMengajar::query()->where('rombel_id', $this->xb->id)->sole()->id]);

        $alasan = $this->ringkas($this->service()->pilihanSel($draf, Hari::Senin, 1, $this->xa))[0][3];

        try {
            $this->service()->terbitkan($this->operator, $draf, ['berlaku_mulai' => '2026-12-14', 'konfirmasi' => true]);
            $this->fail('Draf bentrok terbit.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Senin jam ke-2: '.$alasan[0]], $exception->errors()['entri'] ?? $exception->errors());
        }
    }

    public function test_mengisi_jam_yang_membuat_bentrok_ditolak(): void
    {
        $draf = $this->draf([[Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->hafida)]]);

        $this->assertValidasi('sumber', ['Senin jam ke-1: Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.'], fn () => $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)));
        $this->assertSame(1, EntriRoster::query()->count());
    }

    public function test_bentrok_lama_dari_salinan_tidak_menghalangi_isian_lain(): void
    {
        $mtkXb = $this->penugasan($this->xb, $this->mtk, $this->hafida);
        $draf = $this->draf([[Hari::Senin, 1, $mtkXb]]);
        EntriRoster::query()->create(['versi_roster_id' => $draf->id, 'hari' => Hari::Senin, 'jam_ke' => 1, 'penugasan_mengajar_id' => $this->penugasan($this->xb, $this->eng, $this->darto)->id]);

        $this->service()->aturEntri($this->operator, $draf, Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->sari));

        $this->assertSame(3, EntriRoster::query()->count());
    }

    public function test_blok_tiga_jam_melangkahi_istirahat_dan_dicatat_sekali(): void
    {
        $draf = $this->draf([]);
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 4);

        $entri = $this->service()->aturBlok($this->operator, $draf, Hari::Senin, '3', '3', $mtkXa, self::ACUAN);

        $this->assertSame([3, 4, 5], array_map(fn (EntriRoster $satu): int => $satu->jam_ke, $entri));
        $this->assertSame([[1, 3, $mtkXa->id], [1, 4, $mtkXa->id], [1, 5, $mtkXa->id]], $this->isi($draf));
        $log = Activity::query()->where('event', AksiAkademik::RosterJamDiisi->value)->sole();
        $this->assertSame(['hari' => 'Senin', 'jam_ke' => '3 sampai 5', 'isi' => 'X-A Matematika (Hafida)'], $log->attribute_changes?->get('attributes'));
    }

    public function test_blok_gagal_seluruhnya_kalau_satu_jam_bentrok(): void
    {
        $draf = $this->draf([[Hari::Senin, 5, $this->penugasan($this->xb, $this->mtk, $this->hafida)]]);

        $this->assertValidasi('sumber', ['Senin jam ke-5: Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.'], fn () => $this->service()->aturBlok($this->operator, $draf, Hari::Senin, 3, 3, $this->penugasan($this->xa, $this->mtk, $this->hafida), self::ACUAN));
        $this->assertSame(1, EntriRoster::query()->count());
    }

    public function test_blok_tidak_boleh_melewati_jam_terakhir_hari_itu(): void
    {
        $draf = $this->draf([]);
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);

        $this->assertValidasi('jam_ke', ['Senin hanya punya 6 jam pelajaran. Blok 3 jam mulai jam ke-5 melewatinya.'], fn () => $this->service()->aturBlok($this->operator, $draf, Hari::Senin, 5, 3, $mtkXa, self::ACUAN));
        $this->assertValidasi('jam_ke', ['Sabtu tidak punya jam pelajaran pada jadwal jam yang dipakai.'], fn () => $this->service()->aturBlok($this->operator, $draf, Hari::Sabtu, 1, 1, $mtkXa, self::ACUAN));
        $this->assertValidasi('jumlah', ['Jumlah jam berurutan harus 1 sampai 4.'], fn () => $this->service()->aturBlok($this->operator, $draf, Hari::Senin, 1, 5, $mtkXa, self::ACUAN));
        $this->assertSame(0, EntriRoster::query()->count());
    }

    public function test_belum_terjadwal_memuat_penugasan_dan_kelompok_yang_jamnya_kurang(): void
    {
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida, jp: 4);
        $engXa = $this->penugasan($this->xa, $this->eng, $this->darto, jp: 1);
        $this->penugasan($this->xb, $this->mtk, $this->sari, jp: 2);
        $this->kelompok('PJOK 1', $this->sari, jp: 2);
        $draf = $this->draf([[Hari::Senin, 1, $mtkXa], [Hari::Senin, 2, $mtkXa], [Hari::Selasa, 1, $mtkXa], [Hari::Selasa, 2, $engXa]]);

        $this->assertSame([
            ['X-A', 'X-A Matematika (Hafida) 3 dari 4 jam'],
            ['X-B', 'X-B Matematika (Sari) 0 dari 2 jam'],
            ['Pilihan X', 'kelompok PJOK 1 (–) · PJOK 1 (Sari) 0 dari 2 jam'],
        ], array_map(fn (KekuranganJam $satu): array => [$satu->kelompok, $satu->teks()], $this->service()->belumTerjadwal($draf)));
    }

    public function test_mengosongkan_jam_yang_sudah_dihapus_pengguna_lain_memberi_pesan(): void
    {
        $draf = $this->draf([[Hari::Senin, 1, $this->penugasan($this->xa, $this->mtk, $this->hafida)]]);
        $entri = EntriRoster::query()->sole();
        EntriRoster::query()->whereKey($entri->id)->delete();

        $this->assertPelanggaran('Isi jam ini sudah dihapus atau diubah pengguna lain. Muat ulang kisi.', fn () => $this->service()->hapusEntri($this->operator, $entri));

        $entriLain = $this->draf([[Hari::Senin, 1, $this->penugasan($this->xb, $this->mtk, $this->hafida)]], hapusDrafLama: $draf);
        $entri = EntriRoster::query()->sole();
        $this->service()->hapusDraf($this->operator, $entriLain);

        $this->assertPelanggaran('Isi jam ini sudah dihapus atau diubah pengguna lain. Muat ulang kisi.', fn () => $this->service()->hapusEntri($this->operator, $entri));
    }

    public function test_draf_semester_dibaca_lewat_service(): void
    {
        $this->assertNull($this->service()->draf($this->ganjil));

        $draf = $this->draf([]);

        $this->assertTrue($this->service()->draf($this->ganjil)?->is($draf));
    }

    public function test_kolom_kisi_per_tingkat_dengan_kolom_pilihan_kalau_tingkat_itu_punya_kelompok(): void
    {
        app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => 11, 'penanda' => 'A']);
        $this->kelompok('PJOK 1', $this->sari);

        $this->assertSame([
            ['X', ['X-A', 'X-B'], true],
            ['XI', ['XI-A'], false],
        ], array_map(fn (array $kolom): array => [
            $kolom['tingkat']->label(),
            array_map(fn (Rombel $rombel): string => $rombel->nama, $kolom['rombel']),
            $kolom['pilihan'],
        ], $this->service()->kolomKisi($this->ganjil)));
    }

    /**
     * Bentrok lama (dari salinan) ditandai pada setiap kolom yang terlibat,
     * dengan pesan yang sama dengan galat terbit tanpa awalan.
     */
    public function test_bentrok_sel_menandai_kolom_yang_terlibat_dengan_alasan(): void
    {
        $budi = $this->siswa('Budi', $this->xa);
        $pjok1 = $this->kelompok('PJOK 1', $this->sari, anggota: [$budi]);
        $mtkXa = $this->penugasan($this->xa, $this->mtk, $this->hafida);
        $draf = $this->draf([[Hari::Senin, 3, $mtkXa]]);

        foreach ([[1, $mtkXa], [1, $this->penugasan($this->xb, $this->mtk, $this->hafida)], [2, $pjok1], [2, $this->penugasan($this->xa, $this->eng, $this->darto)]] as [$jamKe, $sumber]) {
            EntriRoster::query()->create([
                'versi_roster_id' => $draf->id,
                'hari' => Hari::Senin,
                'jam_ke' => $jamKe,
                'penugasan_mengajar_id' => $sumber instanceof PenugasanMengajar ? $sumber->id : null,
                'kelompok_mapel_pilihan_id' => $sumber instanceof KelompokMapelPilihan ? $sumber->id : null,
            ]);
        }

        $guru = ['Hafida mengajar X-A Matematika dan X-B Matematika sekaligus.'];
        $siswa = ['1 siswa ada di X-A Bahasa Inggris dan kelompok PJOK 1 (–) · PJOK 1 sekaligus (Budi).'];
        $bentrok = $this->service()->bentrokSel(app(JadwalPelajaran::class)->versi($draf));
        ksort($bentrok);
        $harapan = [
            RosterService::kunciSel(Hari::Senin, 1, $this->xa) => $guru,
            RosterService::kunciSel(Hari::Senin, 1, $this->xb) => $guru,
            RosterService::kunciSel(Hari::Senin, 2, $this->xa) => $siswa,
            RosterService::kunciSel(Hari::Senin, 2, Tingkat::X) => $siswa,
        ];
        ksort($harapan);

        $this->assertSame($harapan, $bentrok);
    }

    /**
     * @param  list<PilihanSel>  $pilihan
     * @return list<array{string, int, int, list<string>}>
     */
    private function ringkas(array $pilihan): array
    {
        return array_map(fn (PilihanSel $satu): array => [$satu->label, $satu->terisi, $satu->jp, $satu->alasan], $pilihan);
    }

    /**
     * Draf Ganjil, diisi lewat aturEntri.
     *
     * @param  list<array{Hari, int, PenugasanMengajar|KelompokMapelPilihan}>  $isi
     */
    private function draf(array $isi, ?VersiRoster $hapusDrafLama = null): VersiRoster
    {
        if ($hapusDrafLama !== null) {
            $this->service()->hapusDraf($this->operator, $hapusDrafLama);
        }

        $draf = $this->service()->buatDraf($this->operator, $this->ganjil);

        foreach ($isi as [$hari, $jamKe, $sumber]) {
            $this->service()->aturEntri($this->operator, $draf, $hari, $jamKe, $sumber);
        }

        return $draf;
    }

    /**
     * @return list<array{int, int, int|null}>
     */
    private function isi(VersiRoster $versi): array
    {
        return EntriRoster::query()->where('versi_roster_id', $versi->id)->orderBy('hari')->orderBy('jam_ke')->get()
            ->map(fn (EntriRoster $entri): array => [$entri->hari->value, $entri->jam_ke, $entri->penugasan_mengajar_id])
            ->all();
    }

    /**
     * @param  list<string>  $pesan
     */
    private function assertValidasi(string $field, array $pesan, Closure $operasi): void
    {
        try {
            $operasi();
            $this->fail('Tidak ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame($pesan, $exception->errors()[$field] ?? null);
        }
    }

    private function assertPelanggaran(string $pesan, Closure $operasi): void
    {
        try {
            $operasi();
            $this->fail('Tidak ditolak.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    private function penugasan(Rombel $rombel, MataPelajaran $mapel, Ptk $ptk, int $jp = 2): PenugasanMengajar
    {
        return PenugasanMengajar::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $ptk->id,
            'jp' => $jp,
        ]);
    }

    /**
     * @param  list<Siswa>  $anggota
     */
    private function kelompok(string $nama, Ptk $ptk, int $jp = 2, array $anggota = [], ?MataPelajaran $mapel = null): KelompokMapelPilihan
    {
        $kelompok = KelompokMapelPilihan::factory()->create([
            'semester_id' => $this->ganjil->id,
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

    private function service(): RosterService
    {
        return app(RosterService::class);
    }
}
