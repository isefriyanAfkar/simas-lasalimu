<?php

namespace Tests\Feature\Domains\HalamanDepan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanBukuTamu;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\HalamanDepan\Enums\AlasanSambutanDisembunyikan;
use App\Domains\HalamanDepan\Enums\StatusPendaftaran;
use App\Domains\HalamanDepan\Services\PengaturanHalamanDepanService;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Penyimpanan isi halaman depan: hak, batas huruf, syarat antarisian, tautan,
 * ingatan kepala sekolah pada sambutan, status pendaftaran, dan log.
 */
class PengaturanHalamanDepanServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Ptk $kepala;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo('2027-01-02 09:00:00');

        $this->kepala = Ptk::factory()->create();
        $this->aturKepala($this->kepala);
        $this->operator = User::factory()->operator()->create();
    }

    public function test_nilai_awal_kosong_dan_pendaftaran_mati(): void
    {
        $nilai = $this->pengaturan()->toArray();

        $this->assertFalse($nilai['pendaftaran_diaktifkan']);
        unset($nilai['pendaftaran_diaktifkan']);
        $this->assertCount(29, $nilai);
        $this->assertSame([], array_filter($nilai, fn (mixed $isi): bool => $isi !== null));
    }

    public function test_slide_pertama_tidak_punya_isian_tombol(): void
    {
        $nilai = $this->pengaturan()->toArray();

        $this->assertArrayNotHasKey('slide1_tombol_teks', $nilai);
        $this->assertArrayNotHasKey('slide1_tombol_tautan', $nilai);
        $this->assertArrayHasKey('slide2_tombol_teks', $nilai);
        $this->assertArrayHasKey('slide3_tombol_tautan', $nilai);
    }

    public function test_operator_dan_super_admin_boleh_menyimpan(): void
    {
        foreach ([$this->operator, User::factory()->superAdmin()->create()] as $urutan => $akun) {
            $this->assertTrue($this->service()->bolehMengelola($akun));

            $this->service()->simpan($akun, ['slide1_judul' => "Judul {$urutan}"]);

            $this->assertSame("Judul {$urutan}", $this->pengaturan()->slide1_judul);
        }
    }

    public function test_peran_lain_dan_operator_nonaktif_ditolak(): void
    {
        $akun = [
            'kepala sekolah' => $this->kepala->user,
            'guru' => Ptk::factory()->create()->user,
            'tendik' => Ptk::factory()->tendik()->create()->user,
            'siswa' => Siswa::factory()->create()->user,
            'tanpa peran' => User::factory()->create(),
            'operator nonaktif' => User::factory()->operator()->nonaktif()->create(),
        ];

        foreach ($akun as $nama => $pelaku) {
            $this->assertFalse($this->service()->bolehMengelola($pelaku), $nama);

            try {
                $this->service()->simpan($pelaku, ['slide1_judul' => 'Judul']);
                $this->fail("{$nama} seharusnya ditolak.");
            } catch (AuthorizationException) {
                $this->assertNull($this->pengaturan()->slide1_judul, $nama);
            }
        }
    }

    public function test_isian_dirapikan_dan_isian_yang_tidak_dikirim_tetap(): void
    {
        $this->service()->simpan($this->operator, [
            'slide1_judul' => "  Selamat\n datang \x07 ",
            'sambutan_teks' => "Paragraf satu.\r\n\r\nParagraf dua.  ",
            'slide2_judul' => '<script>alert(1)</script>',
        ]);
        $this->service()->simpan($this->operator, ['pendaftaran_keterangan' => '   ']);

        $pengaturan = $this->pengaturan();
        $this->assertSame('Selamat datang', $pengaturan->slide1_judul);
        $this->assertSame("Paragraf satu.\n\nParagraf dua.", $pengaturan->sambutan_teks);
        $this->assertSame('<script>alert(1)</script>', $pengaturan->slide2_judul);
        $this->assertNull($pengaturan->pendaftaran_keterangan);

        $this->service()->simpan($this->operator, ['slide1_judul' => '']);
        $this->assertNull($this->pengaturan()->slide1_judul);
        $this->assertSame('<script>alert(1)</script>', $this->pengaturan()->slide2_judul);
    }

    /**
     * @return array<string, array{string, int, array<string, string>}>
     */
    public static function batasHuruf(): array
    {
        $kasus = [];

        foreach ([1, 2, 3] as $slide) {
            $judul = ["slide{$slide}_judul" => 'Judul'];
            $kasus["slide {$slide} judul"] = ["slide{$slide}_judul", 80, []];
            $kasus["slide {$slide} teks"] = ["slide{$slide}_teks", 200, $judul];
            $kasus["slide {$slide} keterangan foto"] = ["slide{$slide}_foto_keterangan", 150, []];

            if ($slide > 1) {
                $kasus["slide {$slide} tombol"] = ["slide{$slide}_tombol_teks", 30, $judul + ["slide{$slide}_tombol_tautan" => 'https://sekolah.sch.id']];
            }
        }

        return $kasus + [
            'sambutan' => ['sambutan_teks', 2000, []],
            'keterangan pendaftaran' => ['pendaftaran_keterangan', 1000, []],
            'keterangan foto pendaftaran' => ['pendaftaran_foto_keterangan', 150, []],
            'jam layanan' => ['jam_layanan', 150, []],
        ];
    }

    /**
     * @param  array<string, string>  $pendamping
     */
    #[DataProvider('batasHuruf')]
    public function test_batas_huruf_tepat_diterima_dan_lewat_satu_ditolak(string $isian, int $batas, array $pendamping): void
    {
        $this->service()->simpan($this->operator, $pendamping + [$isian => str_repeat('é', $batas)]);
        $this->assertSame($batas, mb_strlen((string) $this->pengaturan()->{$isian}));

        $this->assertDitolak($pendamping + [$isian => str_repeat('é', $batas + 1)], $isian);
        $this->assertSame($batas, mb_strlen((string) $this->pengaturan()->{$isian}));
    }

    public function test_judul_wajib_bila_teks_tombol_atau_foto_slide_terisi(): void
    {
        $this->assertDitolak(['slide1_teks' => 'Teks'], 'slide1_judul');
        $this->assertDitolak(['slide2_tombol_teks' => 'Buka', 'slide2_tombol_tautan' => 'https://sekolah.sch.id'], 'slide2_judul');

        $this->setel(['slide3_foto' => 'halaman-depan/a.jpg', 'slide3_foto_keterangan' => 'Gedung sekolah']);
        $this->assertDitolak(['slide3_teks' => null], 'slide3_judul');

        $this->service()->simpan($this->operator, ['slide3_judul' => 'Judul']);
        $this->assertDitolak(['slide3_judul' => ''], 'slide3_judul');
    }

    public function test_keterangan_foto_wajib_bila_ada_foto(): void
    {
        $this->setel(['slide1_foto' => 'halaman-depan/a.jpg', 'pendaftaran_foto' => 'halaman-depan/b.jpg']);

        $this->assertDitolak(['slide1_judul' => 'Judul', 'pendaftaran_foto_keterangan' => 'Siswa berbaris'], 'slide1_foto_keterangan');
        $this->assertDitolak(['slide1_judul' => 'Judul', 'slide1_foto_keterangan' => 'Gedung'], 'pendaftaran_foto_keterangan');
    }

    public function test_tulisan_dan_tautan_tombol_harus_berpasangan(): void
    {
        $this->assertDitolak(['slide2_judul' => 'Judul', 'slide2_tombol_teks' => 'Buka'], 'slide2_tombol_tautan');
        $this->assertDitolak(['slide2_judul' => 'Judul', 'slide2_tombol_tautan' => 'https://sekolah.sch.id'], 'slide2_tombol_teks');
    }

    public function test_mengaktifkan_pendaftaran_menuntut_kedua_tanggal_yang_sah(): void
    {
        $this->assertDitolak(['pendaftaran_diaktifkan' => true], 'pendaftaran_tanggal_mulai');
        $this->assertDitolak(['pendaftaran_diaktifkan' => true, 'pendaftaran_tanggal_mulai' => '2027-06-01'], 'pendaftaran_tanggal_selesai');
        $this->assertDitolak(['pendaftaran_tanggal_mulai' => '2027-06-02', 'pendaftaran_tanggal_selesai' => '2027-06-01'], 'pendaftaran_tanggal_selesai');
        $this->assertDitolak(['pendaftaran_tanggal_mulai' => '2027-02-30'], 'pendaftaran_tanggal_mulai');
        $this->assertDitolak(['pendaftaran_tanggal_selesai' => 'besok'], 'pendaftaran_tanggal_selesai');
        $this->assertFalse($this->pengaturan()->pendaftaran_diaktifkan);

        $this->service()->simpan($this->operator, ['pendaftaran_diaktifkan' => true, 'pendaftaran_tanggal_mulai' => '2027-06-01', 'pendaftaran_tanggal_selesai' => '2027-06-01']);
        $this->assertTrue($this->pengaturan()->pendaftaran_diaktifkan);

        $this->assertDitolak(['pendaftaran_tanggal_selesai' => ''], 'pendaftaran_tanggal_selesai');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tautanTerlarang(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'javascript bergaya url' => ['javascript://sekolah.sch.id/%0aalert(1)'],
            'data' => ['data:text/html,<script>alert(1)</script>'],
            'ftp' => ['ftp://sekolah.sch.id/berkas'],
            'tanpa skema' => ['sekolah.sch.id'],
            'skema relatif' => ['//sekolah.sch.id'],
        ];
    }

    #[DataProvider('tautanTerlarang')]
    public function test_tautan_selain_http_dan_https_ditolak(string $tautan): void
    {
        $this->assertDitolak(['pendaftaran_tautan' => $tautan], 'pendaftaran_tautan');
        $this->assertDitolak(['slide3_judul' => 'Judul', 'slide3_tombol_teks' => 'Buka', 'slide3_tombol_tautan' => $tautan], 'slide3_tombol_tautan');
    }

    public function test_tautan_http_dan_https_diterima_sampai_2048_huruf(): void
    {
        $panjang = 'https://sekolah.sch.id/'.str_repeat('a', 2048 - 23);

        foreach (['http://sekolah.sch.id', 'https://forms.gle/abc?x=1', $panjang] as $tautan) {
            $this->service()->simpan($this->operator, ['pendaftaran_tautan' => $tautan]);
            $this->assertSame($tautan, $this->pengaturan()->pendaftaran_tautan);
        }

        $this->assertDitolak(['pendaftaran_tautan' => $panjang.'a'], 'pendaftaran_tautan');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function petaSah(): array
    {
        return [
            'aplikasi' => ['https://maps.app.goo.gl/AbC123'],
            'goo.gl' => ['https://goo.gl/maps/AbC123'],
            'maps.google' => ['https://maps.google.com/?q=-5.3,122.9'],
            'google.com' => ['https://google.com/maps/place/SMA'],
            'www.google.com' => ['https://www.google.com/maps/place/SMA/@-5.3,122.9,17z'],
            'google.co.id' => ['https://www.google.co.id/maps?q=sma'],
            'bagikan dari HP' => ['https://maps.app.goo.gl/AbC123xyz?g_st=aw'],
        ];
    }

    #[DataProvider('petaSah')]
    public function test_alamat_google_maps_diterima(string $tautan): void
    {
        $this->service()->simpan($this->operator, ['tautan_peta' => $tautan]);

        $this->assertSame($tautan, $this->pengaturan()->tautan_peta);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function petaPalsu(): array
    {
        return [
            'tanpa https' => ['http://maps.google.com/?q=1'],
            'akhiran menipu' => ['https://google.com.penipu.id/maps'],
            'awalan menipu' => ['https://penipugoogle.com/maps'],
            'nama di path' => ['https://penipu.id/maps.google.com'],
            'pengalih google' => ['https://google.com/url?q=https://penipu.id'],
            'awalan path saja' => ['https://google.com/mapsku'],
            'goo.gl lain' => ['https://goo.gl/AbC123'],
            'bagian pengguna' => ['https://maps.google.com@penipu.id/maps'],
            'garis miring terbalik' => ['https://penipu.id\\@google.com/maps'],
            'naik folder' => ['https://google.com/maps/../url?q=https://penipu.id'],
            'naik folder tersandi' => ['https://google.com/maps/%2e%2e/url?q=https://penipu.id'],
            'port lain' => ['https://maps.google.com:8443/maps'],
            'skrip' => ['javascript:alert(1)'],
            'mirip tautan HP' => ['https://maps.app.goo.gl.penipu.id/AbC123'],
            'mirip goo.gl' => ['https://maps.app.g00.gl/AbC123'],
            'tanda hubung' => ['https://maps-google.com/maps'],
        ];
    }

    #[DataProvider('petaPalsu')]
    public function test_alamat_selain_google_maps_ditolak(string $tautan): void
    {
        $this->assertDitolak(['tautan_peta' => $tautan], 'tautan_peta');
        $this->assertNull($this->pengaturan()->tautan_peta);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nomorWhatsappSah(): array
    {
        return [
            'awalan 0 berspasi' => ['0812 3456 7890', '6281234567890'],
            'awalan +62' => ['+62 812-3456-7890', '6281234567890'],
            'paling pendek' => ['081234567', '6281234567'],
            'paling panjang' => ['628123456789012', '628123456789012'],
        ];
    }

    #[DataProvider('nomorWhatsappSah')]
    public function test_nomor_whatsapp_diseragamkan_dan_tautannya_dibentuk_sistem(string $diketik, string $tersimpan): void
    {
        $this->service()->simpan($this->operator, ['whatsapp' => $diketik]);

        $this->assertSame($tersimpan, $this->pengaturan()->whatsapp);
        $this->assertSame("https://wa.me/{$tersimpan}", $this->service()->tautanWhatsapp());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nomorWhatsappSalah(): array
    {
        return [
            'tautan' => ['https://wa.me/6281234567890'],
            'skrip' => ['javascript:alert(1)'],
            'terlalu pendek' => ['08123456'],
            'terlalu panjang' => ['6281234567890123'],
            'luar negeri' => ['+1 415 555 0100'],
            'huruf' => ['nol delapan satu dua'],
        ];
    }

    #[DataProvider('nomorWhatsappSalah')]
    public function test_nomor_whatsapp_yang_salah_ditolak(string $diketik): void
    {
        try {
            $this->service()->simpan($this->operator, ['whatsapp' => $diketik]);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Nomor WhatsApp harus diawali 08, 62, atau +62 dan berisi 10 sampai 15 angka.'], $exception->errors()['whatsapp']);
        }

        $this->assertNull($this->pengaturan()->whatsapp);
    }

    public function test_kontak_boleh_kosong_dan_jam_layanan_boleh_beberapa_baris(): void
    {
        $this->service()->simpan($this->operator, ['whatsapp' => '081234567890', 'jam_layanan' => "Senin-Kamis  07.00-14.00\r\nJumat 07.00-11.00 <b>WITA</b>  "]);
        $this->assertSame("Senin-Kamis  07.00-14.00\nJumat 07.00-11.00 <b>WITA</b>", $this->pengaturan()->jam_layanan);

        $this->service()->simpan($this->operator, ['whatsapp' => '  ', 'jam_layanan' => '']);

        $this->assertNull($this->pengaturan()->whatsapp);
        $this->assertNull($this->pengaturan()->jam_layanan);
        $this->assertNull($this->service()->tautanWhatsapp());
    }

    public function test_log_mencatat_nomor_lama_dan_baru_tanpa_isi_jam_layanan(): void
    {
        $this->service()->simpan($this->operator, ['whatsapp' => '081234567890']);
        $this->service()->simpan($this->operator, ['whatsapp' => '081111111111', 'jam_layanan' => 'Layanan Pagi Saja']);

        $perubahan = Activity::query()->where('log_name', PengaturanHalamanDepanService::LOG_NAME)->latest('id')->firstOrFail()->attribute_changes;

        $this->assertSame('6281111111111', $perubahan['attributes']['Nomor WhatsApp']);
        $this->assertSame('6281234567890', $perubahan['old']['Nomor WhatsApp']);
        $this->assertSame('diubah', $perubahan['attributes']['Jam layanan']);
        $this->assertStringNotContainsString('Pagi Saja', (string) json_encode(Activity::query()->get()->toArray()));
    }

    public function test_sambutan_tampil_beserta_nama_kepala_sekolah(): void
    {
        $this->service()->simpan($this->operator, ['sambutan_teks' => 'Selamat datang.']);

        $this->assertSame(
            ['teks' => 'Selamat datang.', 'foto' => null, 'nama_kepala_sekolah' => $this->kepala->nama_lengkap, 'alasan_teks' => null, 'alasan_foto' => null],
            $this->service()->sambutan(),
        );
    }

    public function test_kepala_sekolah_berganti_menyembunyikan_teks_sampai_teksnya_diubah(): void
    {
        $this->service()->simpan($this->operator, ['sambutan_teks' => 'Dari kepala lama.']);
        $baru = Ptk::factory()->create();
        $this->aturKepala($baru);

        $this->assertNull($this->service()->sambutan()['teks']);
        $this->assertSame(AlasanSambutanDisembunyikan::KepalaSekolahBerganti->pesan(), $this->service()->sambutan()['alasan_teks']);

        // Menyimpan isian lain, atau mengirim ulang teks yang sama, tidak memperbarui ingatan.
        $this->service()->simpan($this->operator, ['slide1_judul' => 'Judul']);
        $this->service()->simpan($this->operator, ['sambutan_teks' => "Dari kepala lama.\r\n"]);
        $this->assertNull($this->service()->sambutan()['teks']);

        $this->service()->simpan($this->operator, ['sambutan_teks' => 'Dari kepala baru.']);
        $this->assertSame('Dari kepala baru.', $this->service()->sambutan()['teks']);
        $this->assertNull($this->service()->sambutan()['alasan_teks']);
        $this->assertSame($baru->nama_lengkap, $this->service()->sambutan()['nama_kepala_sekolah']);
    }

    public function test_foto_sambutan_punya_ingatan_sendiri(): void
    {
        $lama = (int) $this->kepala->getKey();
        $this->setel(['sambutan_foto' => 'halaman-depan/a.jpg', 'sambutan_foto_kepsek_ptk_id' => $lama]);
        $this->aturKepala(Ptk::factory()->create());

        $this->service()->simpan($this->operator, ['sambutan_teks' => 'Teks baru.']);

        $sambutan = $this->service()->sambutan();
        $this->assertSame('Teks baru.', $sambutan['teks']);
        $this->assertNull($sambutan['foto']);
        $this->assertSame(AlasanSambutanDisembunyikan::KepalaSekolahBerganti->pesan(), $sambutan['alasan_foto']);
        $this->assertSame($lama, $this->pengaturan()->sambutan_foto_kepsek_ptk_id);
    }

    public function test_tanpa_kepala_sekolah_aktif_sambutan_tidak_tampil(): void
    {
        $this->service()->simpan($this->operator, ['sambutan_teks' => 'Selamat datang.']);
        $this->kepala->update(['status' => StatusPtk::Pensiun]);

        foreach (['pensiun', 'kosong'] as $keadaan) {
            $sambutan = $this->service()->sambutan();
            $this->assertSame([null, null, null], [$sambutan['teks'], $sambutan['foto'], $sambutan['nama_kepala_sekolah']], $keadaan);
            $this->assertSame(AlasanSambutanDisembunyikan::TanpaKepalaSekolah->pesan(), $sambutan['alasan_teks'], $keadaan);

            $this->aturKepala(null);
        }
    }

    public function test_tanpa_isian_sambutan_tidak_ada_alasan_apa_pun(): void
    {
        $this->service()->simpan($this->operator, ['sambutan_teks' => 'Selamat datang.']);
        $this->service()->simpan($this->operator, ['sambutan_teks' => '']);

        $sambutan = $this->service()->sambutan();
        $this->assertSame([null, null, null, null], [$sambutan['teks'], $sambutan['foto'], $sambutan['alasan_teks'], $sambutan['alasan_foto']]);
        $this->assertNull($this->pengaturan()->sambutan_teks_kepsek_ptk_id);
    }

    public function test_bagian_yang_tidak_tampil_disebut_beserta_sebabnya(): void
    {
        $this->assertSame([
            'Slide 1: judul belum diisi.',
            'Slide 2: judul belum diisi.',
            'Slide 3: judul belum diisi.',
            'Sambutan: teks belum diisi, jadi seluruh bagiannya tidak tampil.',
            'Pendaftaran: dimatikan atau tanggalnya belum lengkap.',
            'Tombol WhatsApp: nomor belum diisi.',
            'Jam layanan: belum diisi.',
            'Tombol peta: tautan Google Maps belum diisi.',
        ], $this->service()->bagianTersembunyi());

        $this->isiLengkap();

        $this->assertSame([], $this->service()->bagianTersembunyi());
    }

    public function test_kepala_sekolah_pendaftaran_lewat_dan_buku_tamu_tutup_dijelaskan(): void
    {
        $this->isiLengkap();
        $this->setel(['sambutan_foto' => 'halaman-depan/a.jpg', 'sambutan_foto_kepsek_ptk_id' => (int) $this->kepala->getKey()]);

        $this->aturKepala(Ptk::factory()->create());
        $berganti = AlasanSambutanDisembunyikan::KepalaSekolahBerganti->pesan();
        $this->assertSame(["Teks sambutan: {$berganti}", "Foto sambutan: {$berganti}"], $this->service()->bagianTersembunyi());

        $this->aturKepala(null);
        $tanpa = AlasanSambutanDisembunyikan::TanpaKepalaSekolah->pesan();
        $this->assertSame(["Sambutan: {$tanpa}"], $this->service()->bagianTersembunyi());

        $this->aturKepala($this->kepala);
        $this->travelTo('2027-07-01 09:00:00');
        $bukuTamu = app(PengaturanBukuTamu::class);
        $bukuTamu->formulir_dibuka = false;
        $bukuTamu->save();
        app()->forgetInstance(PengaturanBukuTamu::class);

        $this->assertSame([
            'Pendaftaran: sudah lewat. Hanya bagiannya yang tampil bertuliskan "Sudah ditutup"; slide, menu, dan kartunya hilang. Matikan bila tidak diperlukan lagi.',
            'Kartu Isi Buku Tamu: formulir buku tamu sedang ditutup.',
        ], $this->service()->bagianTersembunyi());
    }

    public function test_status_pendaftaran_menurut_tanggal_sekolah_sampai_hari_terakhir(): void
    {
        $this->service()->simpan($this->operator, ['pendaftaran_diaktifkan' => true, 'pendaftaran_tanggal_mulai' => '2027-06-01', 'pendaftaran_tanggal_selesai' => '2027-06-30']);

        // Jam sekolah WITA; PHP berzona UTC, sehingga tanggal UTC-nya masih kemarin di pagi hari.
        foreach ([
            '2027-05-31 23:59:00' => StatusPendaftaran::AkanDibuka,
            '2027-06-01 00:01:00' => StatusPendaftaran::Dibuka,
            '2027-06-30 23:59:00' => StatusPendaftaran::Dibuka,
            '2027-07-01 00:01:00' => StatusPendaftaran::Ditutup,
        ] as $jam => $status) {
            $this->assertSame($status, $this->diJamSekolahWita($jam, fn (): StatusPendaftaran => $this->service()->statusPendaftaran()), $jam);
        }
    }

    public function test_pendaftaran_tersembunyi_bila_mati_atau_tanggal_tidak_lengkap(): void
    {
        $this->setel(['pendaftaran_tanggal_mulai' => '2027-01-01', 'pendaftaran_tanggal_selesai' => '2027-01-31']);
        $this->assertSame(StatusPendaftaran::Tersembunyi, $this->service()->statusPendaftaran());

        $this->setel(['pendaftaran_diaktifkan' => true, 'pendaftaran_tanggal_selesai' => null]);
        $this->assertSame(StatusPendaftaran::Tersembunyi, $this->service()->statusPendaftaran());
    }

    public function test_hanya_yang_akan_dan_sedang_dibuka_yang_dipromosikan(): void
    {
        $this->assertSame(
            [false, true, true, false],
            array_map(fn (StatusPendaftaran $status): bool => $status->dipromosikan(), StatusPendaftaran::cases()),
        );
    }

    public function test_log_memuat_tanggal_dan_tautan_lama_baru_tanpa_isi_teks_panjang(): void
    {
        $this->service()->simpan($this->operator, ['pendaftaran_tanggal_mulai' => '2027-06-01', 'sambutan_teks' => 'Isi Sambutan Panjang', 'pendaftaran_keterangan' => 'Bawa Rapor']);
        $this->service()->simpan($this->operator, ['pendaftaran_tanggal_mulai' => '2027-06-02', 'pendaftaran_tautan' => 'https://sekolah.sch.id', 'sambutan_teks' => '']);

        $catatan = Activity::query()->where('log_name', PengaturanHalamanDepanService::LOG_NAME)->orderBy('id')->get();
        $this->assertCount(2, $catatan);
        $this->assertSame((int) $this->operator->getKey(), (int) $catatan[1]->causer_id);
        $this->assertSame('pengaturan_halaman_depan_diubah', $catatan[1]->event);

        $perubahan = $catatan[1]->attribute_changes;
        $this->assertSame('2027-06-02', $perubahan['attributes']['Tanggal mulai pendaftaran']);
        $this->assertSame('2027-06-01', $perubahan['old']['Tanggal mulai pendaftaran']);
        $this->assertSame('https://sekolah.sch.id', $perubahan['attributes']['Tautan pendaftaran']);
        $this->assertNull($perubahan['old']['Tautan pendaftaran']);
        $this->assertSame('dihapus', $perubahan['attributes']['Teks sambutan']);

        $isi = (string) json_encode($catatan->toArray());
        $this->assertStringNotContainsString('Sambutan Panjang', $isi);
        $this->assertStringNotContainsString('Bawa Rapor', $isi);
        $this->assertStringNotContainsString('kepsek', $isi);
    }

    public function test_simpan_tanpa_perubahan_tidak_mencatat(): void
    {
        $this->service()->simpan($this->operator, ['slide1_judul' => 'Judul', 'pendaftaran_diaktifkan' => false]);
        $this->service()->simpan($this->operator, ['slide1_judul' => ' Judul ', 'pendaftaran_diaktifkan' => false, 'sambutan_teks' => '']);

        $this->assertSame(1, Activity::query()->where('log_name', PengaturanHalamanDepanService::LOG_NAME)->count());
    }

    private function isiLengkap(): void
    {
        $this->service()->simpan($this->operator, [
            'slide1_judul' => 'Satu', 'slide2_judul' => 'Dua', 'slide3_judul' => 'Tiga',
            'sambutan_teks' => 'Selamat datang.',
            'pendaftaran_diaktifkan' => true, 'pendaftaran_tanggal_mulai' => '2027-06-01', 'pendaftaran_tanggal_selesai' => '2027-06-30',
            'whatsapp' => '081234567890', 'jam_layanan' => 'Senin-Jumat 07.00-14.00', 'tautan_peta' => 'https://maps.app.goo.gl/AbC123',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertDitolak(array $data, string $isian): void
    {
        try {
            $this->service()->simpan($this->operator, $data);
            $this->fail('Seharusnya ditolak: '.json_encode($data));
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($isian, $exception->errors(), (string) json_encode($exception->errors()));
        }
    }

    /**
     * @param  array<string, mixed>  $nilai
     */
    private function setel(array $nilai): void
    {
        $pengaturan = $this->pengaturan();
        $pengaturan->fill($nilai);
        $pengaturan->save();
        app()->forgetInstance(PengaturanHalamanDepan::class);
    }

    private function aturKepala(?Ptk $ptk): void
    {
        $sekolah = app(PengaturanSekolah::class);
        $sekolah->kepala_sekolah_ptk_id = $ptk === null ? null : (int) $ptk->getKey();
        $sekolah->save();
        app()->forgetInstance(PengaturanSekolah::class);
    }

    private function pengaturan(): PengaturanHalamanDepan
    {
        return app(PengaturanHalamanDepan::class)->refresh();
    }

    private function service(): PengaturanHalamanDepanService
    {
        return app(PengaturanHalamanDepanService::class);
    }
}
