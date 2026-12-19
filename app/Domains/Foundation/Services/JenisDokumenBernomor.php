<?php

namespace App\Domains\Foundation\Services;

use Carbon\CarbonImmutable;

/**
 * Kontrak tambahan, opsional, untuk jenis dokumen resmi yang bernomor (mis.
 * surat keluar). Jenis bernomor mengimplementasikan JenisDokumen sekaligus
 * kontrak ini; jenis lain tidak perlu menyentuhnya dan berperilaku seperti
 * semula.
 *
 * DokumenResmiService::ajukan memanggil kedua method sekali per pengajuan,
 * dengan $tanggal yang sama (hari ini di sekolah, WaktuSekolah::hariIni):
 *
 * 1. siapkanNomor, DI LUAR transaksi ajukan dan sebelum transaksi dibuka.
 *    Tempat memastikan baris penghitung ada (insertOrIgnore). Tidak boleh
 *    memberi nomor.
 * 2. beriNomor, DI DALAM transaksi ajukan, sesudah dokumen dikunci dan
 *    terbukti berstatus Draf, sebelum validasiIsian dan isiSaatIni. Wajib
 *    idempoten: sumber yang sudah bernomor tidak pernah diberi nomor lagi.
 *    Semua tulisannya ikut transaksi ajukan dan batal bersamanya bila
 *    ajukan gagal.
 *
 * Karena siapkanNomor harus berjalan di luar transaksi, pemanggil ajukan
 * tidak boleh membungkusnya dalam DB::transaction luar. isiSaatIni tetap
 * murni: hanya membaca nomor yang sudah tersimpan, tidak pernah memberinya.
 */
interface JenisDokumenBernomor
{
    /**
     * Menyiapkan bahan pemberian nomor untuk $tanggal (mis. memastikan baris
     * penghitung tahun itu ada). Dipanggil di luar transaksi; tidak memberi
     * nomor.
     */
    public function siapkanNomor(CarbonImmutable $tanggal): void;

    /**
     * Memberi nomor pada sumber $sumberId bila belum bernomor. Dipanggil di
     * dalam transaksi ajukan; idempoten.
     */
    public function beriNomor(int $sumberId, CarbonImmutable $tanggal): void;
}
