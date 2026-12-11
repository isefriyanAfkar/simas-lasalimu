<?php

namespace App\Domains\Attendance\Services;

use chillerlan\QRCode\QRCode;

/**
 * Bentuk kode kartu.
 *
 * RFID: pembaca USB 13,56 MHz mengetik UID kartu sebagai angka desimal lalu
 * Enter. Kode kartu RFID adalah UID itu apa adanya, teks tepat PANJANG_UID
 * angka dengan nol di depan tetap (0012345678). periksaUid() memeriksa
 * bacaan dan tidak mengonversi apa pun:
 * - spasi, tab, dan baris baru di awal dan akhir dibuang (pembaca
 *   mengirim Enter); tidak ada pembersihan lain;
 * - bacaan kosong, berisi spasi di tengah, berisi karakter selain angka
 *   (termasuk heksadesimal), atau panjangnya bukan PANJANG_UID ditolak
 *   dengan alasan berbahasa Indonesia;
 * - hasilnya selalu membawa bacaan asli, supaya baris yang ditolak
 *   (misalnya saat memindahkan data kartu lama) dapat dicatat bersama nilai
 *   aslinya.
 *
 * QR: kode dibuat sistem, 128 bit acak yang ditulis sebagai 26 karakter
 * abjad base32 Crockford (angka dan huruf besar tanpa I, L, O, dan U),
 * sehingga tidak bisa ditebak dan tidak memuat simbol yang bisa diubah tata
 * letak papan ketik.
 */
final class KodeKartu
{
    public const int PANJANG_UID = 10;

    private const string ALFABET_QR = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const int PANJANG_QR = 26;

    private const string KARAKTER_PEMBATAS = " \t\r\n";

    /**
     * Memeriksa bacaan pembaca RFID sebagai UID. Pemeriksaan berurutan:
     * kosong, spasi di tengah, karakter selain angka, lalu panjang.
     */
    public static function periksaUid(string $asli): HasilUid
    {
        $bacaan = trim($asli, self::KARAKTER_PEMBATAS);

        if ($bacaan === '') {
            return HasilUid::ditolak($asli, 'Bacaan kartu kosong. Tempelkan kartu ke pembaca.');
        }

        if (preg_match('/[ \t\r\n]/', $bacaan) === 1) {
            return HasilUid::ditolak($asli, 'UID tidak boleh berisi spasi di tengah angka.');
        }

        if (preg_match('/\A[0-9]+\z/', $bacaan) !== 1) {
            return HasilUid::ditolak($asli, 'UID hanya boleh berisi angka 0–9. Bacaan heksadesimal (berisi huruf A–F) ditolak; atur pembaca agar mengetik '.self::PANJANG_UID.' angka desimal.');
        }

        if (strlen($bacaan) !== self::PANJANG_UID) {
            return HasilUid::ditolak($asli, 'UID harus tepat '.self::PANJANG_UID.' angka, bacaan ini '.strlen($bacaan).' angka.');
        }

        return HasilUid::diterima($asli, $bacaan);
    }

    public static function qrBaru(): string
    {
        $bit = '';

        foreach (str_split(random_bytes(16)) as $bita) {
            $bit .= str_pad(decbin(ord($bita)), 8, '0', STR_PAD_LEFT);
        }

        $kode = '';

        foreach (str_split(str_pad($bit, self::PANJANG_QR * 5, '0'), 5) as $potongan) {
            $kode .= self::ALFABET_QR[bindec($potongan)];
        }

        return $kode;
    }

    /**
     * Bacaan sebagai kode QR buatan sistem (dipangkas, huruf besar), atau
     * null kalau bukan.
     */
    public static function bentukQr(string $dibaca): ?string
    {
        $kode = strtoupper(trim($dibaca));

        return preg_match('/^['.self::ALFABET_QR.']{'.self::PANJANG_QR.'}$/', $kode) === 1 ? $kode : null;
    }

    /**
     * Gambar QR sebuah kode, berupa data URI SVG untuk elemen img.
     */
    public static function gambarQr(string $kode): string
    {
        return (string) (new QRCode)->render($kode);
    }
}
