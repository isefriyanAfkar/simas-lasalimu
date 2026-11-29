<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\FormatRfid;
use App\Domains\Attendance\Services\KodeKartu;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KodeKartuTest extends TestCase
{
    /**
     * @return array<string, array{string, FormatRfid, string|null}>
     */
    public static function bacaanRfid(): array
    {
        return [
            'heksa dengan pemisah' => [' 00 BC:61-4E ', FormatRfid::Heksadesimal, 'BC614E'],
            'heksa huruf kecil' => ['bc614e', FormatRfid::Heksadesimal, 'BC614E'],
            'heksa titik' => ['00.BC.61.4E', FormatRfid::Heksadesimal, 'BC614E'],
            'heksa hanya angka' => ['0012345678', FormatRfid::Heksadesimal, '12345678'],
            'desimal sepuluh digit' => ['0012345678', FormatRfid::Desimal, 'BC614E'],
            'desimal tanpa nol' => ['12345678', FormatRfid::Desimal, 'BC614E'],
            'desimal 7 byte' => ['72057594037927935', FormatRfid::Desimal, 'FFFFFFFFFFFFFF'],
            'desimal nol saja' => ['0000', FormatRfid::Desimal, '0'],
            'desimal berisi huruf dibaca sebagai heksa' => ['00BC614E', FormatRfid::Desimal, 'BC614E'],
            'huruf bukan heksa' => ['00BC614G', FormatRfid::Heksadesimal, null],
            'simbol' => ['BC61#4E', FormatRfid::Heksadesimal, null],
            'kosong' => ['  ', FormatRfid::Desimal, null],
            'desimal terlalu besar' => ['9999999999999999999', FormatRfid::Desimal, null],
            'heksa terlalu panjang' => [str_repeat('A', 33), FormatRfid::Heksadesimal, null],
        ];
    }

    #[DataProvider('bacaanRfid')]
    public function test_an_rfid_reading_is_brought_into_one_form(string $dibaca, FormatRfid $format, ?string $harapan): void
    {
        $this->assertSame($harapan, KodeKartu::normalkanRfid($dibaca, $format));
    }

    public function test_a_decimal_and_a_hexadecimal_reader_give_the_same_code_for_one_card(): void
    {
        $this->assertSame(KodeKartu::normalkanRfid('0012345678', FormatRfid::Desimal), KodeKartu::normalkanRfid('00BC614E', FormatRfid::Heksadesimal));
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
