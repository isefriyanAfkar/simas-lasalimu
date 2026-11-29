<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\FormatRfid;
use chillerlan\QRCode\QRCode;

/**
 * The forms of a card code.
 *
 * RFID: readers type the card number in different ways ("0012345678",
 * "00BC614E", "00:BC:61:4E", lower case). normalkanRfid() brings a reading
 * into one form, uppercase hexadecimal without leading zeros:
 * - spaces, colons, dashes and dots are dropped, letters made uppercase
 * - with the school's reader format set to desimal, a reading of digits
 *   only is a decimal number and becomes hexadecimal (0012345678 → BC614E);
 *   a reading with letters is hexadecimal already
 * - with the format heksadesimal, every reading is hexadecimal
 * - leading zeros are dropped ("0" stays for zero)
 * - anything else (other characters, a decimal number past PHP_INT_MAX, more
 *   than 32 hexadecimal digits) is not a card reading: null
 * Readers that type the bytes in reverse order are not handled; a card is
 * registered and scanned on the same kind of reader.
 *
 * QR: the code is made by the system, 128 random bits written as 26
 * characters of Crockford's base32 alphabet (digits and uppercase letters
 * without I, L, O and U), so it cannot be guessed and has no symbol that a
 * keyboard layout could change.
 */
final class KodeKartu
{
    private const string ALFABET_QR = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const int PANJANG_QR = 26;

    private const int PANJANG_HEKSA_MAKS = 32;

    public static function normalkanRfid(string $dibaca, FormatRfid $format): ?string
    {
        $kode = strtoupper(str_replace([' ', ':', '-', '.'], '', trim($dibaca)));

        if ($kode === '') {
            return null;
        }

        if ($format === FormatRfid::Desimal && ctype_digit($kode)) {
            $angka = filter_var(ltrim($kode, '0') ?: '0', FILTER_VALIDATE_INT);

            if ($angka === false) {
                return null;
            }

            $kode = strtoupper(dechex($angka));
        }

        if (! ctype_xdigit($kode)) {
            return null;
        }

        $kode = ltrim($kode, '0') ?: '0';

        return strlen($kode) <= self::PANJANG_HEKSA_MAKS ? $kode : null;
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
     * The reading as a system-made QR code (trimmed, uppercase), or null
     * when it is not one.
     */
    public static function bentukQr(string $dibaca): ?string
    {
        $kode = strtoupper(trim($dibaca));

        return preg_match('/^['.self::ALFABET_QR.']{'.self::PANJANG_QR.'}$/', $kode) === 1 ? $kode : null;
    }

    /**
     * The QR image of a code, as an SVG data URI for an <img>.
     */
    public static function gambarQr(string $kode): string
    {
        return (string) (new QRCode)->render($kode);
    }
}
