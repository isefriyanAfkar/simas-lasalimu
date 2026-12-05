<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Services\PenyusunJamCepat;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PenyusunJamCepatTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, list<array{string, string, string}>}>
     */
    public static function susunan(): array
    {
        return [
            'Senin: upacara, 7 jam, istirahat sesudah jam ke-3, apel' => [
                ['mulai' => '07:00', 'pembuka' => 'upacara', 'lama_pembuka' => 60, 'jumlah_jam' => 7, 'lama_pelajaran' => 45, 'istirahat' => [['sesudah_jam' => 3, 'lama' => 15]], 'penutup' => 'apel', 'lama_penutup' => 15],
                [
                    ['upacara', '07:00', '08:00'],
                    ['pelajaran', '08:00', '08:45'],
                    ['pelajaran', '08:45', '09:30'],
                    ['pelajaran', '09:30', '10:15'],
                    ['istirahat', '10:15', '10:30'],
                    ['pelajaran', '10:30', '11:15'],
                    ['pelajaran', '11:15', '12:00'],
                    ['pelajaran', '12:00', '12:45'],
                    ['pelajaran', '12:45', '13:30'],
                    ['apel', '13:30', '13:45'],
                ],
            ],
            'Reguler: apel, 8 jam, istirahat sesudah jam ke-4, apel' => [
                ['mulai' => '07:00', 'pembuka' => 'apel', 'lama_pembuka' => 15, 'jumlah_jam' => 8, 'lama_pelajaran' => 45, 'istirahat' => [['sesudah_jam' => 4, 'lama' => 15]], 'penutup' => 'apel', 'lama_penutup' => 15],
                [
                    ['apel', '07:00', '07:15'],
                    ['pelajaran', '07:15', '08:00'],
                    ['pelajaran', '08:00', '08:45'],
                    ['pelajaran', '08:45', '09:30'],
                    ['pelajaran', '09:30', '10:15'],
                    ['istirahat', '10:15', '10:30'],
                    ['pelajaran', '10:30', '11:15'],
                    ['pelajaran', '11:15', '12:00'],
                    ['pelajaran', '12:00', '12:45'],
                    ['pelajaran', '12:45', '13:30'],
                    ['apel', '13:30', '13:45'],
                ],
            ],
            'Jumat: apel 06.45, 6 jam, istirahat sesudah jam ke-3, apel' => [
                ['mulai' => '06:45', 'pembuka' => 'apel', 'lama_pembuka' => 15, 'jumlah_jam' => 6, 'lama_pelajaran' => 45, 'istirahat' => [['sesudah_jam' => 3, 'lama' => 15]], 'penutup' => 'apel', 'lama_penutup' => 15],
                [
                    ['apel', '06:45', '07:00'],
                    ['pelajaran', '07:00', '07:45'],
                    ['pelajaran', '07:45', '08:30'],
                    ['pelajaran', '08:30', '09:15'],
                    ['istirahat', '09:15', '09:30'],
                    ['pelajaran', '09:30', '10:15'],
                    ['pelajaran', '10:15', '11:00'],
                    ['pelajaran', '11:00', '11:45'],
                    ['apel', '11:45', '12:00'],
                ],
            ],
            'Ramadan: tanpa pembuka dan penutup, 6 jam 35 menit, istirahat 10 menit' => [
                ['mulai' => '07:30', 'pembuka' => 'tidak_ada', 'lama_pembuka' => 15, 'jumlah_jam' => 6, 'lama_pelajaran' => 35, 'istirahat' => [['sesudah_jam' => 3, 'lama' => 10]], 'penutup' => 'tidak_ada', 'lama_penutup' => 15],
                [
                    ['pelajaran', '07:30', '08:05'],
                    ['pelajaran', '08:05', '08:40'],
                    ['pelajaran', '08:40', '09:15'],
                    ['istirahat', '09:15', '09:25'],
                    ['pelajaran', '09:25', '10:00'],
                    ['pelajaran', '10:00', '10:35'],
                    ['pelajaran', '10:35', '11:10'],
                ],
            ],
            'dua istirahat, diisi tidak berurutan' => [
                ['mulai' => '07:00', 'pembuka' => 'tidak_ada', 'lama_pembuka' => 15, 'jumlah_jam' => 8, 'lama_pelajaran' => 45, 'istirahat' => [['sesudah_jam' => 6, 'lama' => 15], ['sesudah_jam' => 2, 'lama' => 10]], 'penutup' => 'tidak_ada', 'lama_penutup' => 15],
                [
                    ['pelajaran', '07:00', '07:45'],
                    ['pelajaran', '07:45', '08:30'],
                    ['istirahat', '08:30', '08:40'],
                    ['pelajaran', '08:40', '09:25'],
                    ['pelajaran', '09:25', '10:10'],
                    ['pelajaran', '10:10', '10:55'],
                    ['pelajaran', '10:55', '11:40'],
                    ['istirahat', '11:40', '11:55'],
                    ['pelajaran', '11:55', '12:40'],
                    ['pelajaran', '12:40', '13:25'],
                ],
            ],
            'tepat di batas: selesai 23.59, lama 5 menit' => [
                ['mulai' => '23:49', 'pembuka' => 'apel', 'lama_pembuka' => 5, 'jumlah_jam' => 1, 'lama_pelajaran' => 5, 'istirahat' => [], 'penutup' => 'tidak_ada', 'lama_penutup' => 15],
                [
                    ['apel', '23:49', '23:54'],
                    ['pelajaran', '23:54', '23:59'],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $isian
     * @param  list<array{string, string, string}>  $harapan
     */
    #[DataProvider('susunan')]
    public function test_it_arranges_the_rows_in_order(array $isian, array $harapan): void
    {
        $this->assertSame(self::baris($harapan), app(PenyusunJamCepat::class)->susun($isian));
    }

    public function test_the_lengths_of_an_opening_and_closing_that_are_not_used_are_ignored(): void
    {
        $baris = app(PenyusunJamCepat::class)->susun([
            'mulai' => '07:00', 'pembuka' => 'tidak_ada', 'jumlah_jam' => '2', 'lama_pelajaran' => '45', 'penutup' => 'tidak_ada',
        ]);

        $this->assertSame(self::baris([['pelajaran', '07:00', '07:45'], ['pelajaran', '07:45', '08:30']]), $baris);
    }

    public function test_twenty_rows_are_allowed(): void
    {
        $baris = app(PenyusunJamCepat::class)->susun(['mulai' => '06:00', 'pembuka' => 'apel', 'lama_pembuka' => 15, 'jumlah_jam' => 18, 'lama_pelajaran' => 30, 'istirahat' => [], 'penutup' => 'apel', 'lama_penutup' => 15]);

        $this->assertCount(20, $baris);
    }

    /**
     * @param  array<string, mixed>  $isian
     * @param  list<array{string, string, string}>  $harapan
     */
    #[DataProvider('susunan')]
    public function test_a_guess_from_the_rows_arranges_the_same_rows_again(array $isian, array $harapan): void
    {
        $penyusun = app(PenyusunJamCepat::class);

        $tebakan = $penyusun->tebak(self::baris($harapan));

        $this->assertNotNull($tebakan);
        $this->assertSame(self::baris($harapan), $penyusun->susun($tebakan));
    }

    public function test_the_guess_reads_the_monday_pattern_in_any_order_and_with_seconds(): void
    {
        $baris = [
            ['jenis' => 'pelajaran', 'mulai' => '10:30:00', 'selesai' => '11:15:00'],
            ['jenis' => 'apel', 'mulai' => '13:30', 'selesai' => '13:45'],
            ['jenis' => 'upacara', 'mulai' => '07:00:00', 'selesai' => '08:00:00'],
            ['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => '08:45'],
            ['jenis' => 'pelajaran', 'mulai' => '08:45', 'selesai' => '09:30'],
            ['jenis' => 'pelajaran', 'mulai' => '09:30', 'selesai' => '10:15'],
            ['jenis' => 'istirahat', 'mulai' => '10:15', 'selesai' => '10:30'],
            ['jenis' => 'pelajaran', 'mulai' => '11:15', 'selesai' => '12:00'],
            ['jenis' => 'pelajaran', 'mulai' => '12:00', 'selesai' => '12:45'],
            ['jenis' => 'pelajaran', 'mulai' => '12:45', 'selesai' => '13:30'],
        ];

        $this->assertSame(
            ['mulai' => '07:00', 'pembuka' => 'upacara', 'lama_pembuka' => 60, 'jumlah_jam' => 7, 'lama_pelajaran' => 45, 'istirahat' => [['sesudah_jam' => 3, 'lama' => 15]], 'penutup' => 'apel', 'lama_penutup' => 15],
            app(PenyusunJamCepat::class)->tebak($baris),
        );
    }

    public function test_the_guess_without_opening_or_closing_fills_their_default_length(): void
    {
        $this->assertSame(
            ['mulai' => '07:30', 'pembuka' => 'tidak_ada', 'lama_pembuka' => 15, 'jumlah_jam' => 2, 'lama_pelajaran' => 35, 'istirahat' => [], 'penutup' => 'tidak_ada', 'lama_penutup' => 15],
            app(PenyusunJamCepat::class)->tebak(self::baris([['pelajaran', '07:30', '08:05'], ['pelajaran', '08:05', '08:40']])),
        );
    }

    /**
     * @return array<string, array{list<array<string, mixed>>}>
     */
    public static function susunanTakTerbaca(): array
    {
        return [
            'kosong' => [[]],
            'baris belum lengkap' => [[['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'], ['jenis' => 'pelajaran', 'mulai' => null, 'selesai' => null]]],
            'jam tidak valid' => [[['jenis' => 'pelajaran', 'mulai' => '7.00', 'selesai' => '07:45']]],
            'ada jeda' => [self::baris([['pelajaran', '07:00', '07:45'], ['pelajaran', '07:50', '08:35']])],
            'bertabrakan' => [self::baris([['pelajaran', '07:00', '07:45'], ['pelajaran', '07:40', '08:25']])],
            'lama jam pelajaran berbeda' => [self::baris([['pelajaran', '07:00', '07:45'], ['pelajaran', '07:45', '08:25']])],
            'ada jenis lainnya' => [self::baris([['pelajaran', '07:00', '07:45'], ['lainnya', '07:45', '08:00'], ['pelajaran', '08:00', '08:45']])],
            'upacara di akhir' => [self::baris([['pelajaran', '07:00', '07:45'], ['upacara', '07:45', '08:45']])],
            'apel di tengah' => [self::baris([['pelajaran', '07:00', '07:45'], ['apel', '07:45', '08:00'], ['pelajaran', '08:00', '08:45']])],
            'istirahat sebelum jam pertama' => [self::baris([['istirahat', '07:00', '07:15'], ['pelajaran', '07:15', '08:00']])],
            'istirahat sesudah jam terakhir' => [self::baris([['pelajaran', '07:00', '07:45'], ['istirahat', '07:45', '08:00']])],
            'dua istirahat berturut-turut' => [self::baris([['pelajaran', '07:00', '07:45'], ['istirahat', '07:45', '08:00'], ['istirahat', '08:00', '08:15'], ['pelajaran', '08:15', '09:00']])],
            'hanya apel' => [self::baris([['apel', '07:00', '07:15']])],
            'jenis tidak dikenal' => [self::baris([['doa', '07:00', '07:15'], ['pelajaran', '07:15', '08:00']])],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $baris
     */
    #[DataProvider('susunanTakTerbaca')]
    public function test_rows_that_quick_arrange_cannot_make_are_not_guessed(array $baris): void
    {
        $this->assertNull(app(PenyusunJamCepat::class)->tebak($baris));
    }

    public function test_the_default_is_eight_lessons_of_45_minutes_from_seven(): void
    {
        $this->assertSame(
            ['mulai' => '07:00', 'pembuka' => 'tidak_ada', 'lama_pembuka' => 15, 'jumlah_jam' => 8, 'lama_pelajaran' => 45, 'istirahat' => [['sesudah_jam' => 4, 'lama' => 15]], 'penutup' => 'tidak_ada', 'lama_penutup' => 15],
            app(PenyusunJamCepat::class)->bawaan(),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, list<string>>}>
     */
    public static function isianSalah(): array
    {
        $sah = ['mulai' => '07:00', 'pembuka' => 'tidak_ada', 'lama_pembuka' => 15, 'jumlah_jam' => 8, 'lama_pelajaran' => 45, 'istirahat' => [['sesudah_jam' => 4, 'lama' => 15]], 'penutup' => 'tidak_ada', 'lama_penutup' => 15];

        return [
            'jam mulai kosong' => [['mulai' => null] + $sah, ['mulai' => ['Isi jam mulai.']]],
            'jam mulai tidak valid' => [['mulai' => '7.00'] + $sah, ['mulai' => ['Jam mulai tidak valid. Pakai jam dan menit, misalnya 07:00.']]],
            'pembuka tidak dikenal' => [['pembuka' => 'doa'] + $sah, ['pembuka' => ['Pilih pembuka: tidak ada, upacara, atau apel.']]],
            'lama pembuka kosong' => [['pembuka' => 'upacara', 'lama_pembuka' => null] + $sah, ['lama_pembuka' => ['Isi lama pembuka, 5 sampai 240 menit.']]],
            'lama pembuka di bawah batas' => [['pembuka' => 'apel', 'lama_pembuka' => 4] + $sah, ['lama_pembuka' => ['Isi lama pembuka, 5 sampai 240 menit.']]],
            'lama pembuka di atas batas' => [['pembuka' => 'apel', 'lama_pembuka' => 241] + $sah, ['lama_pembuka' => ['Isi lama pembuka, 5 sampai 240 menit.']]],
            'jumlah jam nol' => [['jumlah_jam' => 0, 'istirahat' => []] + $sah, ['jumlah_jam' => ['Isi jumlah jam pelajaran, 1 sampai 20.']]],
            'jumlah jam di atas batas' => [['jumlah_jam' => 21] + $sah, ['jumlah_jam' => ['Isi jumlah jam pelajaran, 1 sampai 20.']]],
            'lama pelajaran di bawah batas' => [['lama_pelajaran' => 4] + $sah, ['lama_pelajaran' => ['Isi lama satu jam pelajaran, 5 sampai 240 menit.']]],
            'istirahat sesudah jam terakhir' => [['istirahat' => [['sesudah_jam' => 8, 'lama' => 15]]] + $sah, ['istirahat.0.sesudah_jam' => ['Istirahat harus di antara dua jam pelajaran. Pilih jam ke-1 sampai ke-7.']]],
            'istirahat sesudah jam ke-0' => [['istirahat' => [['sesudah_jam' => 0, 'lama' => 15]]] + $sah, ['istirahat.0.sesudah_jam' => ['Istirahat harus di antara dua jam pelajaran. Pilih jam ke-1 sampai ke-7.']]],
            'istirahat dengan satu jam pelajaran' => [['jumlah_jam' => 1, 'istirahat' => [['sesudah_jam' => 1, 'lama' => 15]]] + $sah, ['istirahat.0.sesudah_jam' => ['Istirahat butuh paling sedikit dua jam pelajaran. Hapus istirahat ini.']]],
            'dua istirahat di tempat yang sama' => [['istirahat' => [['sesudah_jam' => 4, 'lama' => 15], ['sesudah_jam' => 4, 'lama' => 10]]] + $sah, ['istirahat.1.sesudah_jam' => ['Sudah ada istirahat sesudah jam ke-4.']]],
            'lama istirahat kosong' => [['istirahat' => [['sesudah_jam' => 4, 'lama' => null]]] + $sah, ['istirahat.0.lama' => ['Isi lama istirahat, 5 sampai 240 menit.']]],
            'penutup tidak dikenal' => [['penutup' => 'upacara'] + $sah, ['penutup' => ['Pilih penutup: tidak ada atau apel.']]],
            'lama penutup kosong' => [['penutup' => 'apel', 'lama_penutup' => null] + $sah, ['lama_penutup' => ['Isi lama penutup, 5 sampai 240 menit.']]],
            'lebih dari 20 baris' => [['pembuka' => 'apel', 'jumlah_jam' => 19, 'istirahat' => [], 'penutup' => 'apel', 'mulai' => '06:00', 'lama_pelajaran' => 30] + $sah, ['jumlah_jam' => ['Paling banyak 20 baris jam; susunan ini 21 baris. Kurangi jumlah jam pelajaran atau istirahat.']]],
            'selesai lewat tengah malam' => [['mulai' => '23:15', 'jumlah_jam' => 1, 'istirahat' => []] + $sah, ['mulai' => ['Susunan ini selesai lewat tengah malam. Mulailah lebih pagi atau kurangi jam.']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $isian
     * @param  array<string, list<string>>  $galat
     */
    #[DataProvider('isianSalah')]
    public function test_a_wrong_entry_is_refused_on_its_field(array $isian, array $galat): void
    {
        try {
            app(PenyusunJamCepat::class)->susun($isian);
        } catch (ValidationException $exception) {
            $this->assertSame($galat, $exception->errors());

            return;
        }

        $this->fail('Isian salah tidak ditolak.');
    }

    /**
     * @return array<string, array{list<array<string, mixed>>, array{mulai: ?string, selesai: ?string}}>
     */
    public static function barisBerikutnya(): array
    {
        return [
            'belum ada baris' => [[], ['mulai' => '07:00', 'selesai' => '07:45']],
            'sesudah selesai paling akhir, apa pun urutannya' => [
                [
                    ['jenis' => 'apel', 'mulai' => '13:30:00', 'selesai' => '13:45:00'],
                    ['jenis' => 'pelajaran', 'mulai' => '07:00', 'selesai' => '07:45'],
                    ['jenis' => 'pelajaran', 'mulai' => null, 'selesai' => null],
                ],
                ['mulai' => '13:45', 'selesai' => '14:30'],
            ],
            'hanya baris yang belum lengkap' => [[['jenis' => 'pelajaran', 'mulai' => '08:00', 'selesai' => null]], ['mulai' => '07:00', 'selesai' => '07:45']],
            'tidak melewati tengah malam' => [[['jenis' => 'pelajaran', 'mulai' => '22:45', 'selesai' => '23:30']], ['mulai' => '23:30', 'selesai' => '23:59']],
            'satu menit sebelum tengah malam masih cukup' => [[['jenis' => 'pelajaran', 'mulai' => '22:13', 'selesai' => '23:58']], ['mulai' => '23:58', 'selesai' => '23:59']],
            'hari sudah penuh, jamnya dikosongkan' => [[['jenis' => 'pelajaran', 'mulai' => '23:14', 'selesai' => '23:59']], ['mulai' => null, 'selesai' => null]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $baris
     * @param  array{mulai: ?string, selesai: ?string}  $harapan
     */
    #[DataProvider('barisBerikutnya')]
    public function test_the_next_row_continues_after_the_latest_end(array $baris, array $harapan): void
    {
        $this->assertSame($harapan, app(PenyusunJamCepat::class)->jamBerikutnya($baris));
    }

    /**
     * @param  list<array{string, string, string}>  $baris
     * @return list<array{jenis: string, mulai: string, selesai: string}>
     */
    private static function baris(array $baris): array
    {
        return array_map(fn (array $isi): array => ['jenis' => $isi[0], 'mulai' => $isi[1], 'selesai' => $isi[2]], $baris);
    }
}
