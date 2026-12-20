<?php

namespace App\Filament\Support;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Perpustakaan\Services\RekapPerpustakaan;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;

/**
 * Bahan bersama halaman Rekap Perpustakaan di panel guru (petugas dan
 * kepala sekolah) dan panel admin (operator dan super admin): pilihan
 * bulan (bawaan bulan berjalan, 24 bulan ke belakang) dan data tampilan
 * dari RekapPerpustakaan. Halaman hanya memanggil pembaca itu; hak lihat
 * dijaga canAccess halaman masing-masing dan diperiksa lagi oleh pembaca.
 * Halaman bertampilan satu tampilan Blade (filament.pages.rekap-perpustakaan)
 * dan tidak memakai tabel Filament. Tombol header "Unduh PDF" membuka
 * rute perpustakaan.rekap.pdf untuk bulan terpilih di tab baru.
 */
trait TampilanRekapPerpustakaan
{
    /**
     * Bulan terpilih berbentuk Y-m.
     */
    public string $bulan = '';

    public function mount(): void
    {
        $this->bulan = app(WaktuSekolah::class)->sekarang()->format('Y-m');
    }

    /**
     * Tombol unduh PDF rekap bulan yang sedang dipilih (L15), dibuka di tab
     * baru. Hak diperiksa lagi di server oleh RekapPerpustakaanPdfController.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('unduhPdf')
                ->label('Unduh PDF')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->url(fn (): string => route('perpustakaan.rekap.pdf', $this->bulanTerpilih()), shouldOpenInNewTab: true),
        ];
    }

    /**
     * Bulan terpilih yang sah (Y-m): isian klien yang bukan salah satu
     * pilihan jatuh ke bulan berjalan.
     */
    private function bulanTerpilih(): string
    {
        $pilihan = $this->pilihanBulan();

        return array_key_exists($this->bulan, $pilihan) ? $this->bulan : (string) array_key_first($pilihan);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $pilihan = $this->pilihanBulan();
        $bulan = $this->bulanTerpilih();
        [$tahun, $nomor] = array_map('intval', explode('-', $bulan));

        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return [
            'pilihanBulan' => $pilihan,
            'bulanTerpilih' => $bulan,
            'rekap' => app(RekapPerpustakaan::class)->bulan($pelaku, $tahun, $nomor),
        ];
    }

    /**
     * Bulan berjalan dan 23 bulan sebelumnya, yang terbaru di atas.
     *
     * @return array<string, string> Y-m => nama bulan dan tahun
     */
    private function pilihanBulan(): array
    {
        $bulanIni = app(WaktuSekolah::class)->sekarang()->startOfMonth();
        $pilihan = [];

        for ($mundur = 0; $mundur < 24; $mundur++) {
            $bulan = $bulanIni->subMonthsNoOverflow($mundur);
            $pilihan[$bulan->format('Y-m')] = $bulan->translatedFormat('F Y');
        }

        return $pilihan;
    }
}
