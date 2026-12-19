<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Filament\Support\KhususGuru;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * Langkah pertama tukar jam di panel guru: guru memilih kelasnya, jam
 * pelajaran hari ini, dan jam asli yang diganti, lalu lanjut ke Isi jurnal
 * mode tukar. Pilihan dibaca dari PertemuanGuru (pilihanSasaranTukar,
 * pilihanJamTukar, calonJamAsli); yang memutuskan tetap
 * JurnalMengajarService::tukar saat jurnal disimpan. Halaman ini tidak
 * menulis apa pun. Pilihan kelas dan jam dibaca sekali saat halaman
 * dibuka, calon jam asli sekali setiap kali kelas dipilih; keduanya
 * disimpan selama halaman terbuka, jadi memilih jam tidak membaca ulang
 * roster. lanjut() memeriksa pilihan dengan bacaan baru.
 */
class MengajarDiLuarJadwal extends Page
{
    use KhususGuru;

    protected string $view = 'filament.guru.pages.mengajar-di-luar-jadwal';

    protected static ?string $title = 'Mengajar di luar jadwal';

    protected static bool $shouldRegisterNavigation = false;

    public string $sasaran = '';

    public ?int $jamMulaiKe = null;

    public ?int $jamSelesaiKe = null;

    /**
     * Jam asli sebagai "tanggal|kunci blok".
     */
    public string $asli = '';

    /**
     * Pilihan kelas dan jam hari ini, dibaca sekali saat halaman dibuka.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $pilihanSasaran = [];

    /**
     * @var array<int, string>
     */
    #[Locked]
    public array $pilihanJam = [];

    /**
     * Calon jam asli kelas terpilih, dibaca sekali setiap kali kelas
     * dipilih (updatedSasaran), bukan di setiap request: memilih jam tidak
     * membaca ulang roster. Hanya untuk tampilan; lanjut() memeriksa
     * pilihan dengan bacaan baru.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $pilihanAsli = [];

    public function mount(): void
    {
        $ptk = $this->ptk();
        $this->pilihanSasaran = app(PertemuanGuru::class)->pilihanSasaranTukar($ptk);
        $this->pilihanJam = app(PertemuanGuru::class)->pilihanJamTukar($ptk);
    }

    public function updatedSasaran(): void
    {
        $this->asli = '';
        $this->pilihanAsli = $this->bacaPilihanAsli();
    }

    public function lanjut(): void
    {
        $ptk = $this->ptk();
        $pilihanJam = array_keys(app(PertemuanGuru::class)->pilihanJamTukar($ptk));

        $this->validate([
            'sasaran' => ['required', Rule::in(array_keys(app(PertemuanGuru::class)->pilihanSasaranTukar($ptk)))],
            'jamMulaiKe' => ['required', Rule::in($pilihanJam)],
            'jamSelesaiKe' => ['required', Rule::in($pilihanJam), 'gte:jamMulaiKe'],
            'asli' => ['required', Rule::in(array_keys($this->bacaPilihanAsli()))],
        ], [
            'sasaran.*' => 'Pilih kelas yang Anda ajar.',
            'jamMulaiKe.*' => 'Pilih jam pelajaran hari ini yang kosong.',
            'jamSelesaiKe.*' => 'Pilih jam selesai yang sama atau sesudah jam mulai.',
            'asli.*' => 'Pilih jam asli yang diganti.',
        ]);

        $this->redirect(IsiJurnal::getUrl(['tukar' => $this->sasaran, 'dari' => $this->jamMulaiKe, 'sampai' => $this->jamSelesaiKe, 'asli' => $this->asli]), navigate: true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'kembali' => HariIni::getUrl(),
        ];
    }

    /**
     * Calon jam asli untuk kelas terpilih: "tanggal|kunci" => "Senin, 7
     * Desember 2026 · Jam ke-3 · 08.30–09.15".
     *
     * @return array<string, string>
     */
    private function bacaPilihanAsli(): array
    {
        if ($this->sasaran === '') {
            return [];
        }

        $pilihan = [];

        foreach (app(PertemuanGuru::class)->calonJamAsli($this->ptk(), $this->sasaran) as $blok) {
            $pilihan[self::kunciAsli($blok)] = CarbonImmutable::parse($blok->tanggal)->locale('id')->translatedFormat('l, j F Y').' · '.$blok->jam().' · '.$blok->pukul();
        }

        return $pilihan;
    }

    /**
     * "2026-12-07|r12-m5-j3": tanggal dan kunci blok jam asli.
     */
    public static function kunciAsli(BlokPertemuan $blok): string
    {
        return $blok->tanggal.'|'.$blok->kunci();
    }

    private function ptk(): Ptk
    {
        /** @var User $pengguna */
        $pengguna = Filament::auth()->user();

        /** @var Ptk */
        return $pengguna->ptk;
    }
}
