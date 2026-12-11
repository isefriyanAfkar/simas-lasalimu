<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Services\KodeKartu;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KodeKartuTest extends TestCase
{
    public function test_uid_sepuluh_angka_disimpan_persis_dengan_nol_di_depan(): void
    {
        $hasil = KodeKartu::periksaUid('0012345678');

        $this->assertSame(['0012345678', '0012345678', null, true], [$hasil->asli, $hasil->uid, $hasil->alasan, $hasil->sah()]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bacaanDenganPembatasPembaca(): array
    {
        return [
            'berakhiran enter' => ["0012345678\r\n"],
            'diawali baris baru' => ["\n0012345678"],
            'diapit spasi' => [' 0012345678 '],
            'diapit tab' => ["\t0012345678\t"],
        ];
    }

    #[DataProvider('bacaanDenganPembatasPembaca')]
    public function test_spasi_dan_baris_baru_di_awal_dan_akhir_dibuang(string $dibaca): void
    {
        $hasil = KodeKartu::periksaUid($dibaca);

        $this->assertSame(['0012345678', true, $dibaca], [$hasil->uid, $hasil->sah(), $hasil->asli]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function bacaanDitolak(): array
    {
        $bukanAngka = 'UID hanya boleh berisi angka 0–9. Bacaan heksadesimal (berisi huruf A–F) ditolak; atur pembaca agar mengetik 10 angka desimal.';

        return [
            'heksadesimal' => ['00BC614E', $bukanAngka],
            'sepuluh karakter berisi huruf' => ['00123A5678', $bukanAngka],
            'dengan titik dua' => ['00:BC:61:4E', $bukanAngka],
            'dengan tanda hubung' => ['0012-45678', $bukanAngka],
            'delapan angka' => ['12345678', 'UID harus tepat 10 angka, bacaan ini 8 angka.'],
            'sembilan angka' => ['123456789', 'UID harus tepat 10 angka, bacaan ini 9 angka.'],
            'sebelas angka' => ['00123456789', 'UID harus tepat 10 angka, bacaan ini 11 angka.'],
            'dua belas angka' => ['001234567890', 'UID harus tepat 10 angka, bacaan ini 12 angka.'],
            'satu karakter' => ['7', 'UID harus tepat 10 angka, bacaan ini 1 angka.'],
            'kosong' => ['', 'Bacaan kartu kosong. Tempelkan kartu ke pembaca.'],
            'hanya spasi' => ['   ', 'Bacaan kartu kosong. Tempelkan kartu ke pembaca.'],
            'hanya enter' => ["\r\n", 'Bacaan kartu kosong. Tempelkan kartu ke pembaca.'],
            'spasi di tengah' => ['00123 45678', 'UID tidak boleh berisi spasi di tengah angka.'],
            'tab di tengah' => ["00123\t45678", 'UID tidak boleh berisi spasi di tengah angka.'],
            'baris baru di tengah' => ["00123\n45678", 'UID tidak boleh berisi spasi di tengah angka.'],
        ];
    }

    #[DataProvider('bacaanDitolak')]
    public function test_bacaan_yang_tidak_sah_ditolak_dengan_alasan_dan_nilai_asli(string $dibaca, string $alasan): void
    {
        $hasil = KodeKartu::periksaUid($dibaca);

        $this->assertSame([false, null, $alasan, $dibaca], [$hasil->sah(), $hasil->uid, $hasil->alasan, $hasil->asli]);
    }

    public function test_bacaan_heksadesimal_tidak_dikonversi_ke_angka(): void
    {
        $this->assertNull(KodeKartu::periksaUid('BC614E')->uid);
        $this->assertNull(KodeKartu::periksaUid('00BC614E')->uid);
    }

    public function test_a_qr_code_is_26_characters_of_the_crockford_alphabet_and_never_repeats(): void
    {
        $kode = [];

        foreach (range(1, 1000) as $_) {
            $baru = KodeKartu::qrBaru();
            $this->assertMatchesRegularExpression('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/', $baru);
            $kode[] = $baru;
        }

        $this->assertCount(1000, array_unique($kode));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function bacaanQr(): array
    {
        return [
            'apa adanya' => ['0123456789ABCDEFGHJKMNPQRS', '0123456789ABCDEFGHJKMNPQRS'],
            'huruf kecil dan spasi' => [' 0123456789abcdefghjkmnpqrs ', '0123456789ABCDEFGHJKMNPQRS'],
            'huruf I tidak dipakai' => ['0123456789ABCDEFGHIKMNPQRS', null],
            'terlalu pendek' => ['0123456789ABCDEFGHJKMNPQR', null],
            'nomor rfid' => ['0012345678', null],
        ];
    }

    #[DataProvider('bacaanQr')]
    public function test_a_qr_reading_is_recognised_only_in_its_own_form(string $dibaca, ?string $harapan): void
    {
        $this->assertSame($harapan, KodeKartu::bentukQr($dibaca));
    }

    public function test_the_qr_image_is_an_svg_data_uri(): void
    {
        $this->assertStringStartsWith('data:image/svg+xml;base64,', KodeKartu::gambarQr(KodeKartu::qrBaru()));
    }
}
