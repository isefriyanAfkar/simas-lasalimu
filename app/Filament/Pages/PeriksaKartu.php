<?php

namespace App\Filament\Pages;

use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\HasilPeriksaKartu;
use App\Domains\Attendance\Services\PemeriksaKartu;
use App\Domains\Foundation\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\URL;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Mencocokkan kartu atau stiker dengan pemiliknya. Pembaca RFID USB dan
 * pemindai QR USB mengetik ke kolom bacaan lalu Enter (periksa); hasilnya
 * dari PemeriksaKartu::periksa: bacaan tidak sah (dengan alasannya), kode
 * belum terdaftar, kartu aktif, atau kartu yang sudah tidak aktif (pemilik
 * terakhir, alasan, dan waktu dinonaktifkan). Setiap bacaan baru menghapus
 * hasil lama, mengosongkan kolom, dan mengirim event browser fokus-bacaan
 * (didengar x-on:fokus-bacaan.window di view; bagian kecil JavaScript itu
 * tidak diuji PHPUnit). Layar ini hanya membaca: tidak menulis kartu dan
 * tidak mencatat log. Layar tidak memuat aturan bisnis.
 *
 * Terbuka bagi yang boleh melihat kartu presensi (operator, Petugas
 * Presensi, super admin lewat Gate::before). Foto pemilik lewat tautan
 * bertanda tangan presensi.foto (berlaku dua menit, seperti Daftar UID).
 */
class PeriksaKartu extends Page
{
    protected string $view = 'filament.pages.periksa-kartu';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 56;

    protected static ?string $navigationLabel = 'Periksa Kartu';

    protected static ?string $title = 'Periksa Kartu';

    protected static ?string $slug = 'periksa-kartu';

    /**
     * Isi kolom bacaan (diketik pembaca, lalu Enter).
     */
    public string $bacaan = '';

    /**
     * Hasil pemeriksaan terakhir yang siap tampil, atau null.
     *
     * @var array{status: string, bacaan: string|null, alasanTidakSah: string|null, kodeDibaca: string|null, jenis: string|null, kodeTampil: string|null, nama: string|null, userId: int|null, adaFoto: bool, keterangan: string|null, statusPemilik: string|null, alasanNonaktif: string|null, dinonaktifkanPada: string|null}|null
     */
    #[Locked]
    public ?array $hasil = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', KartuPresensi::class);
    }

    /**
     * Dipanggil saat Enter di kolom bacaan. Bacaan kosong tidak melakukan
     * apa-apa.
     */
    public function periksa(): void
    {
        $bacaan = trim($this->bacaan);

        if ($bacaan === '') {
            return;
        }

        $this->hasil = $this->untukTampil(app(PemeriksaKartu::class)->periksa($bacaan));
        $this->bacaan = '';
        $this->dispatch('fokus-bacaan');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $hasil = $this->hasil;
        $fotoUrl = $hasil !== null && $hasil['adaFoto'] && $hasil['userId'] !== null
            ? URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $hasil['userId']])
            : null;

        return [
            'fotoUrl' => $fotoUrl,
            'inisial' => $hasil === null || $hasil['nama'] === null ? '' : mb_strtoupper(mb_substr($hasil['nama'], 0, 1)),
        ];
    }

    /**
     * @return array{status: string, bacaan: string|null, alasanTidakSah: string|null, kodeDibaca: string|null, jenis: string|null, kodeTampil: string|null, nama: string|null, userId: int|null, adaFoto: bool, keterangan: string|null, statusPemilik: string|null, alasanNonaktif: string|null, dinonaktifkanPada: string|null}
     */
    private function untukTampil(HasilPeriksaKartu $hasil): array
    {
        return [
            'status' => $hasil->status->value,
            'bacaan' => $hasil->bacaan,
            'alasanTidakSah' => $hasil->alasanTidakSah,
            'kodeDibaca' => $hasil->kodeDibaca,
            'jenis' => $hasil->jenis?->label(),
            'kodeTampil' => $hasil->kodeTampil,
            'nama' => $hasil->namaPemilik,
            'userId' => $hasil->userId,
            'adaFoto' => $hasil->pathFoto !== null,
            'keterangan' => $hasil->keteranganPemilik,
            'statusPemilik' => $hasil->statusPemilik,
            'alasanNonaktif' => $hasil->alasanNonaktif?->label(),
            'dinonaktifkanPada' => $hasil->dinonaktifkanPada?->format('d/m/Y H:i'),
        ];
    }
}
