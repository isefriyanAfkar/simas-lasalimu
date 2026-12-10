<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\WaktuSekolah;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Tukar jam (mengajar di luar jadwal): JurnalMengajarService::tukar dan
 * pembacanya di PertemuanGuru, dengan jadwal contoh JadwalMengajarContoh
 * (Senin 7 Desember 2026) ditambah roster Selasa: X-B Matematika jam ke-2
 * dan X-A Matematika jam ke-3 (Hafida). Hafida mengajar X-B di jam ke-6
 * hari ini sebagai ganti jam Selasa.
 */
class TukarJamTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();

        foreach ([[2, $this->xb], [3, $this->xa]] as [$jamKe, $rombel]) {
            EntriRoster::factory()->create([
                'versi_roster_id' => VersiRoster::query()->sole()->id,
                'hari' => Hari::Selasa,
                'jam_ke' => $jamKe,
                'penugasan_mengajar_id' => $this->penugasanHafida($rombel->id)->id,
            ]);
        }

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:50:00', 'Asia/Jakarta'));
    }

    public function test_tukar_menyimpan_jurnal_hari_ini_dan_jam_asli_yang_tertaut(): void
    {
        $jurnal = $this->tukar(['kehadiran' => [$this->eka->id => 'izin']])->refresh();
        $asli = PertemuanKelas::query()->whereKeyNot($jurnal->id)->sole();

        $this->assertSame(
            ['2026-12-07', 6, 6, '11:00:00', '11:45:00', 'tukar', 'terlaksana', $this->xb->id, $this->mtk->id, $this->hafida->id, $this->penugasanHafida($this->xb->id)->id],
            [$jurnal->tanggal->toDateString(), $jurnal->jam_mulai_ke, $jurnal->jam_selesai_ke, $jurnal->mulai, $jurnal->selesai, $jurnal->jenis->value, $jurnal->status->value, $jurnal->rombel_id, $jurnal->mata_pelajaran_id, $jurnal->ptk_id, $jurnal->penugasan_mengajar_id],
        );
        $this->assertSame(
            ['2026-12-08', 2, 2, '07:45:00', 'terjadwal', 'ditukar', $jurnal->id, $this->xb->id, $this->hafida->id, null],
            [$asli->tanggal->toDateString(), $asli->jam_mulai_ke, $asli->jam_selesai_ke, $asli->mulai, $asli->jenis->value, $asli->status->value, $asli->ditukar_ke_id, $asli->rombel_id, $asli->ptk_id, $asli->materi],
        );
        $this->assertSame([[$this->eka->id, 'izin']], KehadiranKelas::query()->get()->map(fn (KehadiranKelas $baris): array => [$baris->siswa_id, $baris->status->value])->all());
        $this->assertSame(1, Activity::query()->where('event', 'jam_ditukar')->where('causer_id', $this->hafida->user_id)->count());
    }

    public function test_jurnal_tukar_tampil_di_hari_ini_dan_diubah_lewat_isi(): void
    {
        $this->tukar();
        $blok = $this->blokContoh($this->hafida, 6);

        $this->assertSame([1, 3, 6], array_map(fn (BlokPertemuan $satu): int => $satu->jamMulaiKe, app(PertemuanGuru::class)->hariIni($this->hafida)->blok));
        $this->assertTrue($blok->diLuarJadwal());
        $this->assertSame(['X-B · Matematika', 'Jam ke-6', '11.00–11.45'], [$blok->label(), $blok->jam(), $blok->pukul()]);
        $this->assertFalse($this->blokContoh($this->hafida, 3)->diLuarJadwal());

        $this->travel(1)->minutes();
        $this->isi($blok, ['materi' => 'Rumus abc']);
        $this->assertSame('Rumus abc', PertemuanKelas::query()->where('jenis', 'tukar')->sole()->materi);

        $this->assertValidationError('status', 'Pertemuan di luar jadwal hanya bisa disimpan terlaksana.', fn () => $this->isi($this->blokContoh($this->hafida, 6), ['status' => 'tidak_terlaksana', 'alasan' => 'rapat']));
    }

    public function test_jam_asli_nanti_tampil_ditukar_dan_tidak_bisa_diisi(): void
    {
        $this->tukar();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 07:40:00', 'Asia/Jakarta'));
        $blok = $this->blokContoh($this->hafida, 2);

        $this->assertSame('ditukar', $blok->jurnal?->status->value);
        $this->assertPelanggaran('Jam ini sudah ditukar ke Senin, 7 Desember 2026 jam ke-6.', fn () => $this->isi($blok));
    }

    public function test_jam_asli_bukan_kelas_dan_mapel_yang_sama_ditolak(): void
    {
        $this->assertValidationError('asli_blok', 'Pilih jam asli dari kelas dan mapel yang sama.', fn () => $this->tukar(['asli_blok' => $this->kunciAsli($this->xa->id, 3)]));
        $this->assertValidationError('asli_blok', 'Pilih jam asli dari kelas dan mapel yang sama.', fn () => $this->tukar(['asli_tanggal' => '2026-12-07', 'asli_blok' => $this->blokContoh($this->darto, 4)->kunci()]));
        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_jam_asli_lebih_dari_6_hari_ditolak(): void
    {
        $this->assertValidationError('asli_tanggal', 'Jam asli paling jauh 6 hari sebelum atau sesudah hari ini.', fn () => $this->tukar(['asli_tanggal' => '2026-12-14', 'asli_blok' => $this->kunciAsli($this->xb->id, 3)]));
    }

    public function test_jam_asli_yang_sudah_terlaksana_atau_ditukar_ditolak_dan_yang_tidak_terlaksana_menjadi_ditukar(): void
    {
        $this->isi($this->blokContoh($this->hafida, 3));
        $this->assertValidationError('asli_blok', 'Jam asli itu sudah terlaksana.', fn () => $this->tukar(['asli_tanggal' => '2026-12-07', 'asli_blok' => $this->kunciAsli($this->xb->id, 3)]));

        $this->tukar();
        $this->assertValidationError('asli_blok', 'Jam asli itu sudah ditukar.', fn () => $this->tukar(['jam_mulai_ke' => 5, 'jam_selesai_ke' => 5]));

        $this->travel(1)->minutes();
        $jamTiga = $this->blokContoh($this->hafida, 3);
        $this->isi($jamTiga, ['status' => 'tidak_terlaksana', 'alasan' => 'rapat']);
        $tukarLagi = $this->tukar(['jam_mulai_ke' => 5, 'jam_selesai_ke' => 5, 'asli_tanggal' => '2026-12-07', 'asli_blok' => $jamTiga->kunci()]);

        $jurnalTiga = PertemuanKelas::query()->where('tanggal', '2026-12-07')->where('jam_mulai_ke', 3)->sole();
        $this->assertSame(['ditukar', $tukarLagi->id, null], [$jurnalTiga->status->value, $jurnalTiga->ditukar_ke_id, $jurnalTiga->alasan]);
    }

    public function test_jam_asli_yang_sudah_tertutup_tidak_terisi_bisa_ditukar_dan_menjadi_ditukar(): void
    {
        $tidakTerisi = PertemuanKelas::factory()->create([
            'semester_id' => $this->ganjil->id,
            'tanggal' => '2026-12-07',
            'jam_mulai_ke' => 3,
            'jam_selesai_ke' => 3,
            'mulai' => '08:30:00',
            'selesai' => '09:15:00',
            'rombel_id' => $this->xb->id,
            'mata_pelajaran_id' => $this->mtk->id,
            'status' => 'tidak_terisi',
            'materi' => null,
            'alasan' => 'rapat',
            'ptk_id' => $this->hafida->id,
            'penugasan_mengajar_id' => $this->penugasanHafida($this->xb->id)->id,
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 10:50:00', 'Asia/Jakarta'));

        $this->assertSame(['2026-12-07 jam 3', '2026-12-08 jam 2', '2026-12-14 jam 3'], $this->calon());

        $tukar = $this->tukar(['asli_tanggal' => '2026-12-07', 'asli_blok' => $this->kunciAsli($this->xb->id, 3)]);

        $tidakTerisi->refresh();
        $this->assertSame(['ditukar', $tukar->id, null], [$tidakTerisi->status->value, $tidakTerisi->ditukar_ke_id, $tidakTerisi->alasan]);
    }

    public function test_jam_hari_ini_yang_bentrok_tidak_ada_atau_kelas_yang_bukan_miliknya_ditolak(): void
    {
        $this->assertValidationError('jam_mulai_ke', 'Jam itu bertabrakan dengan jam mengajar Anda yang lain.', fn () => $this->tukar(['jam_mulai_ke' => 3, 'jam_selesai_ke' => 3]));
        $this->assertValidationError('jam_mulai_ke', 'Jam itu bertabrakan dengan jam mengajar Anda yang lain.', fn () => $this->tukar(['jam_mulai_ke' => 2, 'jam_selesai_ke' => 2]));
        $this->assertValidationError('jam_mulai_ke', 'Pilih jam pelajaran hari ini.', fn () => $this->tukar(['jam_mulai_ke' => 9, 'jam_selesai_ke' => 9]));
        $this->assertValidationError('jam_mulai_ke', 'Pilih jam pelajaran hari ini.', fn () => $this->tukar(['jam_mulai_ke' => 6, 'jam_selesai_ke' => 5]));
        $this->assertValidationError('sasaran', 'Pilih kelas yang Anda ajar.', fn () => $this->tukar(['sasaran' => 'k'.$this->pjok->id]));
        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_tanggal_yang_bukan_hari_ini_ditolak(): void
    {
        foreach (['2026-12-06', '2026-12-08', null] as $tanggal) {
            $this->assertValidationError('tanggal', 'Hari sudah berganti sejak halaman ini dibuka. Muat ulang halaman, lalu pilih jamnya lagi.', fn () => $this->tukar(['tanggal' => $tanggal]));
        }

        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_tukar_mengikuti_batas_15_menit_sebelum_jam_dimulai(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 07:10:00', 'Asia/Jakarta'));

        $this->assertPelanggaran(
            'Jurnal terlaksana bisa disimpan mulai pukul 10.45, 15 menit sebelum jam pelajaran dimulai, sampai pukul 23.59. Kalau pertemuan ini tidak terlaksana, pilih Tidak terlaksana.',
            fn () => $this->tukar(),
        );
        $this->assertSame(0, PertemuanKelas::query()->count());
    }

    public function test_status_ditukar_tidak_bisa_dikirim_guru(): void
    {
        $this->assertValidationError('status', 'Pilih apakah pertemuan terlaksana.', fn () => $this->isi($this->blokContoh($this->hafida, 3), ['status' => 'ditukar']));
    }

    public function test_pilihan_kelas_dan_calon_jam_asli(): void
    {
        $this->assertSame(
            ['r'.$this->xa->id.'-m'.$this->mtk->id => 'X-A · Matematika', 'r'.$this->xb->id.'-m'.$this->mtk->id => 'X-B · Matematika'],
            app(PertemuanGuru::class)->pilihanSasaranTukar($this->hafida),
        );
        $this->assertSame(['k'.$this->pjok->id => 'Kelompok PJOK 1 · Pendidikan Jasmani'], array_slice(app(PertemuanGuru::class)->pilihanSasaranTukar($this->sari), 1, null, true));

        $this->assertSame(['2026-12-07 jam 3', '2026-12-08 jam 2'], $this->calon());

        $this->tukar();
        $this->assertSame(['2026-12-07 jam 3'], $this->calon());
    }

    public function test_pilihan_jam_hari_ini_tanpa_jam_mengajar_lain(): void
    {
        $this->assertSame(
            [4 => 'Jam ke-4 · 09.15–10.00', 5 => 'Jam ke-5 · 10.15–11.00', 6 => 'Jam ke-6 · 11.00–11.45'],
            app(PertemuanGuru::class)->pilihanJamTukar($this->hafida),
        );

        $this->tukar();
        $this->assertSame([4, 5], array_keys(app(PertemuanGuru::class)->pilihanJamTukar($this->hafida)));
    }

    /**
     * Hafida mengajar X-B Matematika di jam ke-6 hari ini sebagai ganti
     * jam ke-2 Selasa, kecuali $ubah menyebut lain.
     *
     * @param  array<string, mixed>  $ubah
     */
    private function tukar(array $ubah = []): PertemuanKelas
    {
        return app(JurnalMengajarService::class)->tukar($this->hafida->user, [
            'tanggal' => app(WaktuSekolah::class)->hariIni(),
            'sasaran' => 'r'.$this->xb->id.'-m'.$this->mtk->id,
            'jam_mulai_ke' => 6,
            'jam_selesai_ke' => 6,
            'asli_tanggal' => '2026-12-08',
            'asli_blok' => $this->kunciAsli($this->xb->id, 2),
            'materi' => 'Persamaan kuadrat',
            ...$ubah,
        ], $this->fotoContoh());
    }

    /**
     * @param  array<string, mixed>  $ubah
     */
    private function isi(BlokPertemuan $blok, array $ubah = []): PertemuanKelas
    {
        return app(JurnalMengajarService::class)->isi($this->hafida->user, [
            'tanggal' => $blok->tanggal,
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            ...$ubah,
        ], $this->fotoContoh());
    }

    private function kunciAsli(int $rombelId, int $jamKe): string
    {
        return 'r'.$rombelId.'-m'.$this->mtk->id.'-j'.$jamKe;
    }

    /**
     * @return list<string>
     */
    private function calon(): array
    {
        return array_map(
            fn (BlokPertemuan $blok): string => $blok->tanggal.' jam '.$blok->jamMulaiKe,
            app(PertemuanGuru::class)->calonJamAsli($this->hafida, 'r'.$this->xb->id.'-m'.$this->mtk->id),
        );
    }

    private function penugasanHafida(int $rombelId): PenugasanMengajar
    {
        return PenugasanMengajar::query()->where('ptk_id', $this->hafida->id)->where('rombel_id', $rombelId)->sole();
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }

    private function assertValidationError(string $field, string $pesan, Closure $operasi): void
    {
        try {
            $operasi();
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [$pesan]], array_intersect_key($exception->errors(), [$field => true]), 'Galat: '.json_encode($exception->errors()));

            return;
        }

        $this->fail("Seharusnya ditolak: {$pesan}");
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
}
