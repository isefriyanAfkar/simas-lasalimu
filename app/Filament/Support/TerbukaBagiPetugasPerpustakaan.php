<?php

namespace App\Filament\Support;

/**
 * Penanda halaman, resource, atau widget panel guru (/guru) yang BOLEH
 * dibuka Petugas Perpustakaan yang bukan guru (tendik). Semua yang lain di
 * panel guru khusus guru aktif (lihat KhususGuru): bawaannya tertutup.
 * Penanda ini terpisah dari TerbukaBagiPetugasPersuratan, supaya petugas
 * satu modul tidak membuka halaman modul lain.
 *
 * Yang bertanda hanya:
 * - halaman awal (HariIni) dan halaman buat kata sandi, yang memang untuk
 *   semua akun yang boleh membuka panel;
 * - halaman perpustakaan (namespace App\Filament\Guru\Pages\Perpustakaan),
 *   yang menjaga aksesnya sendiri lewat PetugasPerpustakaan.
 *
 * PenjagaBawaanPetugasPerpustakaanTest menelusuri registry panel dan gagal
 * bila ada yang bertanda di luar daftar itu, atau yang tidak bertanda
 * tetapi terbuka bagi tendik petugas perpustakaan.
 */
interface TerbukaBagiPetugasPerpustakaan {}
