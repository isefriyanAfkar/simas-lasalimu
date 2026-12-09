<?php

namespace Tests\Feature\Routes;

use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Foundation\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Domains\Attendance\JadwalMengajarContoh;
use Tests\TestCase;

/**
 * Foto bukti jurnal disajikan lewat tautan bertanda tangan kepada akun yang
 * sudah masuk dan berhak: guru blok itu (pengisi atau rekan team teaching)
 * dan operator. Hanya path di dalam folder foto jurnal yang pernah
 * disajikan.
 */
class FotoJurnalTest extends TestCase
{
    use JadwalMengajarContoh;
    use LazilyRefreshDatabase;

    private PertemuanKelas $jurnal;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->siapkanJadwalMengajar();
        $gambar = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gambar);
        $this->jurnal = app(JurnalMengajarService::class)->isi($this->hafida->user, [
            'tanggal' => '2026-12-07',
            'blok' => $this->blokContoh($this->hafida, 1)->kunci(),
            'status' => 'terlaksana',
            'materi' => 'Persamaan kuadrat',
        ], UploadedFile::fake()->createWithContent('bukti.jpg', (string) ob_get_clean()));
    }

    public function test_guru_blok_dan_operator_melihat_foto_lewat_tautan_bertanda_tangan(): void
    {
        foreach ([$this->hafida->user, $this->darto->user, $this->operator] as $penonton) {
            $this->actingAs($penonton)
                ->get($this->tautan())
                ->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
        }
    }

    public function test_guru_lain_ditolak_walaupun_tautannya_sah(): void
    {
        $this->actingAs($this->sari->user)->get($this->tautan())->assertForbidden();
        $this->actingAs(User::factory()->create())->get($this->tautan())->assertForbidden();
    }

    public function test_akun_nonaktif_ditolak(): void
    {
        $this->hafida->user->update(['status_aktif' => false]);

        $this->actingAs($this->hafida->user)->get($this->tautan())->assertForbidden();
    }

    public function test_tautan_tanpa_tanda_tangan_atau_kedaluwarsa_ditolak(): void
    {
        $this->actingAs($this->hafida->user);

        $this->get(route('jurnal.foto', ['pertemuanKelas' => $this->jurnal]))->assertForbidden();

        $tautan = $this->tautan();
        $this->travel(31)->minutes();
        $this->get($tautan)->assertForbidden();
    }

    public function test_tanpa_masuk_diarahkan_ke_halaman_masuk(): void
    {
        $this->get($this->tautan())->assertRedirect();
    }

    public function test_path_di_luar_folder_foto_jurnal_tidak_pernah_disajikan(): void
    {
        Storage::disk('local')->put('rahasia.jpg', 'x');

        foreach (['jurnal-mengajar/../rahasia.jpg', 'rahasia.jpg', 'jurnal-mengajar/2026-12/tidak-ada.jpg'] as $path) {
            $this->jurnal->forceFill(['foto_bukti' => $path])->save();

            $this->actingAs($this->hafida->user)->get($this->tautan())->assertNotFound();
        }
    }

    private function tautan(): string
    {
        return URL::temporarySignedRoute('jurnal.foto', now()->addMinutes(30), ['pertemuanKelas' => $this->jurnal]);
    }
}
