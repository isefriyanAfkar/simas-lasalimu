<?php

namespace Tests\Feature\Filament\Guru;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Services\SkorsingService;
use App\Domains\People\Models\Siswa;
use App\Filament\Guru\Pages\HariIni;
use App\Filament\Guru\Pages\IsiJurnal;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Halaman Isi jurnal di panel guru, dengan jadwal contoh
 * JadwalMengajarContoh (Senin 7 Desember 2026, 07.10): Hafida mengisi
 * jurnal X-A Matematika jam ke-1–2. Batas foto 15 MB berlaku sama di tiga
 * tempat (sebelum unggah, unggahan sementara Livewire, PemrosesFoto),
 * dengan pesan yang sama.
 */
class IsiJurnalPageTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private const string PESAN_BESAR = 'Foto terlalu besar. Batasnya 15 MB.';

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('id');
        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        Filament::setCurrentPanel('guru');

        foreach ([$this->andi, $this->budi] as $siswa) {
            PresensiHarian::factory()->create([
                'kelompok' => KelompokPresensi::Siswa, 'siswa_id' => $siswa->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Hadir,
                'jam_masuk' => '06:50:00', 'menit_terlambat' => 0, 'sumber' => SumberPresensi::Scan, 'rombel_id' => $this->xa->id,
            ]);
        }

        $this->actingAs($this->hafida->user);
    }

    public function test_menampilkan_blok_peserta_penanda_dan_ringkasan(): void
    {
        $this->halaman()
            ->assertSee('X-A · Matematika')
            ->assertSee('Jam ke-1–2 · 07.00–08.30')
            ->assertSeeInOrder(['Citra', 'Belum tercatat masuk gerbang, mohon dicek', 'Andi', 'Budi'])
            ->assertDontSee('Dodi')
            ->assertSee('3 hadir · 0 tidak')
            ->assertSeeHtml('value="dispensasi"')
            ->set('kehadiran.'.$this->budi->id, 'tidak_hadir')
            ->assertSee('2 hadir · 1 tidak');
    }

    public function test_menyimpan_jurnal_lewat_form_lalu_kembali_ke_hari_ini(): void
    {
        $this->halaman()
            ->set('materi', 'Persamaan kuadrat')
            ->set('kehadiran.'.$this->budi->id, 'izin')
            ->upload('foto', [$this->fotoContoh()])
            ->call('simpan')
            ->assertHasNoErrors()
            ->assertNotified('Jurnal tersimpan.')
            ->assertRedirect(HariIni::getUrl());

        $jurnal = PertemuanKelas::query()->sole();
        $this->assertSame('Persamaan kuadrat', $jurnal->materi);
        $this->assertSame('izin', KehadiranKelas::query()->where('siswa_id', $this->budi->id)->sole()->status->value);
        $this->assertNotNull($jurnal->foto_bukti);
    }

    public function test_kartu_peserta_yang_dipindai_ditandai_hadir(): void
    {
        KartuPresensi::factory()->create(['siswa_id' => $this->budi->id, 'kode' => '1000000001']);

        $this->halaman()
            ->set('kehadiran.'.$this->budi->id, 'tidak_hadir')
            ->call('pindaiKartu', "1000000001\r\n")
            ->assertReturned($this->budi->id)
            ->assertSet('kehadiran.'.$this->budi->id, 'hadir')
            ->assertNotified('Budi ditandai hadir.')
            ->assertSee('3 hadir · 0 tidak');
    }

    public function test_kartu_di_luar_pertemuan_ditolak_dan_isian_tidak_berubah(): void
    {
        KartuPresensi::factory()->create(['siswa_id' => $this->eka->id, 'kode' => '1000000005']);

        $this->halaman()
            ->set('kehadiran.'.$this->budi->id, 'tidak_hadir')
            ->call('pindaiKartu', '1000000005')
            ->assertReturned(null)
            ->assertSet('kehadiran.'.$this->budi->id, 'tidak_hadir')
            ->assertNotSet('kehadiran.'.$this->eka->id, 'hadir')
            ->assertNotified('Kartu Eka bukan untuk peserta pertemuan ini.');
    }

    public function test_siswa_diskors_tampil_skorsing_tanpa_pilihan_dan_tidak_dihitung_di_ringkasan(): void
    {
        $this->diskorsi($this->andi);

        $this->halaman()
            ->assertSet('kehadiran.'.$this->andi->id, 'skorsing')
            ->assertSeeInOrder(['Andi', 'Sedang diskors', 'Skorsing'])
            ->assertDontSeeHtml('data-siswa="'.$this->andi->id.'"')
            ->assertDontSeeHtml('wire:model="kehadiran.'.$this->andi->id.'"')
            ->assertSeeHtml('data-siswa="'.$this->budi->id.'"')
            ->assertSee('2 hadir · 0 tidak · 1 skorsing')
            ->set('kehadiran.'.$this->budi->id, 'tidak_hadir')
            ->assertSee('1 hadir · 1 tidak · 1 skorsing');
    }

    public function test_jurnal_dengan_siswa_diskors_tersimpan_dan_siswa_itu_tetap_skorsing(): void
    {
        $this->diskorsi($this->andi);

        $this->halaman()
            ->set('materi', 'Persamaan kuadrat')
            ->upload('foto', [$this->fotoContoh()])
            ->call('simpan')
            ->assertHasNoErrors()
            ->assertRedirect(HariIni::getUrl());

        $andi = KehadiranKelas::query()->where('siswa_id', $this->andi->id)->sole();
        $this->assertSame(['skorsing', 'skorsing'], [$andi->status->value, $andi->asal_status->value]);
        $this->halaman()->assertSet('kehadiran.'.$this->andi->id, 'skorsing');
    }

    /**
     * Form dibuka saat Andi diskors, lalu BK membatalkan skorsingnya sebelum
     * guru menyimpan: simpan tetap berhasil, pilihan guru untuk Budi
     * tersimpan, dan Andi (yang kirimannya "skorsing" diabaikan) memakai
     * status awal dari gerbang, yaitu hadir.
     */
    public function test_skorsing_dibatalkan_saat_form_terbuka_simpan_berhasil_dan_siswa_lain_tersimpan(): void
    {
        $skorsing = $this->diskorsi($this->andi);
        $halaman = $this->halaman()
            ->assertSet('kehadiran.'.$this->andi->id, 'skorsing')
            ->set('materi', 'Persamaan kuadrat')
            ->set('kehadiran.'.$this->budi->id, 'sakit')
            ->upload('foto', [$this->fotoContoh()]);

        app(SkorsingService::class)->batal($this->akunGuruBk(), $skorsing, 'Salah catat');

        $halaman->call('simpan')
            ->assertHasNoErrors()
            ->assertNotified('Jurnal tersimpan.')
            ->assertRedirect(HariIni::getUrl());

        $baris = KehadiranKelas::query()->orderBy('siswa_id')->get()->keyBy('siswa_id');
        $this->assertSame(['hadir', 'guru'], [$baris[$this->andi->id]->status->value, $baris[$this->andi->id]->asal_status->value]);
        $this->assertSame('sakit', $baris[$this->budi->id]->status->value);
    }

    /**
     * Sama, tetapi jurnal jam itu sudah tersimpan lebih dulu saat Andi masih
     * diskors (barisnya skorsing); sesudah dibatalkan, simpan dari form lama
     * tetap berhasil dan Andi kembali ke status awal (hadir).
     */
    public function test_skorsing_dibatalkan_saat_form_terbuka_pada_jurnal_yang_sudah_ada(): void
    {
        $skorsing = $this->diskorsi($this->andi);
        $this->halaman()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()])->call('simpan')->assertHasNoErrors();
        $this->assertSame('skorsing', KehadiranKelas::query()->where('siswa_id', $this->andi->id)->sole()->status->value);
        $halaman = $this->halaman()
            ->assertSet('kehadiran.'.$this->andi->id, 'skorsing')
            ->set('kehadiran.'.$this->budi->id, 'izin');

        app(SkorsingService::class)->batal($this->akunGuruBk(), $skorsing, 'Salah catat');

        $halaman->call('simpan')->assertHasNoErrors()->assertNotified('Jurnal tersimpan.');

        $baris = KehadiranKelas::query()->get()->keyBy('siswa_id');
        $this->assertSame('hadir', $baris[$this->andi->id]->status->value);
        $this->assertSame('izin', $baris[$this->budi->id]->status->value);
    }

    public function test_kartu_siswa_diskors_tidak_menandainya_hadir(): void
    {
        $this->diskorsi($this->andi);
        KartuPresensi::factory()->create(['siswa_id' => $this->andi->id, 'kode' => '1000000009']);

        $this->halaman()
            ->call('pindaiKartu', '1000000009')
            ->assertReturned(null)
            ->assertSet('kehadiran.'.$this->andi->id, 'skorsing')
            ->assertNotified('Andi sedang diskors, tidak ditandai hadir.');
    }

    public function test_galat_field_tampil_di_isiannya(): void
    {
        $this->halaman()
            ->call('simpan')
            ->assertHasErrors(['materi' => 'Tulis materi yang diajarkan.']);

        $this->halaman()
            ->set('materi', 'Persamaan kuadrat')
            ->call('simpan')
            ->assertHasErrors(['foto' => 'Lampirkan foto bukti mengajar.'])
            ->assertSee('Lampirkan foto bukti mengajar.');

        $this->halaman()
            ->set('status', 'tidak_terlaksana')
            ->call('simpan')
            ->assertHasErrors(['alasan' => 'Pilih alasan pertemuan tidak terlaksana.']);

        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_tidak_terlaksana_disimpan_dengan_alasan(): void
    {
        $this->halaman()
            ->set('status', 'tidak_terlaksana')
            ->set('alasan', 'lainnya')
            ->set('keteranganAlasan', 'Banjir di jalan')
            ->call('simpan')
            ->assertHasNoErrors();

        $jurnal = PertemuanKelas::query()->sole();
        $this->assertSame(['tidak_terlaksana', 'lainnya', 'Banjir di jalan'], [$jurnal->status->value, $jurnal->alasan?->value, $jurnal->keterangan_alasan]);
    }

    public function test_foto_lebih_dari_15_mb_ditolak_sebelum_diunggah_dengan_pesan_yang_sama(): void
    {
        $this->halaman()
            ->upload('foto', [UploadedFile::fake()->create('besar.jpg', 16 * 1024, 'image/jpeg')])
            ->assertHasErrors(['foto' => self::PESAN_BESAR])
            ->assertSet('foto', null);
    }

    public function test_foto_lebih_dari_15_mb_tidak_pernah_diberi_tautan_unggah(): void
    {
        $this->halaman()
            ->call('_startUpload', 'foto', [['name' => 'besar.jpg', 'size' => 15 * 1024 * 1024 + 1, 'type' => 'image/jpeg']], false)
            ->assertHasErrors(['foto' => self::PESAN_BESAR])
            ->assertDispatched('upload:errored')
            ->assertNotDispatched('upload:generatedSignedUrl');

        $this->halaman()
            ->call('_startUpload', 'foto', [['name' => 'pas.jpg', 'size' => 15 * 1024 * 1024, 'type' => 'image/jpeg']], false)
            ->assertHasNoErrors('foto')
            ->assertDispatched('upload:generatedSignedUrl');
    }

    public function test_batas_unggahan_sementara_livewire_sama_dengan_15_mb(): void
    {
        $this->halaman()
            ->upload('foto', [UploadedFile::fake()->create('besar.jpg', 13 * 1024, 'image/jpeg')])
            ->assertHasNoErrors('foto');

        $this->assertSame(['required', 'file', 'max:15360'], config('livewire.temporary_file_upload.rules'));
    }

    public function test_unggahan_yang_ditolak_server_memakai_pesan_ukuran_dan_sambungan_putus_punya_pesannya_sendiri(): void
    {
        $this->halaman()
            ->call('_uploadErrored', 'foto', json_encode(['errors' => ['files.0' => ['The files.0 failed to upload.']]]), false)
            ->assertHasErrors(['foto' => self::PESAN_BESAR]);

        $this->halaman()
            ->call('_uploadErrored', 'foto', null, false)
            ->assertHasErrors(['foto' => 'Foto gagal terkirim. Periksa sambungan internet, lalu pilih foto lagi.']);
    }

    public function test_tombol_ambil_foto_dan_pilih_dari_galeri_mengisi_properti_foto_yang_sama(): void
    {
        $halaman = $this->halaman();
        $html = $halaman->html();

        $this->assertSame(1, preg_match_all('#<input[^>]*type="file"[^>]*capture="environment"[^>]*>#', $html, $kamera));
        $this->assertSame(2, preg_match_all('#<input[^>]*type="file"[^>]*>#', $html, $semua));
        foreach ($semua[0] as $input) {
            $this->assertStringContainsString('wire:model="foto"', $input);
            $this->assertStringContainsString('accept="image/jpeg,image/png,image/webp"', $input);
        }
        $halaman->assertSeeInOrder(['Ambil foto', 'atau pilih dari galeri', 'Kamera tidak terbuka? Pakai pilih dari galeri.']);

        $halaman->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()])->call('simpan')->assertHasNoErrors();
        $this->assertNotNull(PertemuanKelas::query()->sole()->foto_bukti);
    }

    /**
     * Unggahan yang macet karena sambungan putus dibatalkan oleh skrip
     * (jurnalGuru), karena server tidak terjangkau untuk mengakhirinya.
     * Karena itu penanda "Mengunggah foto…", pesan gagal, dan tombol simpan
     * tidak boleh bergantung pada wire:loading unggahan foto.
     */
    public function test_penanda_unggah_dan_pesan_gagal_foto_diatur_skrip_bukan_wire_loading(): void
    {
        $html = $this->halaman()->html();

        $this->assertStringContainsString('data-pesan-foto="Foto gagal terkirim. Periksa sambungan internet, lalu pilih foto lagi."', $html);
        $this->assertStringContainsString('x-show="mengunggah"', $html);
        $this->assertStringContainsString('x-text="pesanFoto"', $html);
        $this->assertStringContainsString('x-bind:disabled="mengunggah"', $html);
        $this->assertStringNotContainsString('wire:target="foto"', $html);
        $this->assertStringNotContainsString('wire:target="simpan,foto"', $html);
        $this->assertSame(IsiJurnal::PESAN_GAGAL_TERKIRIM, 'Foto gagal terkirim. Periksa sambungan internet, lalu pilih foto lagi.');
    }

    public function test_foto_terpilih_tampil_dengan_nama_dan_pratinjau_dan_bisa_diganti(): void
    {
        $halaman = $this->halaman()->upload('foto', [$this->fotoContoh()]);

        $halaman->assertSee('bukti.jpg')
            ->assertSee('Ganti foto')
            ->assertSeeHtml('alt="Pratinjau foto terpilih"');

        $halaman->upload('foto', [UploadedFile::fake()->createWithContent('IMG_0002.HEIC', 'isi')])
            ->assertSee('IMG_0002.HEIC')
            ->assertDontSee('bukti.jpg')
            ->assertDontSeeHtml('alt="Pratinjau foto terpilih"');
    }

    public function test_foto_heic_ditolak_dengan_petunjuk_iphone_yang_tampil_satu_kali(): void
    {
        $pesan = 'Format foto belum didukung. Di iPhone, buka Pengaturan &gt; Kamera &gt; Format, lalu pilih Paling Kompatibel.';
        $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\x00", 64);

        $halaman = $this->halaman()
            ->set('materi', 'Persamaan kuadrat')
            ->upload('foto', [UploadedFile::fake()->createWithContent('IMG_0001.HEIC', $heic)])
            ->call('simpan')
            ->assertHasErrors('foto');

        $this->assertSame(1, substr_count($halaman->html(), $pesan));
        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_blok_yang_bukan_milik_guru_tidak_bisa_dibuka(): void
    {
        $this->actingAs($this->sari->user);

        $this->halaman()
            ->assertSee('Jam ini bukan jam mengajar Anda hari ini.')
            ->assertDontSee('Andi');
    }

    public function test_lewat_2359_penolakannya_tampil_sebagai_notifikasi(): void
    {
        $halaman = $this->halaman()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()]);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:00:10', 'Asia/Jakarta'));

        $halaman->call('simpan')->assertNotified('Batas mengisi jurnal ini sudah lewat pukul 23.59. Minta operator membuka kuncinya.');
        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_jurnal_yang_sudah_ada_terisi_di_form_dengan_fotonya(): void
    {
        $this->halaman()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()])->call('simpan');
        $jurnal = PertemuanKelas::query()->sole();

        $this->halaman()
            ->assertSet('materi', 'Persamaan kuadrat')
            ->assertSeeHtml('/jurnal/foto/'.$jurnal->id.'?expires=');
    }

    public function test_hari_ini_menautkan_setiap_blok_ke_isi_jurnal_dan_menyebut_statusnya(): void
    {
        $tautan = IsiJurnal::getUrl(['blok' => $this->blokContoh($this->hafida, 1)->kunci()]);

        Livewire::test(HariIni::class)
            ->assertSeeHtml(e($tautan))
            ->assertSee('Belum diisi');

        $this->halaman()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()])->call('simpan');

        Livewire::test(HariIni::class)
            ->assertSee('Sudah diisi · Terlaksana');
    }

    public function test_simpan_dari_halaman_basi_ditolak_dengan_nama_pengisinya(): void
    {
        $halaman = $this->halaman()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()]);
        app(JurnalMengajarService::class)->isi($this->darto->user, [
            'tanggal' => '2026-12-07', 'blok' => $this->blokContoh($this->darto, 1)->kunci(), 'versi' => null,
            'status' => 'tidak_terlaksana', 'alasan' => 'rapat',
        ], null);

        $halaman->call('simpan')
            ->assertHasErrors(['blok' => 'Jurnal ini baru saja disimpan oleh Darto. Muat ulang untuk melihat isinya.'])
            ->assertSee('Jurnal ini baru saja disimpan oleh Darto. Muat ulang untuk melihat isinya.');
        $this->assertSame('tidak_terlaksana', PertemuanKelas::query()->sole()->status->value);
    }

    public function test_jurnal_yang_sudah_ada_bisa_diubah_dari_halaman_yang_baru_dibuka(): void
    {
        $this->halaman()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()])->call('simpan');
        $this->travel(1)->minutes();

        $this->halaman()->set('materi', 'Rumus abc')->call('simpan')->assertHasNoErrors()->assertNotified('Jurnal tersimpan.');

        $this->assertSame('Rumus abc', PertemuanKelas::query()->sole()->materi);
    }

    public function test_request_sesudah_dibuka_tidak_membaca_roster_lagi(): void
    {
        $halaman = $this->halaman();
        $sql = [];
        DB::listen(function (QueryExecuted $query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        $halaman->set('status', 'tidak_terlaksana')->set('status', 'terlaksana')->call('$refresh')->assertSee('Andi');

        $this->assertSame([], array_values(array_filter($sql, fn (string $satu): bool => str_contains($satu, 'roster'))));
    }

    public function test_tautan_foto_tersimpan_dibuat_sekali_saat_halaman_dibuka(): void
    {
        $this->halaman()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()])->call('simpan');
        $halaman = $this->halaman();
        $tautanAwal = $this->tautanFoto($halaman->html());

        $this->travel(10)->minutes();
        $halaman->call('$refresh');

        $this->assertNotNull($tautanAwal);
        $this->assertSame($tautanAwal, $this->tautanFoto($halaman->html()));
    }

    public function test_pilihan_kehadiran_tidak_dikirim_per_ketukan_dan_ringkasannya_dihitung_di_browser(): void
    {
        $this->halaman()
            ->assertSeeHtml('wire:model="kehadiran.'.$this->andi->id.'"')
            ->assertDontSeeHtml('wire:model.live="kehadiran')
            ->assertSeeHtml('x-data="jurnalKehadiran()"')
            ->assertSeeHtml('window.jurnalKehadiran');
    }

    public function test_draf_lokal_dikunci_per_pengguna_tanggal_dan_blok_beserta_versinya(): void
    {
        $blok = $this->blokContoh($this->hafida, 1)->kunci();
        $this->halaman()
            ->assertSeeHtml('data-draf="jurnal-draf:'.$this->hafida->user->id.':2026-12-07:'.$blok.'"')
            ->assertSeeHtml('data-versi=""')
            ->assertSeeHtml('x-data="jurnalGuru($el.dataset)"')
            ->assertSeeHtml('window.jurnalGuru');

        $this->halaman()->set('materi', 'Persamaan kuadrat')->upload('foto', [$this->fotoContoh()])->call('simpan');
        $this->actingAs($this->darto->user);

        $this->halaman()
            ->assertSeeHtml('data-draf="jurnal-draf:'.$this->darto->user->id.':2026-12-07:'.$blok.'"')
            ->assertSeeHtml('data-versi="'.JurnalMengajarService::versi(PertemuanKelas::query()->sole()).'"');
    }

    public function test_terlaksana_sebelum_waktunya_ditolak_sebagai_notifikasi_dan_waktunya_tertulis(): void
    {
        $this->halaman()->assertSee('Terlaksana bisa disimpan mulai pukul 06.45 sampai 23.59 hari ini.');

        Livewire::withQueryParams(['blok' => $this->blokContoh($this->hafida, 3)->kunci()])->test(IsiJurnal::class)
            ->assertSee('Terlaksana bisa disimpan mulai pukul 08.15 sampai 23.59 hari ini.')
            ->set('materi', 'Persamaan kuadrat')
            ->upload('foto', [$this->fotoContoh()])
            ->call('simpan')
            ->assertNotified('Jurnal terlaksana bisa disimpan mulai pukul 08.15, 15 menit sebelum jam pelajaran dimulai, sampai pukul 23.59. Kalau pertemuan ini tidak terlaksana, pilih Tidak terlaksana.');

        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    private function tautanFoto(string $html): ?string
    {
        return preg_match('#/jurnal/foto/\d+\?[^"]+#', $html, $cocok) === 1 ? $cocok[0] : null;
    }

    private function diskorsi(Siswa $siswa): SkorsingSiswa
    {
        return SkorsingSiswa::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-08']);
    }

    /**
     * Akun guru BK: guru dengan penugasan mapel berlayanan BK di semester aktif.
     */
    private function akunGuruBk(): User
    {
        $guru = $this->guruContoh('Bu Beka');
        $mapel = MataPelajaran::factory()->create(['kode' => 'BKL', 'nama' => 'Layanan BK', 'layanan' => LayananMapel::Bk]);
        $this->penugasanContoh($this->xb, $mapel, $guru);

        return $guru->user;
    }

    private function halaman(): Testable
    {
        return Livewire::withQueryParams(['blok' => $this->blokContoh($this->hafida, 1)->kunci()])->test(IsiJurnal::class);
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
