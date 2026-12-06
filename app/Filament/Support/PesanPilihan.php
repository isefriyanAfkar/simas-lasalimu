<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Select;

/**
 * Pesan bawaan ketika pilihan di sebuah Select tidak ada lagi di daftar
 * pilihan saat disimpan (aturan "in" Filament), misalnya karena data itu
 * baru saja dihapus atau diubah pengguna lain selagi form terbuka.
 *
 * Isian yang tahu sebabnya memberi pesan sendiri lewat
 * validationMessages(['in' => ...]), dan pesan itu yang dipakai. Perhatikan:
 * validationMessages() mengganti seluruh daftar pesan, jadi Select yang
 * memberi pesan untuk aturan lain harus menyertakan 'in' juga, kalau tidak
 * pesan bawaan ini hilang dari isian itu.
 */
final class PesanPilihan
{
    public const string BAWAAN = 'Pilihan ini baru saja berubah atau dihapus. Muat ulang halaman, lalu pilih lagi.';

    public const string GURU = 'Guru ini baru saja dinonaktifkan. Pilih guru lain.';

    /**
     * Dipanggil sekali dari AppServiceProvider::boot().
     */
    public static function daftarkan(): void
    {
        Select::configureUsing(fn (Select $isian): Select => $isian->validationMessages(['in' => self::BAWAAN]));
    }
}
