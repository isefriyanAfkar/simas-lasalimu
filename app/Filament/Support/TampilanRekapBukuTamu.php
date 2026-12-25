<?php

namespace App\Filament\Support;

use App\Domains\BukuTamu\Services\RekapBukuTamu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;

/**
 * Bahan bersama halaman Rekap Buku Tamu di panel admin (operator) dan panel
 * guru (kepala sekolah): pilihan bulan (bawaan bulan berjalan, 24 bulan ke
 * belakang), data dari RekapBukuTamu, dan tombol unduh PDF.
 */
trait TampilanRekapBukuTamu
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
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('unduhPdf')
                ->label('Unduh PDF')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->url(fn (): string => route('buku-tamu.rekap.pdf', $this->bulanTerpilih()), shouldOpenInNewTab: true),
        ];
    }

    /**
     * Isian klien yang bukan salah satu pilihan jatuh ke bulan berjalan.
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
        $bulan = $this->bulanTerpilih();
        [$tahun, $nomor] = array_map('intval', explode('-', $bulan));

        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return [
            'pilihanBulan' => $this->pilihanBulan(),
            'bulanTerpilih' => $bulan,
            'rekap' => app(RekapBukuTamu::class)->bulan($pelaku, $tahun, $nomor),
        ];
    }

    /**
     * @return array<string, string> Y-m => nama bulan dan tahun
     */
    private function pilihanBulan(): array
    {
        $bulanIni = app(WaktuSekolah::class)->sekarang()->startOfMonth();
        $pilihan = [];

        for ($mundur = 0; $mundur < 24; $mundur++) {
            $bulan = $bulanIni->subMonthsNoOverflow($mundur);
            $pilihan[$bulan->format('Y-m')] = $bulan->locale('id')->translatedFormat('F Y');
        }

        return $pilihan;
    }
}
