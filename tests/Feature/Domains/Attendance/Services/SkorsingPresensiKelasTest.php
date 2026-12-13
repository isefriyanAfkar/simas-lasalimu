<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Attendance\Services\PesertaPertemuan;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Attendance\Services\RekapPresensiKelas;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Skorsing mendahului gerbang di presensi kelas: penanda dan status awal
 * peserta, simpan jurnal, penutupan jurnal, penyesuaian dengan gerbang, dan
 * rekap. Jadwal contoh JadwalMengajarContoh (Senin 7 Desember 2026, pukul
 * 07.10); Andi diskors 7 sampai 8 Desember 2026 kalau test-nya
 * menjatuhkannya (diskorsi()). Semua siswa X-A masuk gerbang 06.50.
 */
class SkorsingPresensiKelasTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->jurnal_mulai_berlaku = '2026-12-07';
        $pengaturan->save();

        foreach ([$this->andi, $this->budi, $this->citra, $this->eka] as $siswa) {
            PresensiHarian::factory()->create(['siswa_id' => $siswa->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '06:50:00']);
        }
    }

    /**
     * @return array<string, array{0: StatusPresensi|null}>
     */
    public static function catatanGerbang(): array
    {
        return [
            'hadir' => [StatusPresensi::Hadir],
            'sakit' => [StatusPresensi::Sakit],
            'alpa' => [StatusPresensi::Alpa],
            'tanpa catatan' => [null],
        ];
    }

    #[DataProvider('catatanGerbang')]
    public function test_peserta_yang_diskors_berstatus_awal_skorsing_apa_pun_catatan_gerbangnya(?StatusPresensi $gerbang): void
    {
        PresensiHarian::query()->where('siswa_id', $this->andi->id)->delete();

        if ($gerbang !== null) {
            PresensiHarian::factory()->create(['siswa_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'status' => $gerbang, 'jam_masuk' => $gerbang === StatusPresensi::Hadir ? '06:50:00' : null, 'menit_terlambat' => null]);
        }

        $this->diskorsi($this->andi);

        $this->assertSame(['Andi', 'skorsing', 'skorsing', 'Sedang diskors'], $this->barisPeserta()[0]);
        $this->assertSame(['Budi', 'hadir', null], array_slice($this->barisPeserta()[1], 0, 3));
    }

    public function test_siswa_yang_tidak_diskors_tetap_normal(): void
    {
        $this->assertSame(
            [['Andi', 'hadir', null], ['Budi', 'hadir', null], ['Citra', 'hadir', null]],
            array_map(fn (array $baris): array => array_slice($baris, 0, 3), $this->barisPeserta()),
        );
    }

    public function test_baris_skorsing_tersimpan_yang_skorsingnya_dibatalkan_kembali_ke_status_awal(): void
    {
        $skorsing = $this->diskorsi($this->andi);
        $this->isi($this->hafida);
        $this->assertSame('skorsing', $this->barisPeserta()[0][1]);

        $skorsing->update(['dibatalkan_pada' => now(), 'dibatalkan_oleh' => $this->operator->id, 'alasan_batal' => 'Salah catat']);

        $this->assertSame(['Andi', 'hadir'], array_slice($this->barisPeserta()[0], 0, 2));
    }

    public function test_simpan_jurnal_menetapkan_skorsing_dan_mengabaikan_kiriman_guru_untuk_siswa_diskors(): void
    {
        $this->diskorsi($this->andi);

        $this->isi($this->hafida, [$this->andi->id => 'hadir', $this->budi->id => 'tidak_hadir']);

        $this->assertSame(
            ['Andi skorsing skorsing', 'Budi tidak_hadir guru', 'Citra hadir guru'],
            $this->kehadiranJam(1),
        );

        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        $this->assertSame('Andi skorsing skorsing', $this->kehadiranJam(1)[0]);
    }

    /**
     * Pengganti test S2 "kiriman skorsing untuk siswa yang tidak diskors
     * ditolak": form yang dibuka sebelum BK membatalkan skorsing tidak boleh
     * gagal menyimpan. Kiriman itu diabaikan (dianggap tidak ada kiriman),
     * jadi Budi memakai status awalnya dan siswa lain tersimpan apa adanya.
     */
    public function test_kiriman_skorsing_untuk_siswa_yang_tidak_diskors_diabaikan_dan_siswa_lain_tersimpan(): void
    {
        $this->diskorsi($this->andi);

        $this->isi($this->hafida, [$this->budi->id => 'skorsing', $this->citra->id => 'tidak_hadir']);

        $this->assertSame(1, PertemuanKelas::query()->count());
        $this->assertSame(
            ['Andi skorsing skorsing', 'Budi hadir guru', 'Citra tidak_hadir guru'],
            $this->kehadiranJam(1),
        );
    }

    public function test_kiriman_skorsing_yang_diabaikan_memakai_baris_tersimpan_bukan_skorsing(): void
    {
        $this->isi($this->hafida, [$this->budi->id => 'sakit']);

        $this->isi($this->hafida, [$this->budi->id => 'skorsing', $this->citra->id => 'izin']);

        $this->assertSame(
            ['Andi hadir guru', 'Budi sakit guru', 'Citra izin guru'],
            $this->kehadiranJam(1),
        );
    }

    public function test_kiriman_skorsing_untuk_siswa_yang_skorsingnya_baru_dibatalkan_memakai_status_peserta(): void
    {
        $skorsing = $this->diskorsi($this->andi);
        $this->isi($this->hafida);
        $this->assertSame('Andi skorsing skorsing', $this->kehadiranJam(1)[0]);
        $skorsing->update(['dibatalkan_pada' => now(), 'dibatalkan_oleh' => $this->operator->id, 'alasan_batal' => 'Salah catat']);

        $this->isi($this->hafida, [$this->andi->id => 'skorsing', $this->budi->id => 'izin']);

        $this->assertSame(['Andi hadir guru', 'Budi izin guru', 'Citra hadir guru'], $this->kehadiranJam(1));
    }

    /**
     * Keputusan pengguna: baris Skorsing read-only yang dikirim form untuk
     * siswa yang sudah tidak diskors diperlakukan seperti tidak dikirim
     * (status awal dari penanda gerbang, bukan hadir pilihan guru), pada
     * jurnal baru. Budi dan Citra sakit di gerbang; hanya kiriman Budi
     * "skorsing"; Citra tidak dikirim; siswa lain tersimpan sesuai kiriman.
     */
    public function test_kiriman_skorsing_basi_pada_jurnal_baru_sama_dengan_tidak_dikirim(): void
    {
        $this->sakitDiGerbang($this->budi, $this->citra);

        $this->isi($this->hafida, [$this->budi->id => 'skorsing', $this->andi->id => 'izin']);

        $this->assertSame(
            ['Andi izin guru', 'Budi sakit guru', 'Citra sakit guru'],
            $this->kehadiranJam(1),
        );
    }

    /**
     * Sama, pada jurnal yang sudah ada: Budi tersimpan Skorsing (asal
     * skorsing), skorsingnya dibatalkan, lalu form lama dikirim lagi dengan
     * "skorsing" untuk Budi. Budi mengikuti penanda gerbang (sakit) persis
     * seperti Citra yang tidak dikirim, bukan hadir pilihan guru.
     */
    public function test_kiriman_skorsing_basi_pada_jurnal_yang_ada_sama_dengan_tidak_dikirim(): void
    {
        $skorsing = $this->diskorsi($this->budi);
        $this->isi($this->hafida);
        $this->assertSame('Budi skorsing skorsing', $this->kehadiranJam(1)[1]);
        $skorsing->update(['dibatalkan_pada' => now(), 'dibatalkan_oleh' => $this->operator->id, 'alasan_batal' => 'Salah catat']);
        $this->sakitDiGerbang($this->budi, $this->citra);
        KehadiranKelas::query()->where('siswa_id', $this->citra->id)->update(['status' => 'sakit', 'asal_status' => 'guru']);

        $this->isi($this->hafida, [$this->budi->id => 'skorsing', $this->andi->id => 'izin']);

        $this->assertSame(
            ['Andi izin guru', 'Budi sakit guru', 'Citra sakit guru'],
            $this->kehadiranJam(1),
        );
    }

    public function test_kiriman_skorsing_untuk_siswa_yang_diskors_diterima(): void
    {
        $this->diskorsi($this->andi);

        $this->isi($this->hafida, [$this->andi->id => 'skorsing']);

        $this->assertSame('Andi skorsing skorsing', $this->kehadiranJam(1)[0]);
    }

    public function test_skorsing_yang_dibatalkan_tidak_membuat_siswa_berstatus_skorsing(): void
    {
        SkorsingSiswa::factory()->dibatalkan()->create(['siswa_id' => $this->andi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-08']);

        $this->isi($this->hafida, [$this->andi->id => 'hadir']);

        $this->assertSame('Andi hadir guru', $this->kehadiranJam(1)[0]);
    }

    public function test_penutupan_menjadikan_siswa_diskors_skorsing_bukan_alpa_atau_bolos(): void
    {
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir', $this->budi->id => 'tidak_hadir', $this->citra->id => 'tidak_hadir']);
        $this->diskorsi($this->andi);

        $hasil = $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([[0, 2]], array_map(fn (array $hari): array => [$hari['alpa'], $hari['bolos']], $hasil));
        $this->assertSame(['Andi skorsing skorsing', 'Budi bolos penutupan', 'Citra bolos penutupan'], $this->kehadiranJam(1));
    }

    public function test_penutupan_tanpa_gerbang_tetap_alpa_untuk_siswa_lain_dan_skorsing_untuk_yang_diskors(): void
    {
        PresensiHarian::query()->delete();
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir', $this->budi->id => 'tidak_hadir']);
        $this->diskorsi($this->andi);

        $hasil = $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([[1, 0]], array_map(fn (array $hari): array => [$hari['alpa'], $hari['bolos']], $hasil));
        $this->assertSame(['Andi skorsing skorsing', 'Budi alpa penutupan', 'Citra hadir guru'], $this->kehadiranJam(1));
    }

    /**
     * Cakupan (S3, sudah hijau sejak S2): skorsing yang dicatat Senin 7
     * Desember untuk Senin 14 Desember berlaku saat hari itu tiba, juga di
     * penutupan jurnal; Budi yang tidak hadir tanpa gerbang tetap alpa.
     */
    public function test_skorsing_tanggal_depan_berlaku_di_penutupan_jurnal_saat_hari_itu_tiba(): void
    {
        PresensiHarian::query()->delete();
        SkorsingSiswa::factory()->create(['siswa_id' => $this->andi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-12-14', 'tanggal_selesai' => '2026-12-15']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 07:10:00', 'Asia/Jakarta'));
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir', $this->budi->id => 'tidak_hadir']);

        $hasil = $this->tutup('2026-12-15 00:10:00');

        $hariItu = array_values(array_filter($hasil, fn (array $hari): bool => $hari['tanggal'] === '2026-12-14'));
        $this->assertSame([[1, 0]], array_map(fn (array $hari): array => [$hari['alpa'], $hari['bolos']], $hariItu));
        $this->assertSame(['Andi skorsing skorsing', 'Budi alpa penutupan', 'Citra hadir guru'], $this->kehadiranJam(1));
    }

    public function test_gerbang_yang_dikoreksi_tidak_menyentuh_baris_skorsing_maupun_siswa_yang_diskors(): void
    {
        PresensiHarian::query()->where('siswa_id', $this->budi->id)->delete();
        $budi = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);
        $this->isi($this->hafida, [$this->budi->id => 'tidak_hadir']);
        $this->diskorsi($this->andi);
        $this->isi($this->hafida, [$this->budi->id => 'tidak_hadir']);
        $this->tutup('2026-12-08 00:10:00');
        $this->assertSame(['Andi skorsing skorsing', 'Budi alpa penutupan', 'Citra hadir guru'], $this->kehadiranJam(1));
        $andi = PresensiHarian::query()->where('siswa_id', $this->andi->id)->sole();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));

        foreach ([$andi, $budi] as $rekap) {
            app(PresensiGerbangService::class)->koreksi($this->operator, $rekap, ['status' => 'sakit', 'keterangan' => 'Demam', 'alasan' => 'Surat datang kemudian.']);
        }

        $this->assertSame(['Andi skorsing skorsing', 'Budi sakit penutupan', 'Citra hadir guru'], $this->kehadiranJam(1));
    }

    public function test_siswa_yang_baru_diskors_sesudah_penutupan_tidak_diubah_penyesuaian_gerbang(): void
    {
        $this->isi($this->hafida, [$this->andi->id => 'tidak_hadir']);
        PresensiHarian::query()->where('siswa_id', $this->andi->id)->delete();
        PresensiHarian::factory()->create(['siswa_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);
        $this->tutup('2026-12-08 00:10:00');
        $this->assertSame('Andi alpa penutupan', $this->kehadiranJam(1)[0]);
        $this->diskorsi($this->andi);
        PresensiHarian::query()->where('siswa_id', $this->andi->id)->update(['status' => StatusPresensi::Sakit->value]);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));

        $berubah = app(PenutupanJurnalService::class)->sesuaikanDenganGerbang($this->operator, '2026-12-07', $this->andi->id);

        $this->assertSame(0, $berubah);
        $this->assertSame('Andi alpa penutupan', $this->kehadiranJam(1)[0]);
    }

    public function test_rekap_menghitung_skorsing_per_siswa_dan_per_rombel(): void
    {
        $this->diskorsi($this->andi);
        $this->isi($this->hafida, [$this->budi->id => 'sakit']);

        $perSiswa = app(RekapPresensiKelas::class)->perSiswa($this->xa, '2026-12-01', '2026-12-31');
        $perRombel = app(RekapPresensiKelas::class)->perRombel('2026-12-01', '2026-12-31');

        $this->assertSame(
            [['Andi', 0, 0, 1], ['Budi', 0, 1, 0], ['Citra', 1, 0, 0]],
            array_map(fn (array $baris): array => [$baris['nama'], $baris['hadir'], $baris['sakit'], $baris['skorsing']], $perSiswa),
        );
        $this->assertSame(1, $perRombel[0]['skorsing']);
        $this->assertSame(0, $perSiswa[0]['alpa'] + $perSiswa[0]['bolos'] + $perSiswa[0]['tidak_hadir']);
    }

    /**
     * Nama, status, penanda, dan keterangan penanda setiap peserta jam ke-1.
     *
     * @return list<array{string, string, string|null, string|null}>
     */
    private function barisPeserta(): array
    {
        return array_map(fn (PesertaPertemuan $peserta): array => [
            $peserta->siswa->user->name, $peserta->status->value, $peserta->penanda?->value, $peserta->penanda?->keterangan(),
        ], app(PertemuanGuru::class)->peserta($this->blokContoh($this->hafida, 1)));
    }

    private function sakitDiGerbang(Siswa ...$siswa): void
    {
        foreach ($siswa as $satu) {
            PresensiHarian::query()->where('siswa_id', $satu->id)->delete();
            PresensiHarian::factory()->create(['siswa_id' => $satu->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Sakit, 'jam_masuk' => null, 'menit_terlambat' => null]);
        }
    }

    private function diskorsi(Siswa $siswa): SkorsingSiswa
    {
        return SkorsingSiswa::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-08']);
    }

    /**
     * @param  array<int, string>  $kehadiran
     */
    private function isi(Ptk $guru, array $kehadiran = []): PertemuanKelas
    {
        $blok = $this->blokContoh($guru, 1);

        return app(JurnalMengajarService::class)->isi($guru->user, [
            'tanggal' => $blok->tanggal,
            'blok' => $blok->kunci(),
            'versi' => $blok->jurnal?->updated_at?->format('Y-m-d H:i:s'),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => $kehadiran,
        ], $this->fotoContoh());
    }

    /**
     * "Nama status asal" setiap kehadiran di jurnal jam ke-1, urut nama.
     *
     * @return list<string>
     */
    private function kehadiranJam(int $jamKe): array
    {
        return KehadiranKelas::query()->with('siswa.user')
            ->whereIn('pertemuan_kelas_id', PertemuanKelas::query()->where('jam_mulai_ke', $jamKe)->select('id'))
            ->get()
            ->map(fn (KehadiranKelas $baris): string => $baris->siswa->user->name.' '.$baris->status->value.' '.($baris->asal_status->value ?? '-'))
            ->sort()->values()->all();
    }

    /**
     * @return list<array{tanggal: string, ada_pelajaran: bool, tidak_terisi: int, alpa: int, bolos: int}>
     */
    private function tutup(string $waktu): array
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));

        return app(PenutupanJurnalService::class)->jalankan();
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
