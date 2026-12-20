<?php

namespace App\Filament\Support;

/**
 * Penanda halaman, resource, atau widget panel guru (/guru) yang BOLEH
 * dibuka Petugas Persuratan yang bukan guru (tendik). Semua yang lain di
 * panel guru khusus guru aktif (lihat KhususGuru): bawaannya tertutup.
 * Penanda modul lain (TerbukaBagiPetugasPerpustakaan) terpisah, supaya
 * petugas satu modul tidak membuka halaman modul satunya.
 *
 * Yang bertanda hanya:
 * - halaman awal (HariIni) dan halaman buat kata sandi, yang memang untuk
 *   semua akun yang boleh membuka panel;
 * - halaman persuratan (namespace App\Filament\Guru\Pages\Persuratan),
 *   yang menjaga aksesnya sendiri lewat PetugasPersuratan.
 *
 * PenjagaBawaanPanelGuruTest menelusuri registry panel dan gagal bila ada
 * yang bertanda di luar daftar itu, atau yang tidak bertanda tetapi
 * terbuka bagi tendik petugas.
 */
interface TerbukaBagiPetugasPersuratan {}
