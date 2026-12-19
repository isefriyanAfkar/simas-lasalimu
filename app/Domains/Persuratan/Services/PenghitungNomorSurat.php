<?php

namespace App\Domains\Persuratan\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Satu-satunya penulis tabel penghitung_nomor_surat: satu baris per jenis
 * ('keluar'; kelak 'masuk') per tahun kalender, dengan kolom terakhir berisi
 * nomor urut terakhir yang diberikan.
 *
 * Dua langkah:
 * 1. pastikanBaris, DI LUAR transaksi: insertOrIgnore menjamin barisnya ada.
 *    Tidak mengunci apa pun yang menunggu transaksi lain.
 * 2. berikutnya, WAJIB di dalam transaksi: mencari id baris, mengunci baris
 *    itu lewat primary key (lockForUpdate), menaikkan terakhir, dan
 *    mengembalikannya. Kenaikan ikut transaksi pemanggil, jadi batal bersama
 *    pemanggil bila transaksinya gagal dan tidak ada nomor yang terlewat.
 *    Tidak ada exists() dan tidak ada lockForUpdate pada rentang kosong,
 *    yang memicu kunci celah dan deadlock.
 *
 * Bila baris belum ada di dalam transaksi (pergantian tahun jatuh tepat di
 * antara dua langkah), berikutnya memanggil insertOrIgnore sekali, lalu
 * mengunci baris yang sudah pasti ada lewat indeks unik (jenis, tahun).
 *
 * Urutan kunci pemanggil (ajukan surat keluar): dokumen_resmi, lalu
 * kode_surat (bersama), lalu surat_keluar (primary key), terakhir
 * penghitung_nomor_surat (primary key). Penghitung selalu terakhir.
 */
class PenghitungNomorSurat
{
    public const string TABEL = 'penghitung_nomor_surat';

    /**
     * Menjamin baris penghitung jenis dan tahun itu ada. Aman dipanggil
     * berulang dan serentak; panggil di luar transaksi.
     */
    public function pastikanBaris(string $jenis, int $tahun): void
    {
        DB::table(self::TABEL)->insertOrIgnore([
            'jenis' => $jenis,
            'tahun' => $tahun,
            'terakhir' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Nomor urut berikutnya untuk jenis dan tahun itu. Wajib dipanggil di
     * dalam transaksi.
     *
     * @throws LogicException bila dipanggil di luar transaksi
     */
    public function berikutnya(string $jenis, int $tahun): int
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Nomor surat hanya boleh diambil di dalam transaksi.');
        }

        $id = DB::table(self::TABEL)->where('jenis', $jenis)->where('tahun', $tahun)->value('id');

        if ($id === null) {
            $this->pastikanBaris($jenis, $tahun);
            $id = DB::table(self::TABEL)->where('jenis', $jenis)->where('tahun', $tahun)->lockForUpdate()->value('id');
        }

        $baris = DB::table(self::TABEL)->where('id', $id)->lockForUpdate()->first();

        if ($baris === null) {
            throw new LogicException('Baris penghitung nomor surat tidak ditemukan.');
        }

        $nomor = (int) $baris->terakhir + 1;

        DB::table(self::TABEL)->where('id', $id)->update(['terakhir' => $nomor, 'updated_at' => now()]);

        return $nomor;
    }
}
