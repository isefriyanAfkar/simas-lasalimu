<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Attendance\Services\PesertaPertemuan;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * JurnalMengajarService::isi, PertemuanGuru::peserta, dan
 * PresensiGerbang::statusSiswaPada, dengan jadwal contoh
 * JadwalMengajarContoh (Senin 7 Desember 2026, 07.10).
 */
class JurnalMengajarServiceTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();

        foreach ([$this->andi, $this->budi, $this->citra, $this->eka] as $siswa) {
            $this->presensiHarian($siswa, StatusPresensi::Hadir, '06:50:00');
        }
    }

    public function test_jurnal_tersimpan_dengan_salinan_jam_siswa_dan_rombel(): void
    {
        $jurnal = $this->isi($this->hafida, 1, ['kehadiran' => [$this->budi->id => 'tidak_hadir']]);

        $this->assertSame([
            'semester_id' => $this->ganjil->id, 'tanggal' => '2026-12-07', 'jam_mulai_ke' => 1, 'jam_selesai_ke' => 2, 'mulai' => '07:00:00', 'selesai' => '08:30:00',
            'rombel_id' => $this->xa->id, 'kelompok_mapel_pilihan_id' => null, 'mata_pelajaran_id' => $this->mtk->id, 'jenis' => 'terjadwal',
            'status' => 'terlaksana', 'materi' => 'Persamaan kuadrat', 'ptk_id' => $this->hafida->id, 'penugasan_mengajar_id' => $this->penugasanDari($this->hafida)->id,
            'diisi_oleh' => $this->hafida->user_id, 'diubah_oleh' => $this->hafida->user_id, 'ditukar_ke_id' => null, 'penggantian_guru_id' => null, 'dibuka_sampai' => null,
        ], $this->barisJurnal($jurnal));
        $this->assertSame([
            ['Andi', 'X-A', 'hadir', null],
            ['Budi', 'X-A', 'tidak_hadir', null],
            ['Citra', 'X-A', 'hadir', null],
        ], $this->kehadiran($jurnal));

        $this->assertMatchesRegularExpression('#^jurnal-mengajar/2026-12/[0-9a-f-]{36}\.jpg$#', (string) $jurnal->foto_bukti);
        $this->assertSame("\xFF\xD8", substr((string) Storage::disk('local')->get((string) $jurnal->foto_bukti), 0, 2));
    }

    public function test_siswa_yang_pindah_rombel_tetap_di_rombel_lama_dan_anggota_baru_ditambahkan(): void
    {
        $jurnal = $this->isi($this->hafida, 1);
        PenempatanRombel::query()->where('siswa_id', $this->andi->id)->update(['rombel_id' => $this->xb->id]);
        $fajar = $this->siswaContoh('Fajar', $this->xa);
        $this->presensiHarian($fajar, StatusPresensi::Hadir, '06:55:00');

        $this->isi($this->darto, 1, ['materi' => 'Rumus abc', 'kehadiran' => [$fajar->id => 'izin']], denganFoto: false);

        $this->assertSame([
            ['Andi', 'X-A', 'hadir', null],
            ['Budi', 'X-A', 'hadir', null],
            ['Citra', 'X-A', 'hadir', null],
            ['Fajar', 'X-A', 'izin', null],
        ], $this->kehadiran($jurnal));
        $this->assertSame(1, PertemuanKelas::query()->count());
    }

    public function test_foto_wajib_kalau_terlaksana_dan_foto_lama_tetap_dipakai(): void
    {
        $this->assertValidationError('foto', 'Lampirkan foto bukti mengajar.', fn () => $this->isi($this->hafida, 1, denganFoto: false));
        $this->assertSame(0, PertemuanKelas::query()->count());

        $jurnal = $this->isi($this->hafida, 1);
        $fotoLama = $jurnal->foto_bukti;
        $this->isi($this->hafida, 1, ['materi' => 'Rumus abc'], denganFoto: false);
        $this->assertSame($fotoLama, $jurnal->refresh()->foto_bukti);

        $this->isi($this->hafida, 1);
        $this->assertNotSame($fotoLama, $jurnal->refresh()->foto_bukti);
        Storage::disk('local')->assertMissing((string) $fotoLama);
        Storage::disk('local')->assertExists((string) $jurnal->foto_bukti);
    }

    public function test_foto_yang_tidak_sah_menjadi_galat_field(): void
    {
        $this->assertValidationError('foto', 'Foto harus berupa JPG, PNG, atau WebP.', fn () => $this->isi($this->hafida, 1, foto: UploadedFile::fake()->createWithContent('bukti.jpg', 'bukan gambar')));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_foto_heic_dari_iphone_ditolak_dengan_petunjuk_pengaturan_kamera(): void
    {
        $pesan = 'Format foto belum didukung. Di iPhone, buka Pengaturan > Kamera > Format, lalu pilih Paling Kompatibel.';
        $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\x00", 64);
        $heif = "\x00\x00\x00\x18ftypmif1\x00\x00\x00\x00mif1heic".str_repeat("\x00", 64);

        $this->assertValidationError('foto', $pesan, fn () => $this->isi($this->hafida, 1, foto: UploadedFile::fake()->createWithContent('IMG_0001.HEIC', $heic)));
        $this->assertValidationError('foto', $pesan, fn () => $this->isi($this->hafida, 1, foto: UploadedFile::fake()->createWithContent('bukti.jpg', $heif)));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_tidak_terlaksana_tanpa_foto_dan_tanpa_kehadiran(): void
    {
        $this->assertValidationError('alasan', 'Pilih alasan pertemuan tidak terlaksana.', fn () => $this->isi($this->hafida, 1, ['status' => 'tidak_terlaksana'], denganFoto: false));
        $this->assertValidationError('alasan', 'Pilih alasan pertemuan tidak terlaksana.', fn () => $this->isi($this->hafida, 1, ['status' => 'tidak_terlaksana', 'alasan' => 'pulang_lebih_awal'], denganFoto: false));
        $this->assertValidationError('keterangan_alasan', 'Tulis keterangan alasannya.', fn () => $this->isi($this->hafida, 1, ['status' => 'tidak_terlaksana', 'alasan' => 'lainnya'], denganFoto: false));

        $jurnal = $this->isi($this->hafida, 1);
        $foto = (string) $jurnal->foto_bukti;
        $this->isi($this->hafida, 1, ['status' => 'tidak_terlaksana', 'alasan' => 'rapat', 'materi' => 'diabaikan'], denganFoto: false);

        $jurnal->refresh();
        $this->assertSame(['tidak_terlaksana', 'rapat', null, null], [$jurnal->status->value, $jurnal->alasan?->value, $jurnal->materi, $jurnal->foto_bukti]);
        $this->assertSame([], $this->kehadiran($jurnal));
        Storage::disk('local')->assertMissing($foto);
    }

    public function test_materi_wajib_kalau_terlaksana(): void
    {
        $this->assertValidationError('materi', 'Tulis materi yang diajarkan.', fn () => $this->isi($this->hafida, 1, ['materi' => '  ']));
    }

    public function test_guru_yang_bukan_pengisi_sah_ditolak(): void
    {
        $kunci = $this->blokContoh($this->hafida, 1)->kunci();

        $this->assertPelanggaran('Jam ini bukan jam mengajar Anda hari ini.', fn () => $this->service()->isi($this->sari->user, $this->data(['blok' => $kunci]), $this->fotoContoh()));
        $this->assertPelanggaran('Hanya guru aktif yang bisa mengisi jurnal.', fn () => $this->service()->isi($this->operator, $this->data(['blok' => $kunci]), $this->fotoContoh()));
        $this->assertSame(0, PertemuanKelas::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_rekan_team_teaching_mengubah_jurnal_yang_sama_dan_pengisinya_tercatat(): void
    {
        $jurnal = $this->isi($this->hafida, 1);
        $this->isi($this->darto, 1, ['materi' => 'Rumus abc'], denganFoto: false);

        $this->assertSame(1, PertemuanKelas::query()->count());
        $baris = $this->barisJurnal($jurnal->refresh());
        $this->assertSame(
            ['materi' => 'Rumus abc', 'ptk_id' => $this->darto->id, 'penugasan_mengajar_id' => $this->penugasanDari($this->darto)->id, 'diisi_oleh' => $this->hafida->user_id, 'diubah_oleh' => $this->darto->user_id],
            array_intersect_key($baris, array_flip(['materi', 'ptk_id', 'penugasan_mengajar_id', 'diisi_oleh', 'diubah_oleh'])),
        );
    }

    public function test_moving_class_memakai_anggota_kelompok_dengan_rombel_masing_masing(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 11:30:00', 'Asia/Jakarta'));
        $jurnal = $this->isi($this->sari, 6, ['kehadiran' => [$this->eka->id => 'dispensasi']]);

        $this->assertSame(
            ['rombel_id' => null, 'kelompok_mapel_pilihan_id' => $this->pjok->id, 'penugasan_mengajar_id' => null],
            array_intersect_key($this->barisJurnal($jurnal), array_flip(['rombel_id', 'kelompok_mapel_pilihan_id', 'penugasan_mengajar_id'])),
        );
        $this->assertSame([
            ['Andi', 'X-A', 'hadir', null],
            ['Eka', 'X-B', 'dispensasi', null],
        ], $this->kehadiran($jurnal));
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function mapelLayananDanKegiatan(): array
    {
        return [
            'P5 (kegiatan) oleh Darto' => [4, 'darto'],
            'BK (layanan) oleh Sari' => [5, 'sari'],
        ];
    }

    #[DataProvider('mapelLayananDanKegiatan')]
    public function test_p5_dan_bk_memakai_isian_yang_sama(int $jamKe, string $guru): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 11:30:00', 'Asia/Jakarta'));
        $jurnal = $this->isi($this->{$guru}, $jamKe);

        $this->assertSame('terlaksana', $jurnal->status->value);
        $this->assertNotSame([], $this->kehadiran($jurnal));
    }

    /**
     * Senin ini tidak punya jadwal gerbang siswa (misalnya Sabtu yang tetap
     * belajar): tidak ada yang ditandai belum masuk gerbang.
     */
    public function test_hari_tanpa_jadwal_gerbang_siswa_tidak_memberi_penanda_belum_masuk(): void
    {
        PresensiHarian::query()->delete();
        WaktuPresensi::query()->where('kelompok', 'siswa')->where('hari', Hari::Senin->value)->update(['hari_sekolah' => false, 'mulai_masuk' => null, 'batas_masuk' => null, 'mulai_pulang' => null, 'batas_pulang' => null]);

        $this->assertSame([
            ['Andi', 'hadir', null],
            ['Budi', 'hadir', null],
            ['Citra', 'hadir', null],
        ], array_map(fn (PesertaPertemuan $peserta): array => [$peserta->siswa->user->name, $peserta->status->value, $peserta->penanda?->value], app(PertemuanGuru::class)->peserta($this->blokContoh($this->hafida, 1))));
    }

    public function test_penanda_dari_presensi_gerbang_dan_status_awalnya(): void
    {
        PresensiHarian::query()->delete();
        $this->presensiHarian($this->andi, StatusPresensi::Sakit, null);
        $this->presensiHarian($this->budi, StatusPresensi::Hadir, '06:50:00');

        $this->assertSame([
            $this->andi->id => ['status' => 'sakit', 'jam_masuk' => null],
            $this->budi->id => ['status' => 'hadir', 'jam_masuk' => '06:50:00'],
        ], array_map(fn (array $satu): array => ['status' => $satu['status']->value, 'jam_masuk' => $satu['jam_masuk']], app(PresensiGerbang::class)->statusSiswaPada('2026-12-07', [$this->andi->id, $this->budi->id, $this->citra->id])));

        $this->assertSame([
            ['Andi', 'X-A', 'sakit', 'sakit'],
            ['Citra', 'X-A', 'hadir', 'belum_masuk'],
            ['Budi', 'X-A', 'hadir', null],
        ], array_map(fn (PesertaPertemuan $peserta): array => [$peserta->siswa->user->name, $peserta->rombel->nama, $peserta->status->value, $peserta->penanda?->value], app(PertemuanGuru::class)->peserta($this->blokContoh($this->hafida, 1))));

        $jurnal = $this->isi($this->hafida, 1);

        $this->assertSame([
            ['Andi', 'X-A', 'sakit', 'sakit'],
            ['Budi', 'X-A', 'hadir', null],
            ['Citra', 'X-A', 'hadir', 'belum_masuk'],
        ], $this->kehadiran($jurnal));
    }

    public function test_siswa_dispensasi_di_gerbang_ditandai_dispensasi_bukan_belum_masuk(): void
    {
        PresensiHarian::query()->delete();
        $this->presensiHarian($this->andi, StatusPresensi::Dispensasi, null);

        $this->assertSame(
            ['Andi', 'X-A', 'dispensasi', 'dispensasi', 'Dispensasi di presensi harian'],
            array_map(fn (PesertaPertemuan $peserta): array => [$peserta->siswa->user->name, $peserta->rombel->nama, $peserta->status->value, $peserta->penanda?->value, $peserta->penanda?->keterangan()], app(PertemuanGuru::class)->peserta($this->blokContoh($this->hafida, 1)))[0],
        );

        $jurnal = $this->isi($this->hafida, 1);

        $this->assertSame(['Andi', 'X-A', 'dispensasi', 'dispensasi'], $this->kehadiran($jurnal)[0]);
    }

    public function test_status_tersimpan_menang_atas_status_awal(): void
    {
        PresensiHarian::query()->where('siswa_id', $this->andi->id)->update(['status' => StatusPresensi::Sakit->value, 'jam_masuk' => null]);
        $this->isi($this->hafida, 1, ['kehadiran' => [$this->andi->id => 'hadir']]);

        $peserta = app(PertemuanGuru::class)->peserta($this->blokContoh($this->hafida, 1));

        $this->assertSame(['Andi', 'hadir', 'sakit'], [$peserta[0]->siswa->user->name, $peserta[0]->status->value, $peserta[0]->penanda?->value]);
    }

    public function test_kehadiran_hanya_untuk_peserta_dan_status_pilihan_guru(): void
    {
        $this->assertValidationError('kehadiran', 'Ada siswa yang bukan peserta pertemuan ini. Muat ulang halaman, lalu simpan lagi.', fn () => $this->isi($this->hafida, 1, ['kehadiran' => [$this->eka->id => 'hadir']]));
        $this->assertValidationError('kehadiran.'.$this->andi->id, 'Pilih status kehadiran yang tersedia.', fn () => $this->isi($this->hafida, 1, ['kehadiran' => [$this->andi->id => 'alpa']]));
        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_jurnal_hanya_diisi_sampai_2359_hari_pelajarannya(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 23:59:30', 'Asia/Jakarta'));
        $kunci = $this->blokContoh($this->hafida, 1)->kunci();
        $this->isi($this->hafida, 1);

        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:00:10', 'Asia/Jakarta'));

        $this->assertPelanggaran('Batas mengisi jurnal ini sudah lewat pukul 23.59. Minta operator membuka kuncinya.', fn () => $this->service()->isi($this->hafida->user, $this->data(['blok' => $kunci]), null));
        $this->assertPelanggaran('Jurnal hanya bisa diisi pada hari pelajarannya.', fn () => $this->service()->isi($this->hafida->user, $this->data(['blok' => $kunci, 'tanggal' => '2026-12-09']), null));
    }

    public function test_dua_simpan_bersamaan_menjadi_galat_field(): void
    {
        PertemuanKelas::creating(function (PertemuanKelas $jurnal): void {
            DB::table('pertemuan_kelas')->insert([...$jurnal->only(['semester_id', 'tanggal', 'jam_mulai_ke', 'jam_selesai_ke', 'mulai', 'selesai', 'rombel_id', 'mata_pelajaran_id', 'ptk_id']), 'status' => 'terlaksana']);
        });

        $this->assertValidationError('blok', 'Jurnal pertemuan ini baru saja disimpan guru lain. Muat ulang halaman, lalu simpan lagi.', fn () => $this->isi($this->hafida, 1));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_urutan_kunci_tanpa_kunci_identitas_dan_tanpa_menulis_presensi_harian(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 11:30:00', 'Asia/Jakarta'));
        // skorsing_siswa dikunci bersama paling akhir (kontrak SkorsingPresensi, S2 skorsing); penulis skorsing tidak mengunci tabel presensi, jadi tidak ada siklus.
        $this->assertUrutanKunci(['semester', 'penugasan_mengajar', 'pertemuan_kelas', 'skorsing_siswa'], fn () => $this->isi($this->hafida, 1));
        $this->assertUrutanKunci(['semester', 'penugasan_mengajar', 'pertemuan_kelas', 'kehadiran_kelas', 'skorsing_siswa'], fn () => $this->isi($this->darto, 1, denganFoto: false));
        $this->assertUrutanKunci(['semester', 'kelompok_mapel_pilihan', 'pertemuan_kelas', 'skorsing_siswa'], fn () => $this->isi($this->sari, 6));
        $this->assertUrutanKunci(['semester', 'kelompok_mapel_pilihan', 'pertemuan_kelas', 'kehadiran_kelas', 'skorsing_siswa'], fn () => $this->isi($this->sari, 6, denganFoto: false));
    }

    public function test_rombel_dan_kelompok_yang_dipakai_jurnal_tidak_bisa_dihapus(): void
    {
        $xc = app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => 10, 'penanda' => 'C']);
        PertemuanKelas::factory()->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $xc->id, 'ptk_id' => $this->hafida->id]);
        $this->assertPelanggaranAkademik('Rombel X-C sudah dipakai oleh 1 jurnal mengajar dan tidak bisa dihapus.', fn () => app(RombelService::class)->delete($xc));

        $xd = app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => 10, 'penanda' => 'D']);
        $jurnalKelompok = PertemuanKelas::factory()->kelompok($this->pjok)->create(['ptk_id' => $this->sari->id]);
        KehadiranKelas::query()->create(['pertemuan_kelas_id' => $jurnalKelompok->id, 'siswa_id' => $this->andi->id, 'rombel_id' => $xd->id, 'status' => 'hadir']);
        $this->assertPelanggaranAkademik('Rombel X-D sudah dipakai oleh 1 catatan kehadiran di kelas dan tidak bisa dihapus.', fn () => app(RombelService::class)->delete($xd));

        $pjok2 = KelompokMapelPilihan::factory()->create(['semester_id' => $this->ganjil->id, 'tingkat' => Tingkat::X, 'mata_pelajaran_id' => $this->pjok->mata_pelajaran_id, 'nama' => 'PJOK 2', 'nomor' => 2, 'ptk_id' => $this->sari->id, 'jp' => 1]);
        PertemuanKelas::factory()->kelompok($pjok2)->create(['ptk_id' => $this->sari->id]);
        $this->assertPelanggaranAkademik('Kelompok PJOK 2 sudah dipakai oleh 1 jurnal mengajar dan tidak bisa dihapus.', fn () => app(KelompokMapelPilihanService::class)->hapus($this->operator, $pjok2));
    }

    public function test_form_basi_menyebut_pengubah_terakhir_dan_pesan_sendiri_kalau_itu_dirinya(): void
    {
        $this->isi($this->darto, 1);
        $this->assertValidationError('blok', 'Jurnal sudah tersimpan. Muat ulang untuk melihat isinya.', fn () => $this->isi($this->darto, 1, ['versi' => null]));

        $this->travel(1)->minutes();
        PertemuanKelas::query()->update(['diubah_oleh' => $this->operator->id, 'updated_at' => now()]);

        $this->assertValidationError('blok', "Jurnal ini baru saja disimpan oleh {$this->operator->name}. Muat ulang untuk melihat isinya.", fn () => $this->isi($this->hafida, 1, ['versi' => null]));
        $this->assertValidationError('blok', "Jurnal ini baru saja disimpan oleh {$this->operator->name}. Muat ulang untuk melihat isinya.", fn () => $this->isi($this->darto, 1, ['versi' => null]));
    }

    public function test_simpan_dari_form_basi_ditolak_dengan_nama_pengisinya(): void
    {
        $this->assertValidationError('blok', 'Jurnal ini baru saja disimpan oleh Darto. Muat ulang untuk melihat isinya.', function (): void {
            $this->isi($this->darto, 1);
            $this->isi($this->hafida, 1, ['versi' => null]);
        });

        $versiLama = $this->versi($this->hafida, 1);
        $this->travel(1)->minutes();
        $this->isi($this->darto, 1, ['materi' => 'Rumus abc'], denganFoto: false);

        $this->assertValidationError('blok', 'Jurnal ini baru saja disimpan oleh Darto. Muat ulang untuk melihat isinya.', fn () => $this->isi($this->hafida, 1, ['versi' => $versiLama, 'materi' => 'Basi'], denganFoto: false));
        $this->assertSame('Rumus abc', PertemuanKelas::query()->sole()->materi);

        $this->isi($this->hafida, 1, ['materi' => 'Terbaru'], denganFoto: false);
        $this->assertSame('Terbaru', PertemuanKelas::query()->sole()->materi);
    }

    public function test_versi_berubah_walau_hanya_kehadiran_yang_berubah(): void
    {
        $this->isi($this->hafida, 1);
        $versiLama = $this->versi($this->hafida, 1);
        $this->travel(1)->minutes();

        $this->isi($this->hafida, 1, ['kehadiran' => [$this->budi->id => 'izin']], denganFoto: false);

        $this->assertNotSame($versiLama, $this->versi($this->hafida, 1));
    }

    public function test_terlaksana_baru_bisa_disimpan_15_menit_sebelum_blok_dimulai(): void
    {
        $this->assertPelanggaran(
            'Jurnal terlaksana bisa disimpan mulai pukul 08.15, 15 menit sebelum jam pelajaran dimulai, sampai pukul 23.59. Kalau pertemuan ini tidak terlaksana, pilih Tidak terlaksana.',
            fn () => $this->isi($this->hafida, 3),
        );
        $this->assertSame(0, PertemuanKelas::query()->count());

        $tidakTerlaksana = $this->isi($this->hafida, 3, ['status' => 'tidak_terlaksana', 'alasan' => 'dinas'], denganFoto: false);
        $this->assertSame('tidak_terlaksana', $tidakTerlaksana->status->value);

        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:15:00', 'Asia/Jakarta'));
        $this->assertSame('terlaksana', $this->isi($this->hafida, 3)->status->value);
    }

    public function test_penugasan_yang_hilang_saat_dikunci_ditolak(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if (preg_match('/from `semester`.*lock in share mode$/', $query->sql) === 1 && PenugasanMengajar::query()->where('ptk_id', $this->darto->id)->where('mata_pelajaran_id', $this->mtk->id)->exists()) {
                $penugasan = $this->penugasanDari($this->darto);
                DB::table('entri_roster')->where('penugasan_mengajar_id', $penugasan->id)->delete();
                DB::table('penugasan_mengajar')->where('id', $penugasan->id)->delete();
            }
        });

        $this->assertPelanggaran('Penugasan jam ini baru saja berubah. Muat ulang halaman, lalu simpan lagi.', fn () => $this->isi($this->hafida, 1));
        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_penugasan_yang_dipakai_jurnal_tidak_bisa_dihapus(): void
    {
        $penugasan = $this->penugasanContoh($this->xb, $this->mtk, $this->darto);
        PertemuanKelas::factory()->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $this->xb->id, 'mata_pelajaran_id' => $this->mtk->id, 'ptk_id' => $this->darto->id, 'penugasan_mengajar_id' => $penugasan->id]);

        $this->assertPelanggaranAkademik('Penugasan ini sudah dipakai oleh 1 jurnal mengajar dan tidak bisa dihapus. Akhiri saja penugasannya.', fn () => app(PenugasanMengajarService::class)->hapus($this->operator, $penugasan));
    }

    /**
     * Isi jurnal seperti dari form yang baru dibuka: versinya versi jurnal
     * blok saat ini, kecuali $ubah menyebut versi lain.
     *
     * @param  array<string, mixed>  $ubah
     */
    private function isi(Ptk $guru, int $jamKe, array $ubah = [], bool $denganFoto = true, ?UploadedFile $foto = null): PertemuanKelas
    {
        return $this->service()->isi(
            $guru->user,
            $this->data(['blok' => $this->blokContoh($guru, $jamKe)->kunci(), 'versi' => $this->versi($guru, $jamKe), ...$ubah]),
            $foto ?? ($denganFoto ? $this->fotoContoh() : null),
        );
    }

    private function versi(Ptk $guru, int $jamKe): ?string
    {
        return $this->blokContoh($guru, $jamKe)->jurnal?->updated_at?->format('Y-m-d H:i:s');
    }

    /**
     * @param  array<string, mixed>  $ubah
     * @return array<string, mixed>
     */
    private function data(array $ubah = []): array
    {
        return [
            'tanggal' => '2026-12-07',
            'blok' => '',
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'alasan' => null,
            'keterangan_alasan' => null,
            'kehadiran' => [],
            ...$ubah,
        ];
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }

    /**
     * @return array<string, mixed>
     */
    private function barisJurnal(PertemuanKelas $jurnal): array
    {
        $baris = (array) DB::table('pertemuan_kelas')->where('id', $jurnal->id)->first();

        return array_diff_key($baris, array_flip(['id', 'alasan', 'keterangan_alasan', 'asal_alasan', 'foto_bukti', 'created_at', 'updated_at']));
    }

    /**
     * Nama, rombel, status, dan penanda setiap baris kehadiran, urut nama.
     *
     * @return list<array{string, string, string, string|null}>
     */
    private function kehadiran(PertemuanKelas $jurnal): array
    {
        return KehadiranKelas::query()
            ->with(['siswa.user', 'rombel'])
            ->where('pertemuan_kelas_id', $jurnal->id)
            ->get()
            ->map(fn (KehadiranKelas $baris): array => [$baris->siswa->user->name, $baris->rombel->nama, $baris->status->value, $baris->penanda?->value])
            ->sortBy(fn (array $baris): string => $baris[0])
            ->values()
            ->all();
    }

    private function penugasanDari(Ptk $guru): PenugasanMengajar
    {
        return PenugasanMengajar::query()->where('ptk_id', $guru->id)->where('rombel_id', $this->xa->id)->where('mata_pelajaran_id', $this->mtk->id)->sole();
    }

    private function presensiHarian(Siswa $siswa, StatusPresensi $status, ?string $jamMasuk): void
    {
        PresensiHarian::factory()->create([
            'kelompok' => KelompokPresensi::Siswa,
            'siswa_id' => $siswa->id,
            'tanggal' => '2026-12-07',
            'status' => $status,
            'jam_masuk' => $jamMasuk,
            'menit_terlambat' => $jamMasuk === null ? null : 0,
            'sumber' => $jamMasuk === null ? SumberPresensi::Manual : SumberPresensi::Scan,
            'rombel_id' => $this->xa->id,
        ]);
    }

    /**
     * Tabel dari setiap baca berkunci, sesuai urutan kunci pertamanya; tanpa
     * kunci identitas, tanpa mengunci siswa, dan tanpa menulis
     * presensi_harian.
     *
     * @param  list<string>  $harapan
     */
    private function assertUrutanKunci(array $harapan, Closure $operasi): void
    {
        $tabel = [];
        $sql = [];
        DB::listen(function (QueryExecuted $query) use (&$tabel, &$sql): void {
            $sql[] = $query->sql;

            if (preg_match('/(for update|lock in share mode)\s*$/i', $query->sql) === 1 && preg_match('/\bfrom `(\w+)`/', $query->sql, $cocok) === 1 && ! in_array($cocok[1], $tabel, true)) {
                $tabel[] = $cocok[1];
            }
        });

        $operasi();

        $this->assertSame($harapan, $tabel);

        foreach ($sql as $kalimat) {
            $this->assertStringNotContainsString('kunci_identitas', $kalimat);
            $this->assertDoesNotMatchRegularExpression('/^(insert into|update|delete from) `presensi_harian`/', $kalimat);
        }
    }

    private function assertValidationError(string $field, string $pesan, Closure $operasi): void
    {
        try {
            $operasi();
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [$pesan]], array_intersect_key($exception->errors(), [$field => true]), 'Galat: '.json_encode($exception->errors()));

            return;
        }

        $this->fail("Seharusnya ada galat di [{$field}].");
    }

    private function assertPelanggaran(string $pesan, Closure $operasi): void
    {
        try {
            $operasi();
            $this->fail("Seharusnya ditolak: {$pesan}");
        } catch (PelanggaranAturanPresensi $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    private function assertPelanggaranAkademik(string $pesan, Closure $operasi): void
    {
        try {
            $operasi();
            $this->fail("Seharusnya ditolak: {$pesan}");
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    private function service(): JurnalMengajarService
    {
        return app(JurnalMengajarService::class);
    }
}
