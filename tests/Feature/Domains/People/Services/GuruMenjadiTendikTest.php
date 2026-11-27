<?php

namespace Tests\Feature\Domains\People\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Academic\Services\TahunAjaranService;
use App\Domains\Foundation\Enums\JenisKelamin;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Services\PtkService;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * A guru is not turned into tendik while still teaching: running
 * assignments or groups in the active semester or later, or an active
 * homeroom role. Today is 26 November 2026, inside Ganjil 2026/2027.
 */
class GuruMenjadiTendikTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $superAdmin;

    private Semester $lama;

    private Semester $ganjil;

    private Semester $genap;

    private Rombel $xa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-26 09:00:00');
        $this->seed(PeranDanIzinSeeder::class);
        $this->superAdmin = User::factory()->superAdmin()->create();
        $lalu = app(TahunAjaranService::class)->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27']);
        $aktif = app(TahunAjaranService::class)->create(['nama' => '2026/2027', 'tanggal_mulai' => '2026-07-13', 'tanggal_selesai' => '2027-06-26']);
        app(TahunAjaranService::class)->activate($this->superAdmin, $aktif);
        $this->lama = $lalu->semester()->where('jenis', 'genap')->sole();
        $this->ganjil = $aktif->semester()->where('jenis', 'ganjil')->sole();
        $this->genap = $aktif->semester()->where('jenis', 'genap')->sole();
        $this->xa = Rombel::factory()->for($aktif)->create(['tingkat' => Tingkat::X, 'penanda' => 'A']);
    }

    public function test_a_guru_who_still_teaches_stays_guru_and_the_message_counts_each(): void
    {
        $hafida = $this->guru('Hafida');
        PenugasanMengajar::factory()->count(2)->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $this->xa->id, 'ptk_id' => $hafida->id]);
        KelompokMapelPilihan::factory()->create(['semester_id' => $this->genap->id, 'ptk_id' => $hafida->id]);
        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $hafida->id]);

        $this->assertValidationError('Hafida masih punya 2 penugasan mengajar, 1 kelompok mapel pilihan, dan 1 perwalian aktif, jadi tidak bisa diubah menjadi tendik.', fn () => $this->service()->update($this->superAdmin, $hafida, $this->editData($hafida, ['jenis_ptk' => 'tendik'])));
        $this->assertSame(JenisPtk::Guru, $hafida->fresh()->jenis_ptk);

        $eka = $this->guru('Eka');
        PenugasanMengajar::factory()->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $this->xa->id, 'ptk_id' => $eka->id]);

        $this->assertValidationError('Eka masih punya 1 penugasan mengajar, jadi tidak bisa diubah menjadi tendik.', fn () => $this->service()->update($this->superAdmin, $eka, $this->editData($eka, ['jenis_ptk' => 'tendik'])));
    }

    public function test_ended_assignments_and_earlier_semesters_do_not_block(): void
    {
        $darto = $this->guru('Darto');
        PenugasanMengajar::factory()->create(['semester_id' => $this->ganjil->id, 'rombel_id' => $this->xa->id, 'ptk_id' => $darto->id, 'tanggal_selesai' => '2026-10-01', 'catatan_selesai' => 'Mutasi']);
        PenugasanMengajar::factory()->create(['semester_id' => $this->lama->id, 'ptk_id' => $darto->id]);
        KelompokMapelPilihan::factory()->create(['semester_id' => $this->lama->id, 'ptk_id' => $darto->id]);
        WaliKelas::factory()->create(['rombel_id' => $this->xa->id, 'ptk_id' => $darto->id, 'tanggal_selesai' => '2026-10-01']);

        $this->service()->update($this->superAdmin, $darto, $this->editData($darto, ['jenis_ptk' => 'tendik']));

        $this->assertSame(JenisPtk::Tendik, $darto->fresh()->jenis_ptk);
    }

    private function guru(string $nama): Ptk
    {
        return Ptk::factory()->for(User::factory()->state(['name' => $nama, 'jenis_kelamin' => JenisKelamin::Perempuan]))->create();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function editData(Ptk $ptk, array $override = []): array
    {
        $ptk = $ptk->fresh();
        $user = $ptk->user;

        return [
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'nik' => null,
            'hapus_nik' => false,
            'jenis_kelamin' => $user->jenis_kelamin?->value,
            'tempat_lahir' => $user->tempat_lahir,
            'tanggal_lahir' => $user->tanggal_lahir?->toDateString(),
            'agama' => $user->agama?->value,
            'alamat' => $user->alamat,
            'no_hp' => $user->no_hp,
            'foto' => $user->foto,
            'jenis_ptk' => $ptk->jenis_ptk->value,
            'status_kepegawaian_id' => $ptk->status_kepegawaian_id,
            'nip' => $ptk->nip,
            'nuptk' => $ptk->nuptk,
            'gelar_depan' => $ptk->gelar_depan,
            'gelar_belakang' => $ptk->gelar_belakang,
            'kode' => $ptk->kode,
            'sertifikasi' => $ptk->sertifikasi,
            'tahun_sertifikasi' => $ptk->tahun_sertifikasi,
            ...$override,
        ];
    }

    private function service(): PtkService
    {
        return app(PtkService::class);
    }

    private function assertValidationError(string $pesan, callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertSame([$pesan], $exception->errors()['jenis_ptk'] ?? null, 'Errors: '.json_encode($exception->errors()));

            return;
        }

        $this->fail('Expected a validation error on [jenis_ptk].');
    }
}
