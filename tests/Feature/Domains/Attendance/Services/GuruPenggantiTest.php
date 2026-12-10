<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\RombelService;
use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Enums\Hari;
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
 * Guru pengganti harian: JurnalMengajarService::tunjukPengganti dan
 * batalkanPengganti, serta PertemuanGuru (blok pengganti, guru asal, dan
 * calon pengganti), dengan jadwal contoh JadwalMengajarContoh (Senin 7
 * Desember 2026, 07.10). Hafida berhalangan; piket menunjuk pengganti.
 */
class GuruPenggantiTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private User $piket;

    private Ptk $yusuf;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $this->piket = User::factory()->create();
        $this->piket->assignRole(Peran::PetugasPresensi->value);
        $this->yusuf = $this->guruContoh('Yusuf');
    }

    public function test_piket_menunjuk_pengganti_dan_blok_tampil_bagi_pengganti_dan_guru_asal(): void
    {
        $penggantian = $this->tunjuk(3, $this->sari, ['alasan' => 'sakit']);

        $this->assertSame(
            ['2026-12-07', 3, 3, $this->xb->id, null, $this->mtk->id, $this->hafida->id, $this->sari->id, 'sakit', $this->piket->id],
            [$penggantian->tanggal->toDateString(), $penggantian->jam_mulai_ke, $penggantian->jam_selesai_ke, $penggantian->rombel_id, $penggantian->kelompok_mapel_pilihan_id, $penggantian->mata_pelajaran_id, $penggantian->ptk_asal_id, $penggantian->ptk_pengganti_id, $penggantian->alasan->value, $penggantian->ditunjuk_oleh],
        );

        $blokSari = $this->blokPada($this->sari, 3);
        $this->assertTrue($blokSari->menggantikanBagi($this->sari));
        $this->assertFalse($blokSari->digantikanBagi($this->sari));
        $this->assertSame('X-B · Matematika', $blokSari->label());
        $this->assertSame([3, 5, 6], array_map(fn (BlokPertemuan $blok): int => $blok->jamMulaiKe, app(PertemuanGuru::class)->hariIni($this->sari)->blok));

        $blokHafida = $this->blokPada($this->hafida, 3);
        $this->assertTrue($blokHafida->digantikanBagi($this->hafida));
        $this->assertFalse($blokHafida->menggantikanBagi($this->hafida));

        $log = Activity::query()->where('event', 'guru_pengganti_ditunjuk')->sole();
        $this->assertSame([$this->piket->id, 'Guru pengganti ditunjuk'], [$log->causer_id, $log->description]);
    }

    public function test_guru_asal_tidak_bisa_mengisi_dan_pengganti_mengisi_tanpa_penugasan(): void
    {
        $penggantian = $this->tunjuk(3, $this->sari);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));

        $this->assertPelanggaran('Jam ini sudah diserahkan kepada guru pengganti Sari.', fn () => $this->isi($this->hafida, 3));

        $jurnal = $this->isi($this->sari, 3);
        $this->assertSame(
            [$this->sari->id, null, $penggantian->id, $this->xb->id],
            [$jurnal->ptk_id, $jurnal->penugasan_mengajar_id, $jurnal->penggantian_guru_id, $jurnal->rombel_id],
        );
    }

    public function test_rekan_team_teaching_guru_asal_tetap_bisa_mengisi(): void
    {
        $this->tunjuk(1, $this->yusuf);

        $this->assertFalse($this->blokPada($this->darto, 1)->digantikanBagi($this->darto));
        $this->assertSame($this->darto->id, $this->isi($this->darto, 1)->ptk_id);
    }

    public function test_calon_pengganti_hanya_guru_aktif_yang_tidak_sedang_mengajar(): void
    {
        Ptk::factory()->tendik()->for(User::factory()->state(['name' => 'Tata Usaha']))->create();

        $this->assertSame(['Sari', 'Yusuf'], $this->namaCalon($this->blokContoh($this->hafida, 1)));
        $this->assertSame(['Darto', 'Sari', 'Yusuf'], $this->namaCalon($this->blokContoh($this->hafida, 3)));

        $this->tambahBkSariJam4();
        $this->assertSame(['Hafida', 'Yusuf'], $this->namaCalon($this->blokContoh($this->darto, 4)));

        $this->tunjuk(4, $this->yusuf, asal: $this->sari);
        $this->assertSame(['Hafida'], $this->namaCalon($this->blokContoh($this->darto, 4)));
    }

    public function test_pengganti_yang_sedang_mengajar_atau_bukan_guru_aktif_ditolak(): void
    {
        $this->assertValidationError('ptk_pengganti_id', 'Darto sedang mengajar di jam itu.', fn () => $this->tunjuk(1, $this->darto));

        $this->tambahBkSariJam4();
        $this->assertValidationError('ptk_pengganti_id', 'Sari sedang mengajar di jam itu.', fn () => $this->tunjuk(4, $this->sari, asal: $this->darto));
        $this->tunjuk(4, $this->yusuf, asal: $this->sari);
        $this->assertValidationError('ptk_pengganti_id', 'Yusuf sedang mengajar di jam itu.', fn () => $this->tunjuk(4, $this->yusuf, asal: $this->darto));

        $tendik = Ptk::factory()->tendik()->create();
        $this->assertValidationError('ptk_pengganti_id', 'Pilih guru aktif sebagai pengganti.', fn () => $this->tunjuk(1, $tendik));
        $this->assertValidationError('ptk_pengganti_id', 'Pilih guru aktif sebagai pengganti.', fn () => $this->tunjuk(1, $this->hafida));
    }

    public function test_blok_yang_tidak_sah_sudah_diganti_atau_sudah_diisi_ditolak(): void
    {
        $this->assertValidationError('tanggal', 'Guru pengganti hanya bisa ditunjuk untuk hari ini atau sesudahnya.', fn () => $this->tunjuk(3, $this->sari, ['tanggal' => '2026-12-06']));
        $this->assertValidationError('blok', 'Pilih jam mengajar guru yang berhalangan.', fn () => $this->tunjuk(3, $this->sari, ['blok' => 'r999-m1-j3']));
        $this->assertValidationError('alasan', 'Pilih alasan guru berhalangan.', fn () => $this->tunjuk(3, $this->sari, ['alasan' => null]));
        $this->assertValidationError('alasan', 'Pilih alasan guru berhalangan.', fn () => $this->tunjuk(3, $this->sari, ['alasan' => 'pulang_lebih_awal']));
        $this->assertValidationError('keterangan_alasan', 'Tulis keterangan alasannya.', fn () => $this->tunjuk(3, $this->sari, ['alasan' => 'lainnya']));

        $this->tunjuk(3, $this->sari);
        $this->assertValidationError('blok', 'Jam ini sudah punya guru pengganti.', fn () => $this->tunjuk(3, $this->yusuf));

        $this->isi($this->hafida, 1);
        $this->assertValidationError('blok', 'Jurnal jam ini sudah diisi, jadi gurunya tidak bisa diganti.', fn () => $this->tunjuk(1, $this->yusuf));
        $this->assertSame(1, PenggantianGuru::query()->count());
    }

    public function test_pengganti_bisa_ditunjuk_untuk_tanggal_nanti(): void
    {
        $penggantian = $this->tunjuk(3, $this->sari, ['tanggal' => '2026-12-14']);

        $this->assertSame('2026-12-14', $penggantian->tanggal->toDateString());
        $this->assertSame([5, 6], array_map(fn (BlokPertemuan $blok): int => $blok->jamMulaiKe, app(PertemuanGuru::class)->hariIni($this->sari)->blok));
    }

    public function test_pilihan_blok_yang_bisa_digantikan_tanpa_yang_sudah_diganti_diisi_atau_menggantikan(): void
    {
        $jam = fn (Ptk $guru): array => array_map(fn (BlokPertemuan $blok): int => $blok->jamMulaiKe, app(PertemuanGuru::class)->blokBisaDigantikan($guru, '2026-12-07'));

        $this->assertSame([1, 3], $jam($this->hafida));

        $this->tunjuk(3, $this->sari);
        $this->assertSame([1], $jam($this->hafida));
        $this->assertSame([5, 6], $jam($this->sari));

        $this->isi($this->hafida, 1);
        $this->assertSame([], $jam($this->hafida));
    }

    public function test_daftar_guru_berjadwal_untuk_memilih_guru_asal(): void
    {
        $this->assertSame(['Darto', 'Hafida', 'Sari'], array_map(fn (Ptk $ptk): string => $ptk->user->name, app(PertemuanGuru::class)->guruBerjadwal('2026-12-07')));
        $this->assertSame([], app(PertemuanGuru::class)->guruBerjadwal('2026-12-08'));
    }

    public function test_batalkan_selama_pengganti_belum_mengisi(): void
    {
        $penggantian = $this->tunjuk(3, $this->sari);
        $this->service()->batalkanPengganti($this->piket, $penggantian);

        $this->assertSame(0, PenggantianGuru::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'guru_pengganti_dibatalkan')->count());
        $this->assertFalse($this->blokPada($this->hafida, 3)->digantikanBagi($this->hafida));

        $lagi = $this->tunjuk(3, $this->sari);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:20:00', 'Asia/Jakarta'));
        $this->isi($this->sari, 3);

        $this->assertPelanggaran('Guru pengganti sudah mengisi jurnal jam ini, jadi penunjukannya tidak bisa dibatalkan.', fn () => $this->service()->batalkanPengganti($this->piket, $lagi));
        $this->assertSame(1, PenggantianGuru::query()->count());
    }

    public function test_pemanggil_tanpa_izin_atau_nonaktif_ditolak_service(): void
    {
        $guru = $this->hafida->user;
        $piketNonaktif = User::factory()->create(['status_aktif' => false]);
        $piketNonaktif->assignRole(Peran::PetugasPresensi->value);
        $data = ['tanggal' => '2026-12-07', 'ptk_asal_id' => $this->hafida->id, 'blok' => $this->blokContoh($this->hafida, 3)->kunci(), 'ptk_pengganti_id' => $this->sari->id, 'alasan' => 'sakit'];

        foreach ([$guru, $piketNonaktif] as $pelaku) {
            $this->assertDitolak('Anda tidak boleh menunjuk guru pengganti.', fn () => $this->service()->tunjukPengganti($pelaku, $data));
        }

        $this->assertSame(0, PenggantianGuru::query()->count());
        $penggantian = $this->tunjuk(3, $this->sari);

        foreach ([$guru, $piketNonaktif] as $pelaku) {
            $this->assertDitolak('Anda tidak boleh membatalkan penunjukan guru pengganti.', fn () => $this->service()->batalkanPengganti($pelaku, $penggantian));
        }

        $this->assertSame(1, PenggantianGuru::query()->count());
        $this->assertSame(0, Activity::query()->where('event', 'guru_pengganti_dibatalkan')->count());
    }

    public function test_rombel_dan_kelompok_yang_dipakai_penunjukan_tidak_bisa_dihapus(): void
    {
        $xc = app(RombelService::class)->create(['tahun_ajaran_id' => $this->ganjil->tahun_ajaran_id, 'tingkat' => 10, 'penanda' => 'C']);
        PenggantianGuru::factory()->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $xc->id, 'ptk_asal_id' => $this->hafida->id, 'ptk_pengganti_id' => $this->sari->id]);
        $this->assertPelanggaranAkademik('Rombel X-C sudah dipakai oleh 1 penunjukan guru pengganti dan tidak bisa dihapus.', fn () => app(RombelService::class)->delete($xc));

        $pjok2 = KelompokMapelPilihan::factory()->create(['semester_id' => $this->ganjil->id, 'tingkat' => Tingkat::X, 'mata_pelajaran_id' => $this->pjok->mata_pelajaran_id, 'nama' => 'PJOK 2', 'nomor' => 2, 'ptk_id' => $this->sari->id, 'jp' => 1]);
        PenggantianGuru::factory()->kelompok($pjok2)->create(['ptk_asal_id' => $this->sari->id, 'ptk_pengganti_id' => $this->hafida->id]);
        $this->assertPelanggaranAkademik('Kelompok PJOK 2 sudah dipakai oleh 1 penunjukan guru pengganti dan tidak bisa dihapus.', fn () => app(KelompokMapelPilihanService::class)->hapus($this->piket, $pjok2));
    }

    private function assertDitolak(string $pesan, Closure $aksi): void
    {
        try {
            $aksi();
            $this->fail("Seharusnya ditolak: {$pesan}");
        } catch (AuthorizationException $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    private function assertPelanggaranAkademik(string $pesan, Closure $aksi): void
    {
        try {
            $aksi();
            $this->fail('Seharusnya ditolak.');
        } catch (PelanggaranAturanAkademik $exception) {
            $this->assertSame($pesan, $exception->getMessage());
        }
    }

    /**
     * Piket menunjuk $pengganti untuk blok $asal (bawaan Hafida) hari ini
     * yang dimulai di jam ke-$jamKe.
     *
     * @param  array<string, mixed>  $ubah
     */
    private function tunjuk(int $jamKe, Ptk $pengganti, array $ubah = [], ?Ptk $asal = null): PenggantianGuru
    {
        $asal ??= $this->hafida;

        return $this->service()->tunjukPengganti($this->piket, [
            'tanggal' => '2026-12-07',
            'ptk_asal_id' => $asal->id,
            'blok' => $this->blokContoh($asal, $jamKe)->kunci(),
            'ptk_pengganti_id' => $pengganti->id,
            'alasan' => 'sakit',
            'keterangan_alasan' => null,
            ...$ubah,
        ]);
    }

    /**
     * Sari juga mengajar BK X-B di jam ke-4, sehingga bloknya menjadi jam
     * ke-4–5 dan ia sibuk saat P5 Darto.
     */
    private function tambahBkSariJam4(): void
    {
        EntriRoster::factory()->create([
            'versi_roster_id' => VersiRoster::query()->sole()->id,
            'hari' => Hari::Senin,
            'jam_ke' => 4,
            'penugasan_mengajar_id' => PenugasanMengajar::query()->where('ptk_id', $this->sari->id)->where('rombel_id', $this->xb->id)->sole()->id,
        ]);
    }

    private function isi(Ptk $guru, int $jamKe): PertemuanKelas
    {
        $blok = $this->blokPada($guru, $jamKe);

        return $this->service()->isi($guru->user, [
            'tanggal' => '2026-12-07',
            'blok' => $blok->kunci(),
            'versi' => JurnalMengajarService::versi($blok->jurnal),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
        ], $this->fotoContoh());
    }

    private function blokPada(Ptk $guru, int $jamKe): BlokPertemuan
    {
        return $this->blokContoh($guru, $jamKe);
    }

    /**
     * @return list<string>
     */
    private function namaCalon(BlokPertemuan $blok): array
    {
        return array_map(fn (Ptk $ptk): string => $ptk->user->name, app(PertemuanGuru::class)->calonPengganti($blok));
    }

    private function fotoContoh(): UploadedFile
    {
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);

        return UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean());
    }

    private function service(): JurnalMengajarService
    {
        return app(JurnalMengajarService::class);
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
