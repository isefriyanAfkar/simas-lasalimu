<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Kesiswaan\Events\TahapPoinTercapai;

/**
 * Titik sambung pemberitahuan kepada orang tua atau wali ketika seorang
 * siswa mencapai sebuah tahap tata tertib (TahapPoinTercapai). Kelak diisi
 * integrasi WA Gateway. Sekarang sengaja TANPA implementasi, TANPA binding,
 * dan TANPA listener: tidak ada pengiriman otomatis.
 *
 * Ketentuan bagi implementasinya kelak: pesan tidak boleh menyebut jenis
 * pelanggaran atau aturan yang dilanggar; cukup fakta bahwa tahap tertentu
 * tercapai dan permintaan menghubungi sekolah.
 */
interface PemberitahuanOrangTua
{
    /**
     * Memberitahu orang tua atau wali siswa bahwa $tahap tercapai.
     */
    public function tahapTercapai(TahapPoinTercapai $peristiwa): void;
}
