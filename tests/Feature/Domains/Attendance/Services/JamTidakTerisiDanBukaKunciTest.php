<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PenutupanJurnal;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Isi alasan jam tidak terisi dan buka kunci jurnal
 * (JurnalMengajarService::isiAlasan dan bukaKunci), dengan jadwal contoh
 * JadwalMengajarContoh. Senin 7 Desember 2026 sudah ditutup; jam ke-3 X-B
 * Matematika (Hafida) tidak terisi. Sekarang Selasa 8 Desember 2026 pukul
 * 09.00.
 */
class JamTidakTerisiDanBukaKunciTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private PertemuanKelas $tidakTerisi;

    private User $piket;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $this->piket = User::factory()->create();
        $this->piket->assignRole(Peran::PetugasPresensi->value);
        $this->tidakTerisi = PertemuanKelas::factory()->create([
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
            'ptk_id' => $this->hafida->id,
            'penugasan_mengajar_id' => PenugasanMengajar::query()->where('ptk_id', $this->hafida->id)->where('rombel_id', $this->xb->id)->value('id'),
        ]);
        PenutupanJurnal::query()->create(['tanggal' => '2026-12-07', 'ada_pelajaran' => true, 'jumlah_tidak_terisi' => 1, 'ditutup_pada' => '2026-12-08 00:10:00']);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'Asia/Jakarta'));
    }

    public function test_alasan_jam_tidak_terisi_wajib_dari_daftar(): void
    {
        $this->assertValidationError('alasan', 'Pilih alasan jam tidak terisi.', fn () => $this->isiAlasan([]));
        $this->assertValidationError('alasan', 'Pilih alasan jam tidak terisi.', fn () => $this->isiAlasan(['alasan' => 'libur']));
        $this->assertValidationError('alasan', 'Pilih alasan jam tidak terisi.', fn () => $this->isiAlasan(['alasan' => 'pulang_lebih_awal']));
        $this->assertValidationError('keterangan_alasan', 'Tulis keterangan alasannya.', fn () => $this->isiAlasan(['alasan' => 'lainnya']));
        $this->assertNull($this->tidakTerisi->refresh()->alasan);
    }

    public function test_piket_mengisi_alasan_dan_tercatat_di_log(): void
    {
        $this->isiAlasan(['alasan' => 'lainnya', 'keterangan_alasan' => 'Guru terlambat datang']);

        $jurnal = $this->tidakTerisi->refresh();
        $this->assertSame(['tidak_terisi', 'lainnya', 'Guru terlambat datang', $this->piket->id], [$jurnal->status->value, $jurnal->alasan?->value, $jurnal->keterangan_alasan, $jurnal->diubah_oleh]);
        $log = Activity::query()->where('event', 'alasan_tidak_terisi_diisi')->sole();
        $this->assertSame([$this->piket->id, $jurnal->id], [(int) $log->causer_id, (int) $log->subject_id]);
        $this->assertSame(['tanggal' => '2026-12-07', 'jam' => 'Jam ke-3', 'kelas' => 'X-B · Matematika', 'alasan' => 'lainnya', 'keterangan_alasan' => 'Guru terlambat datang'], $log->attribute_changes['attributes']);
    }

    public function test_alasan_hanya_untuk_jam_tidak_terisi(): void
    {
        $this->tidakTerisi->update(['status' => 'terlaksana', 'materi' => 'Persamaan kuadrat']);

        $this->assertPelanggaran('Alasan hanya bisa diisi untuk jam yang tidak terisi.', fn () => $this->isiAlasan(['alasan' => 'rapat']));
        $this->assertNull($this->tidakTerisi->refresh()->alasan);
    }

    public function test_guru_tidak_bisa_mengisi_alasan(): void
    {
        $this->expectException(AuthorizationException::class);

        try {
            app(JurnalMengajarService::class)->isiAlasan($this->hafida->user, $this->tidakTerisi, ['alasan' => 'rapat']);
        } finally {
            $this->assertNull($this->tidakTerisi->refresh()->alasan);
        }
    }

    public function test_buka_kunci_tanpa_alasan_ditolak(): void
    {
        $this->assertValidationError('alasan', 'Tulis alasan membuka kunci.', fn () => $this->bukaKunci($this->operator, ['alasan' => '  ']));
        $this->assertNull($this->tidakTerisi->refresh()->dibuka_sampai);
    }

    public function test_petugas_tidak_bisa_membuka_kunci(): void
    {
        try {
            $this->bukaKunci($this->piket);
            $this->fail('Petugas seharusnya tidak bisa membuka kunci.');
        } catch (AuthorizationException) {
            $this->assertNull($this->tidakTerisi->refresh()->dibuka_sampai);
        }

        $this->assertSame(0, Activity::query()->where('event', 'kunci_jurnal_dibuka')->count());
    }

    public function test_jurnal_hari_ini_belum_terkunci(): void
    {
        $hariIni = PertemuanKelas::factory()->create(['tanggal' => '2026-12-08']);

        $this->assertPelanggaran('Jurnal hari ini belum terkunci. Guru masih bisa mengubahnya sampai pukul 23.59.', fn () => app(JurnalMengajarService::class)->bukaKunci($this->operator, $hariIni, ['alasan' => 'Lupa']));
        $this->assertNull($hariIni->refresh()->dibuka_sampai);
    }

    public function test_buka_kunci_tercatat_di_log_dan_guru_mengubah_sampai_batasnya(): void
    {
        $this->assertPelanggaran('Batas mengisi jurnal ini sudah lewat pukul 23.59. Minta operator membuka kuncinya.', fn () => $this->isi());

        $this->bukaKunci($this->operator, ['alasan' => 'Guru lupa mengisi']);

        $jurnal = $this->tidakTerisi->refresh();
        $this->assertSame('2026-12-09 09:00:00', $jurnal->dibuka_sampai?->format('Y-m-d H:i:s'));
        $log = Activity::query()->where('event', 'kunci_jurnal_dibuka')->sole();
        $this->assertSame([$this->operator->id, $jurnal->id], [(int) $log->causer_id, (int) $log->subject_id]);
        $this->assertSame(['tanggal' => '2026-12-07', 'jam' => 'Jam ke-3', 'kelas' => 'X-B · Matematika', 'alasan' => 'Guru lupa mengisi', 'dibuka_sampai' => '2026-12-09 09:00'], $log->attribute_changes['attributes']);

        PresensiHarian::factory()->create(['siswa_id' => $this->eka->id, 'tanggal' => '2026-12-07', 'jam_masuk' => '09:10:00']);
        $this->isi();
        $this->assertSame('terlaksana', $jurnal->refresh()->status->value);
        $this->assertSame([[$this->eka->id, 'bolos']], KehadiranKelas::query()->get()->map(fn (KehadiranKelas $baris): array => [$baris->siswa_id, $baris->status->value])->all());

        $this->travelTo(CarbonImmutable::parse('2026-12-09 08:59:00', 'Asia/Jakarta'));
        $this->isi(['materi' => 'Diskriminan']);
        $this->assertSame('Diskriminan', $jurnal->refresh()->materi);

        $this->travelTo(CarbonImmutable::parse('2026-12-09 09:00:00', 'Asia/Jakarta'));
        $this->assertPelanggaran('Batas mengisi jurnal ini sudah lewat pukul 23.59. Minta operator membuka kuncinya.', fn () => $this->isi(['materi' => 'Akar']));
        $this->assertSame('Diskriminan', $jurnal->refresh()->materi);
    }

    public function test_jurnal_yang_dibuka_tampil_bagi_guru_bloknya_sampai_batasnya(): void
    {
        $this->bukaKunci($this->operator);

        $this->assertSame(['2026-12-07 jam 3'], $this->dibuka($this->hafida));
        $this->assertSame([], $this->dibuka($this->sari));

        $this->travelTo(CarbonImmutable::parse('2026-12-09 09:00:00', 'Asia/Jakarta'));
        $this->assertSame([], $this->dibuka($this->hafida));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isiAlasan(array $data): PertemuanKelas
    {
        return app(JurnalMengajarService::class)->isiAlasan($this->piket, $this->tidakTerisi, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function bukaKunci(User $pelaku, array $data = ['alasan' => 'Guru lupa mengisi']): PertemuanKelas
    {
        return app(JurnalMengajarService::class)->bukaKunci($pelaku, $this->tidakTerisi, $data);
    }

    /**
     * Hafida mengisi jurnal jam ke-3 X-B Senin: terlaksana, Eka tidak hadir.
     *
     * @param  array<string, mixed>  $ubah
     */
    private function isi(array $ubah = []): PertemuanKelas
    {
        $blok = $this->blokSenin();

        return app(JurnalMengajarService::class)->isi($this->hafida->user, [
            'tanggal' => '2026-12-07',
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
            'kehadiran' => [$this->eka->id => 'tidak_hadir'],
            ...$ubah,
        ], $this->fotoContoh());
    }

    private function blokSenin(): BlokPertemuan
    {
        foreach (app(PertemuanGuru::class)->pada($this->hafida, '2026-12-07')->blok as $blok) {
            if ($blok->jamMulaiKe === 3) {
                return $blok;
            }
        }

        $this->fail('Tidak ada blok jam ke-3 Senin.');
    }

    /**
     * @return list<string>
     */
    private function dibuka(Ptk $guru): array
    {
        return array_map(fn (BlokPertemuan $blok): string => $blok->tanggal.' jam '.$blok->jamMulaiKe, app(PertemuanGuru::class)->jurnalDibuka($guru));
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
