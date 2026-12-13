<?php

namespace Tests\Feature\Domains\Attendance\Events;

use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Events\KehadiranKelasBerubah;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PenutupanJurnalService;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * KehadiranKelasBerubah: dipancarkan sekali per pemanggilan Service, hanya
 * kalau ada siswa yang kehadiran kelasnya ditulis, dan baru sesudah commit.
 * Jadwal contoh JadwalMengajarContoh: Senin 7 Desember 2026, jam ke-1 (07.00
 * sampai 08.30) X-A Matematika dengan Andi, Budi, dan Citra.
 */
class KehadiranKelasBerubahTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    /**
     * @var list<array{string, list<int>}>
     */
    private array $kejadian = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->forgetInstance(CatatanKesehatan::class);
        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->jurnal_mulai_berlaku = '2026-12-07';
        $pengaturan->save();
        Event::listen(KehadiranKelasBerubah::class, function (KehadiranKelasBerubah $event): void {
            $this->kejadian[] = [$event->tanggal, $event->siswaId];
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_menyimpan_jurnal_baru_memancarkan_satu_event_untuk_semua_siswa_yang_barisnya_dibuat(): void
    {
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'sakit']);

        $this->assertSame([['2026-12-07', $this->urut([$this->andi, $this->budi, $this->citra])]], $this->kejadian);
    }

    public function test_menyimpan_ulang_hanya_memancarkan_siswa_yang_statusnya_berubah(): void
    {
        $blok = $this->blokContoh($this->hafida, 1);
        $this->isi($this->hafida, $blok, [$this->andi->id => 'sakit']);
        $this->kejadian = [];

        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'sakit']);
        $this->assertSame([], $this->kejadian);

        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'izin', $this->citra->id => 'tidak_hadir']);
        $this->assertSame([['2026-12-07', $this->urut([$this->andi, $this->citra])]], $this->kejadian);
    }

    public function test_jurnal_yang_diubah_menjadi_tidak_terlaksana_memancarkan_siswa_yang_barisnya_dihapus(): void
    {
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1));
        $this->kejadian = [];

        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), ['status' => 'tidak_terlaksana', 'alasan' => 'rapat'], denganFoto: false);

        $this->assertSame([['2026-12-07', $this->urut([$this->andi, $this->budi, $this->citra])]], $this->kejadian);
    }

    public function test_jurnal_tidak_terlaksana_tanpa_baris_kehadiran_tidak_memancarkan_apa_apa(): void
    {
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), ['status' => 'tidak_terlaksana', 'alasan' => 'rapat'], denganFoto: false);

        $this->assertSame([], $this->kejadian);
    }

    public function test_penutupan_memancarkan_satu_event_untuk_siswa_yang_ditetapkan_alpa_atau_bolos(): void
    {
        PresensiHarian::factory()->create(['siswa_id' => $this->andi->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '08:00:00']);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir', $this->citra->id => 'tidak_hadir']);
        $this->kejadian = [];

        $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([['2026-12-07', $this->urut([$this->andi, $this->citra])]], $this->kejadian);
    }

    public function test_penutupan_tanpa_baris_tidak_hadir_tidak_memancarkan_apa_apa(): void
    {
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'sakit']);
        $this->kejadian = [];

        $this->tutup('2026-12-08 00:10:00');

        $this->assertSame([], $this->kejadian);
    }

    public function test_koreksi_gerbang_yang_mengubah_kehadiran_kelas_memancarkan_siswa_itu_saja(): void
    {
        $citra = PresensiHarian::factory()->create(['siswa_id' => $this->citra->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->citra->id => 'tidak_hadir']);
        $this->tutup('2026-12-08 00:10:00');
        $this->kejadian = [];

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $citra, ['status' => 'hadir', 'jam_masuk' => '07:00', 'alasan' => 'Lupa scan, ternyata masuk.']);

        $this->assertSame([['2026-12-07', [$this->citra->id]]], $this->kejadian);
    }

    public function test_koreksi_gerbang_tanpa_perubahan_kehadiran_kelas_tidak_memancarkan_apa_apa(): void
    {
        $budi = PresensiHarian::factory()->create(['siswa_id' => $this->budi->id, 'tanggal' => '2026-12-07', 'status' => StatusPresensi::Alpa, 'jam_masuk' => null, 'menit_terlambat' => null]);
        $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->budi->id => 'izin']);
        $this->tutup('2026-12-08 00:10:00');
        $this->kejadian = [];

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
        app(PresensiGerbangService::class)->koreksi($this->operator, $budi, ['status' => 'dispensasi', 'keterangan' => 'Lomba debat', 'alasan' => 'Surat tugas datang.']);

        $this->assertSame([], $this->kejadian);
    }

    public function test_jurnal_tanggal_lewat_yang_dibuka_lagi_memancarkan_dari_penyimpanan_dan_dari_penetapan_alpa_bolos(): void
    {
        $blok = $this->blokContoh($this->hafida, 1);
        $this->isi($this->hafida, $blok, [$this->andi->id => 'hadir']);
        $this->tutup('2026-12-08 00:10:00');
        $jurnal = PertemuanKelas::query()->where('jam_mulai_ke', 1)->sole();
        app(JurnalMengajarService::class)->bukaKunci($this->operator, $jurnal, ['alasan' => 'Guru salah isi.']);
        $this->kejadian = [];

        app(JurnalMengajarService::class)->isi($this->hafida->user, [
            'tanggal' => '2026-12-07',
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($jurnal->refresh()),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => [$this->andi->id => 'tidak_hadir'],
        ], null);

        $this->assertSame([['2026-12-07', [$this->andi->id]], ['2026-12-07', [$this->andi->id]]], $this->kejadian);
    }

    public function test_tidak_ada_event_kalau_transaksi_pemanggil_dibatalkan(): void
    {
        try {
            DB::transaction(function (): void {
                $this->isi($this->hafida, $this->blokContoh($this->hafida, 1), [$this->andi->id => 'tidak_hadir']);

                throw new RuntimeException('batal');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->kejadian);
    }

    /**
     * @param  list<Siswa>  $siswa
     * @return list<int>
     */
    private function urut(array $siswa): array
    {
        $id = array_map(fn (Siswa $satu): int => (int) $satu->id, $siswa);
        sort($id);

        return $id;
    }

    /**
     * @return list<array{tanggal: string, ada_pelajaran: bool, tidak_terisi: int, alpa: int, bolos: int}>
     */
    private function tutup(string $waktu): array
    {
        $this->travelTo(CarbonImmutable::parse($waktu, 'Asia/Jakarta'));

        return app(PenutupanJurnalService::class)->jalankan();
    }

    /**
     * @param  array<int|string, string>  $kehadiran  status per siswa; untuk tidak terlaksana berisi status dan alasan
     */
    private function isi(Ptk $guru, BlokPertemuan $blok, array $kehadiran = [], bool $denganFoto = true): void
    {
        $status = $kehadiran['status'] ?? 'terlaksana';
        $data = [
            'tanggal' => $blok->tanggal,
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => $status,
        ];

        if ($status === 'terlaksana') {
            $data += ['materi' => 'Persamaan kuadrat', 'kehadiran' => $kehadiran];
        } else {
            $data += ['alasan' => $kehadiran['alasan']];
        }

        app(JurnalMengajarService::class)->isi($guru->user, $data, $denganFoto ? $this->fotoContoh() : null);
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }
}
