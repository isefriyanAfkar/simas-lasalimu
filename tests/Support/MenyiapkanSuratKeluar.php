<?php

namespace Tests\Support;

use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\PetugasPersuratan;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;

/**
 * Bahan bersama test surat keluar: satu Petugas Persuratan tendik, kepala
 * sekolah, kode 421.3, dan Pengaturan Sekolah yang cukup untuk menyusun
 * isi surat. Waktu dibekukan di $sekarang.
 */
trait MenyiapkanSuratKeluar
{
    protected Ptk $ptkPetugas;

    protected User $petugas;

    protected Ptk $kepala;

    protected KodeSurat $kode;

    protected function siapkanSuratKeluar(string $sekarang = '2026-01-15 10:00:00'): void
    {
        $this->seed(PeranDanIzinSeeder::class);
        $this->travelTo(CarbonImmutable::parse($sekarang, config('app.timezone')));
        config(['app.url' => 'https://simas.sekolah.id']);

        $this->ptkPetugas = Ptk::factory()->tendik()->create();
        $this->petugas = $this->ptkPetugas->user;
        $this->kepala = Ptk::factory()->for(User::factory()->state(['name' => 'Hafida']))->create(['nip' => '196501011990031001']);
        $this->kode = KodeSurat::factory()->create(['kode' => '421.3', 'nama' => 'Kurikulum']);

        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->nama_sekolah = 'SMA Negeri 1 Lasalimu';
        $pengaturan->npsn = '40201234';
        $pengaturan->alamat = 'Jl. Pendidikan No. 1';
        $pengaturan->kepala_sekolah_ptk_id = $this->kepala->id;
        $pengaturan->petugas_persuratan_ptk_ids = [(int) $this->ptkPetugas->id];
        $pengaturan->tempat_tanda_tangan = 'Lasalimu';
        $pengaturan->kop_instansi = ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'];
        $pengaturan->save();
        $this->lupakanInstanceSuratKeluar();
    }

    protected function lupakanInstanceSuratKeluar(): void
    {
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasPersuratan::class);
        app()->forgetInstance(CalonKepalaSekolah::class);
        app()->forgetInstance(DokumenResmiService::class);
    }

    /**
     * @param  array<string, mixed>  $ubah
     * @return array<string, mixed>
     */
    protected function isianSurat(array $ubah = []): array
    {
        return array_merge([
            'kode_surat_id' => $this->kode->id,
            'hal' => 'Undangan rapat dinas',
            'alamat_penerima' => "Yth. Kepala Dinas Pendidikan\ndi Tempat",
            'isi' => "Dengan hormat,\n\nKami mengundang Bapak/Ibu pada rapat dinas.\n\nTerima kasih.",
            'lampiran' => '1 berkas',
            'sifat' => 'biasa',
        ], $ubah);
    }

    protected function dokumenDari(SuratKeluar $surat): DokumenResmi
    {
        return DokumenResmi::query()->findOrFail($surat->dokumen_resmi_id);
    }

    /**
     * Meniru kepala sekolah membuka PDF (sidik pratinjau dicatat di sesi),
     * lalu menyetujui.
     */
    protected function setujuiSebagaiKepala(SuratKeluar $surat): void
    {
        $service = app(DokumenResmiService::class);
        $dokumen = $this->dokumenDari($surat);
        $service->catatSidikDibuka($this->kepala->user, $dokumen, $service->pratinjau($dokumen)->sidik);
        $service->setujui($this->kepala->user, $dokumen);
    }
}
