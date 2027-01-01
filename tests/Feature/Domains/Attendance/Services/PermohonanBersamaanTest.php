<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Database\DatabaseTerkomit;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Dua kiriman permohonan untuk siswa dan tanggal yang sama pada saat yang
 * sama, dengan dua sesi basis data sungguhan.
 */
class PermohonanBersamaanTest extends TestCase
{
    use DatabaseTerkomit;
    use JadwalMengajarContoh;

    public function test_kiriman_yang_kalah_cepat_ditolak_dengan_menyebut_tanggalnya(): void
    {
        $this->siapkanJadwalMengajar();
        $pengaturan = app(PengaturanPresensi::class);
        $pengaturan->mulai_berlaku = '2026-12-01';
        $pengaturan->save();
        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $this->sari->id]);
        $kedua = $this->koneksiKedua();
        $sudah = false;

        PermohonanPresensi::creating(function () use ($kedua, &$sudah): void {
            if ($sudah) {
                return;
            }

            $sudah = true;
            $id = DB::connection($kedua)->table('permohonan_presensi')->insertGetId([
                'siswa_id' => $this->andi->id, 'tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'jenis' => 'sakit',
                'tanggal_mulai' => '2026-12-08', 'tanggal_selesai' => '2026-12-08', 'alasan' => 'Dari sesi lain',
            ]);
            DB::connection($kedua)->table('permohonan_presensi_hari')->insert([
                'permohonan_presensi_id' => $id, 'siswa_id' => $this->andi->id, 'tanggal' => '2026-12-08',
            ]);
        });

        try {
            app(PermohonanPresensiService::class)->catat($this->sari->user, [
                'siswa_id' => $this->andi->id, 'jenis' => 'izin', 'tanggal_mulai' => '2026-12-07', 'tanggal_selesai' => '2026-12-09', 'alasan' => 'Acara keluarga',
            ]);
            $this->fail('Kiriman kedua tidak ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tanggal_mulai' => ['Sudah ada permohonan untuk tanggal 2026-12-08.']], $exception->errors());
        }

        $this->assertTrue($sudah);
        $this->assertSame(['sakit'], PermohonanPresensi::query()->get()->map(fn (PermohonanPresensi $baris): string => $baris->jenis->value)->all());
    }
}
