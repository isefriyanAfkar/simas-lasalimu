<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\RekapPresensiKelas;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * RekapPresensiKelas dengan jadwal contoh JadwalMengajarContoh (Senin 7
 * Desember 2026). Jurnal mulai berlaku 7 Desember 2026; Senin itu ditutup
 * pada 8 Desember 00.10.
 */
class RekapPresensiKelasTest extends TestCase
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
    }

    public function test_per_siswa_memakai_rombel_saat_dicatat_dan_tidak_hadir_menjadi_alpa_sesudah_ditutup(): void
    {
        $this->pukul('11:30');
        $this->isi($this->hafida, 1, [$this->budi->id => 'tidak_hadir', $this->citra->id => 'sakit']);
        $this->isi($this->darto, 4);
        $this->isi($this->sari, 6, [$this->andi->id => 'izin']);
        PenempatanRombel::query()->where('siswa_id', $this->andi->id)->update(['rombel_id' => $this->xb->id]);

        $this->assertSame([
            ['Andi', 2, 0, 1, 0, 0, 0, 0],
            ['Budi', 1, 0, 0, 0, 1, 0, 0],
            ['Citra', 1, 1, 0, 0, 0, 0, 0],
        ], $this->ringkasSiswa($this->rekap()->perSiswa($this->xa, '2026-12-01', '2026-12-31')));
        $this->assertSame([['Eka', 1, 0, 0, 0, 0, 0, 0]], $this->ringkasSiswa($this->rekap()->perSiswa($this->xb, '2026-12-01', '2026-12-31')));
        $this->assertSame([], $this->rekap()->perSiswa($this->xa, '2026-12-08', '2026-12-31'));

        $this->tutup();

        $this->assertSame(['Budi', 1, 0, 0, 0, 0, 1, 0], $this->ringkasSiswa($this->rekap()->perSiswa($this->xa, '2026-12-01', '2026-12-31'))[1]);
        $this->assertSame([
            [$this->xa->id, $this->xa->nama, 4, 1, 1, 0, 0, 1, 0, 0],
            [$this->xb->id, $this->xb->nama, 1, 0, 0, 0, 0, 0, 0, 0],
        ], array_map(fn (array $baris): array => array_values($baris), $this->rekap()->perRombel('2026-12-01', '2026-12-31')));
    }

    public function test_pertemuan_rombel_menyebut_tukar_tidak_terisi_dan_alasannya(): void
    {
        $this->pukul('10:50');
        app(JurnalMengajarService::class)->tukar($this->hafida->user, [
            'tanggal' => '2026-12-07',
            'sasaran' => 'r'.$this->xb->id.'-m'.$this->mtk->id,
            'jam_mulai_ke' => 6,
            'jam_selesai_ke' => 6,
            'asli_tanggal' => '2026-12-07',
            'asli_blok' => $this->blokContoh($this->hafida, 3)->kunci(),
            'materi' => 'Persamaan kuadrat',
        ], $this->fotoContoh());
        $this->tutup();
        $bk = PertemuanKelas::query()->where('rombel_id', $this->xb->id)->where('jam_mulai_ke', 5)->sole();
        app(JurnalMengajarService::class)->isiAlasan($this->operator, $bk, ['alasan' => 'dinas']);

        $this->assertSame([
            ['tanggal' => '2026-12-07', 'jam' => 'Jam ke-3', 'mapel' => 'Matematika', 'guru' => 'Hafida', 'status' => 'Ditukar', 'keterangan' => 'Ditukar ke Senin, 7 Desember 2026 jam ke-6'],
            ['tanggal' => '2026-12-07', 'jam' => 'Jam ke-5', 'mapel' => 'Bimbingan Konseling', 'guru' => 'Sari', 'status' => 'Tidak terisi', 'keterangan' => 'Tugas dinas'],
            ['tanggal' => '2026-12-07', 'jam' => 'Jam ke-6', 'mapel' => 'Matematika', 'guru' => 'Hafida', 'status' => 'Terlaksana', 'keterangan' => null],
        ], $this->rekap()->pertemuanRombel($this->xb, '2026-12-01', '2026-12-31'));
        $this->assertSame(
            ['Jam ke-1–2 Tidak terisi Belum ada alasan', 'Jam ke-4 Tidak terisi Belum ada alasan'],
            array_map(fn (array $baris): string => "{$baris['jam']} {$baris['status']} {$baris['keterangan']}", $this->rekap()->pertemuanRombel($this->xa, '2026-12-07', '2026-12-07')),
        );
    }

    public function test_jam_tidak_terisi_per_guru_membaca_semua_guru_blok_dari_jadwal_bukan_ptk_id(): void
    {
        $this->pukul('08:20');
        $this->isi($this->hafida, 3);
        app(JurnalMengajarService::class)->tunjukPengganti($this->operator, [
            'tanggal' => '2026-12-07',
            'ptk_asal_id' => $this->sari->id,
            'blok' => $this->blokContoh($this->sari, 5)->kunci(),
            'ptk_pengganti_id' => $this->hafida->id,
            'alasan' => 'dinas',
        ]);
        $this->tutup();

        $this->assertSame([$this->darto->id], PertemuanKelas::query()->where('jam_mulai_ke', 1)->pluck('ptk_id')->all());
        $this->assertSame([
            ['ptk_id' => $this->darto->id, 'nama' => 'Darto', 'blok' => 2, 'jam' => 3],
            ['ptk_id' => $this->hafida->id, 'nama' => 'Hafida', 'blok' => 2, 'jam' => 3],
            ['ptk_id' => $this->sari->id, 'nama' => 'Sari', 'blok' => 1, 'jam' => 1],
        ], $this->rekap()->jamTidakTerisiPerGuru('2026-12-01', '2026-12-31'));
        $this->assertSame([], $this->rekap()->jamTidakTerisiPerGuru('2026-12-08', '2026-12-31'));
    }

    public function test_alpa_dan_bolos_per_tanggal(): void
    {
        PresensiHarian::factory()->create(['siswa_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '08:29:00', 'rombel_id' => $this->xa->id]);
        $this->pukul('11:30');
        $this->isi($this->hafida, 1, [$this->andi->id => 'tidak_hadir', $this->budi->id => 'tidak_hadir', $this->citra->id => 'sakit']);
        $this->tutup();

        $this->assertSame([
            ['tanggal' => '2026-12-07', 'jam' => 'Jam ke-1–2', 'nama' => 'Andi', 'rombel' => $this->xa->nama, 'mapel' => 'Matematika', 'status' => 'Bolos'],
            ['tanggal' => '2026-12-07', 'jam' => 'Jam ke-1–2', 'nama' => 'Budi', 'rombel' => $this->xa->nama, 'mapel' => 'Matematika', 'status' => 'Alpa'],
        ], $this->rekap()->alpaBolos('2026-12-01', '2026-12-31'));
        $this->assertCount(2, $this->rekap()->alpaBolos('2026-12-01', '2026-12-31', $this->xa));
        $this->assertSame([], $this->rekap()->alpaBolos('2026-12-01', '2026-12-31', $this->xb));
    }

    public function test_daftar_rinci_paling_panjang_62_hari_dan_ringkasan_186_hari(): void
    {
        $this->assertSame([], $this->rekap()->pertemuanRombel($this->xa, '2026-10-01', '2026-12-01'));
        $this->assertGalat('Daftar rinci paling panjang 62 hari. Persempit rentang tanggalnya.', fn () => $this->rekap()->pertemuanRombel($this->xa, '2026-10-01', '2026-12-02'));
        $this->assertGalat('Daftar rinci paling panjang 62 hari. Persempit rentang tanggalnya.', fn () => $this->rekap()->alpaBolos('2026-10-01', '2026-12-02'));

        $this->assertSame([], $this->rekap()->perSiswa($this->xa, '2026-07-13', '2027-01-14'));
        $this->assertGalat('Ringkasan paling panjang 186 hari (satu semester). Persempit rentang tanggalnya.', fn () => $this->rekap()->perSiswa($this->xa, '2026-07-13', '2027-01-15'));
        $this->assertGalat('Ringkasan paling panjang 186 hari (satu semester). Persempit rentang tanggalnya.', fn () => $this->rekap()->perRombel('2026-07-13', '2027-01-15'));
        $this->assertGalat('Ringkasan paling panjang 186 hari (satu semester). Persempit rentang tanggalnya.', fn () => $this->rekap()->jamTidakTerisiPerGuru('2026-07-13', '2027-01-15'));

        $this->assertGalat('Tanggal akhir tidak boleh sebelum tanggal awal.', fn () => $this->rekap()->perSiswa($this->xa, '2026-12-07', '2026-12-06'));
        $this->assertGalat('Tanggal tidak valid.', fn () => $this->rekap()->perSiswa($this->xa, '2026-13-01', '2026-12-06'));
    }

    public function test_ringkasan_per_siswa_satu_semester_memakai_jumlah_query_yang_sama_untuk_3_dan_12_siswa(): void
    {
        $this->kehadiranBuatan($this->xa, 3);
        $sedikit = $this->hitungQuery(fn () => $this->rekap()->perSiswa($this->xa, '2026-07-13', '2026-12-31'));
        $this->kehadiranBuatan($this->xa, 9, '2026-11-03');

        $this->assertCount(12, $this->rekap()->perSiswa($this->xa, '2026-07-13', '2026-12-31'));
        $this->assertSame($sedikit, $this->hitungQuery(fn () => $this->rekap()->perSiswa($this->xa, '2026-07-13', '2026-12-31')));
    }

    public function test_per_rombel_memakai_jumlah_query_yang_sama_untuk_3_dan_15_rombel(): void
    {
        foreach (range(1, 3) as $nomor) {
            $this->kehadiranBuatan($this->rombelBaru($nomor), 1);
        }

        $sedikit = $this->hitungQuery(fn () => $this->rekap()->perRombel('2026-07-13', '2026-12-31'));

        foreach (range(4, 15) as $nomor) {
            $this->kehadiranBuatan($this->rombelBaru($nomor), 1);
        }

        $this->assertCount(15, $this->rekap()->perRombel('2026-07-13', '2026-12-31'));
        $this->assertSame($sedikit, $this->hitungQuery(fn () => $this->rekap()->perRombel('2026-07-13', '2026-12-31')));
    }

    public function test_kehadiran_gerbang_satu_semester_untuk_rapor(): void
    {
        foreach ([
            [$this->andi, '2026-07-10', StatusPresensi::Alpa],
            [$this->andi, '2026-11-02', StatusPresensi::Sakit],
            [$this->andi, '2026-11-03', StatusPresensi::Izin],
            [$this->andi, '2026-11-04', StatusPresensi::Alpa],
            [$this->andi, '2026-11-05', StatusPresensi::Hadir],
            [$this->andi, '2026-11-06', StatusPresensi::Bolos],
            [$this->andi, '2026-11-09', StatusPresensi::Bolos],
            [$this->andi, '2026-11-10', StatusPresensi::Dispensasi],
            [$this->budi, '2026-11-02', StatusPresensi::Sakit],
            [$this->budi, '2026-11-03', StatusPresensi::Dispensasi],
            [$this->eka, '2026-11-02', StatusPresensi::Alpa],
        ] as [$siswa, $tanggal, $status]) {
            PresensiHarian::factory()->create(['siswa_id' => $siswa->id, 'tanggal' => $tanggal, 'status' => $status, 'rombel_id' => $siswa->is($this->eka) ? $this->xb->id : $this->xa->id]);
        }

        $this->assertSame([
            [$this->andi->id, 1, 1, 1, 2],
            [$this->budi->id, 1, 0, 0, 0],
        ], array_map(fn (array $baris): array => [$baris['siswa_id'], $baris['sakit'], $baris['izin'], $baris['alpa'], $baris['bolos'] ?? null], $this->rekap()->gerbangSemester($this->xa)));
    }

    public function test_kehadiran_gerbang_semester_memuat_hari_skorsing_dan_mengeluarkan_catatannya(): void
    {
        SkorsingSiswa::factory()->create(['siswa_id' => $this->andi->id, 'rombel_id' => $this->xa->id, 'tanggal_mulai' => '2026-11-02', 'tanggal_selesai' => '2026-11-03']);

        foreach ([['2026-11-02', StatusPresensi::Sakit], ['2026-11-04', StatusPresensi::Alpa]] as [$tanggal, $status]) {
            PresensiHarian::factory()->create(['siswa_id' => $this->andi->id, 'tanggal' => $tanggal, 'status' => $status, 'rombel_id' => $this->xa->id]);
        }

        $this->assertSame(
            [[$this->andi->id, 0, 1, 2]],
            array_map(fn (array $baris): array => [$baris['siswa_id'], $baris['sakit'], $baris['alpa'], $baris['skorsing']], $this->rekap()->gerbangSemester($this->xa)),
        );
    }

    private function pukul(string $jam): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-07 {$jam}:00", 'Asia/Jakarta'));
    }

    private function tutup(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:10:00', 'Asia/Jakarta'));
        app(PenutupanJurnalService::class)->jalankan();
    }

    /**
     * @param  array<int, string>  $kehadiran
     */
    private function isi(Ptk $guru, int $jamKe, array $kehadiran = []): void
    {
        $blok = $this->blokContoh($guru, $jamKe);
        app(JurnalMengajarService::class)->isi($guru->user, [
            'tanggal' => $blok->tanggal,
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => $kehadiran,
        ], $this->fotoContoh());
    }

    /**
     * @param  list<array<string, mixed>>  $baris
     * @return list<list<mixed>>
     */
    private function ringkasSiswa(array $baris): array
    {
        return array_map(fn (array $satu): array => [$satu['nama'], $satu['hadir'], $satu['sakit'], $satu['izin'], $satu['dispensasi'], $satu['tidak_hadir'], $satu['alpa'], $satu['bolos']], $baris);
    }

    /**
     * $jumlah siswa baru, masing-masing dengan satu kehadiran hadir di
     * rombel itu pada sebuah jurnal tanggal itu.
     */
    private function kehadiranBuatan(Rombel $rombel, int $jumlah, string $tanggal = '2026-11-02'): void
    {
        $jurnal = PertemuanKelas::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tanggal' => $tanggal,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $this->mtk->id,
            'ptk_id' => $this->hafida->id,
        ]);

        foreach (range(1, $jumlah) as $urutan) {
            KehadiranKelas::query()->create(['pertemuan_kelas_id' => $jurnal->id, 'siswa_id' => Siswa::factory()->create()->id, 'rombel_id' => $rombel->id, 'status' => 'hadir']);
        }
    }

    private function rombelBaru(int $nomor): Rombel
    {
        return app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => 11, 'penanda' => (string) $nomor]);
    }

    private function hitungQuery(callable $baca): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $baca();
        $jumlah = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $jumlah;
    }

    private function assertGalat(string $pesan, callable $baca): void
    {
        try {
            $baca();
            $this->fail("Tidak ditolak: {$pesan}");
        } catch (ValidationException $exception) {
            $this->assertSame([$pesan], $exception->errors()['sampai'] ?? $exception->errors()['dari'] ?? []);
        }
    }

    private function rekap(): RekapPresensiKelas
    {
        return app(RekapPresensiKelas::class);
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
