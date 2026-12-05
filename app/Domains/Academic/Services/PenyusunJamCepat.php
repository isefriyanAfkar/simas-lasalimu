<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\JenisSlotJam;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * Quick arrange (Susun cepat) for a lesson time pattern: turns a few
 * answers (start, opening, number and length of lessons, breaks, closing)
 * into the rows of the pattern, and reads existing rows back into those
 * answers when they were made that way. Writes nothing: the rows go into
 * the form and are saved, as always, through PolaJamService.
 *
 * The answers (isian):
 * - mulai: "HH:MM", when the first row starts
 * - pembuka: tidak_ada, upacara or apel, with lama_pembuka in minutes
 * - jumlah_jam lessons of lama_pelajaran minutes each
 * - istirahat: a list of {sesudah_jam, lama}, a break after lesson number
 *   sesudah_jam (between two lessons, at most one per place)
 * - penutup: tidak_ada or apel, with lama_penutup in minutes
 *
 * Every length is 5 to 240 minutes; a length of an opening or closing that
 * is not used is ignored. The rows follow one another without gaps, at
 * most PolaJamService::SLOT_MAKS of them, and end by 23.59. A refusal is a
 * ValidationException keyed to the answer that is wrong.
 */
final class PenyusunJamCepat
{
    public const string MULAI_BAWAAN = '07:00';

    public const int LAMA_PELAJARAN_BAWAAN = 45;

    public const string TIDAK_ADA = 'tidak_ada';

    private const int LAMA_BAWAAN = 15;

    private const int JUMLAH_JAM_BAWAAN = 8;

    private const int ISTIRAHAT_BAWAAN_SESUDAH = 4;

    private const int LAMA_MIN = 5;

    private const int LAMA_MAKS = 240;

    private const int AKHIR_HARI = 23 * 60 + 59;

    private const string POLA_JAM = '/^([01]\d|2[0-3]):([0-5]\d)(:\d\d)?\z/';

    /**
     * @return array<string, string>
     */
    public static function opsiPembuka(): array
    {
        return [self::TIDAK_ADA => 'Tidak ada', JenisSlotJam::Upacara->value => 'Upacara', JenisSlotJam::Apel->value => 'Apel'];
    }

    /**
     * @return array<string, string>
     */
    public static function opsiPenutup(): array
    {
        return [self::TIDAK_ADA => 'Tidak ada', JenisSlotJam::Apel->value => 'Apel'];
    }

    /**
     * The answers used when the current rows cannot be read: from 07.00,
     * eight lessons of 45 minutes with a 15-minute break after the fourth.
     *
     * @return array{mulai: string, pembuka: string, lama_pembuka: int, jumlah_jam: int, lama_pelajaran: int, istirahat: list<array{sesudah_jam: int, lama: int}>, penutup: string, lama_penutup: int}
     */
    public function bawaan(): array
    {
        return [
            'mulai' => self::MULAI_BAWAAN,
            'pembuka' => self::TIDAK_ADA,
            'lama_pembuka' => self::LAMA_BAWAAN,
            'jumlah_jam' => self::JUMLAH_JAM_BAWAAN,
            'lama_pelajaran' => self::LAMA_PELAJARAN_BAWAAN,
            'istirahat' => [['sesudah_jam' => self::ISTIRAHAT_BAWAAN_SESUDAH, 'lama' => self::LAMA_BAWAAN]],
            'penutup' => self::TIDAK_ADA,
            'lama_penutup' => self::LAMA_BAWAAN,
        ];
    }

    /**
     * The rows, in order, times as "HH:MM".
     *
     * @param  array<string, mixed>  $isian
     * @return list<array{jenis: string, mulai: string, selesai: string}>
     *
     * @throws ValidationException
     */
    public function susun(array $isian): array
    {
        $acara = [JenisSlotJam::Upacara->value, JenisSlotJam::Apel->value];
        $adaPembuka = in_array($isian['pembuka'] ?? null, $acara, true);
        $adaPenutup = ($isian['penutup'] ?? null) === JenisSlotJam::Apel->value;
        $lama = ['bail', 'required', 'integer', 'between:'.self::LAMA_MIN.','.self::LAMA_MAKS];

        $validator = Validator::make($isian, [
            'mulai' => ['bail', 'required', 'string', 'regex:'.self::POLA_JAM],
            'pembuka' => ['required', Rule::in(array_keys(self::opsiPembuka()))],
            'lama_pembuka' => $adaPembuka ? $lama : [],
            'jumlah_jam' => ['bail', 'required', 'integer', 'between:1,'.PolaJamService::SLOT_MAKS],
            'lama_pelajaran' => $lama,
            'istirahat' => ['nullable', 'array'],
            'istirahat.*' => ['array'],
            'istirahat.*.sesudah_jam' => ['bail', 'required', 'integer'],
            'istirahat.*.lama' => $lama,
            'penutup' => ['required', Rule::in(array_keys(self::opsiPenutup()))],
            'lama_penutup' => $adaPenutup ? $lama : [],
        ], [
            'mulai.required' => 'Isi jam mulai.',
            'mulai.*' => 'Jam mulai tidak valid. Pakai jam dan menit, misalnya 07:00.',
            'pembuka.*' => 'Pilih pembuka: tidak ada, upacara, atau apel.',
            'lama_pembuka.*' => 'Isi lama pembuka, '.self::LAMA_MIN.' sampai '.self::LAMA_MAKS.' menit.',
            'jumlah_jam.*' => 'Isi jumlah jam pelajaran, 1 sampai '.PolaJamService::SLOT_MAKS.'.',
            'lama_pelajaran.*' => 'Isi lama satu jam pelajaran, '.self::LAMA_MIN.' sampai '.self::LAMA_MAKS.' menit.',
            'istirahat.array' => 'Isian istirahat tidak dikenal.',
            'istirahat.*.array' => 'Isian istirahat tidak dikenal.',
            'istirahat.*.sesudah_jam.*' => 'Isi sesudah jam ke berapa istirahat ini.',
            'istirahat.*.lama.*' => 'Isi lama istirahat, '.self::LAMA_MIN.' sampai '.self::LAMA_MAKS.' menit.',
            'penutup.*' => 'Pilih penutup: tidak ada atau apel.',
            'lama_penutup.*' => 'Isi lama penutup, '.self::LAMA_MIN.' sampai '.self::LAMA_MAKS.' menit.',
        ]);

        $baris = [];

        $validator->after(function (ValidatorInstance $validator) use ($isian, $adaPembuka, $adaPenutup, &$baris): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $istirahat = $this->periksaIstirahat($validator, (int) $isian['jumlah_jam'], $isian['istirahat'] ?? []);

            if ($istirahat === null) {
                return;
            }

            $baris = $this->rakit(
                (int) self::menit($isian['mulai']),
                $adaPembuka ? [(string) $isian['pembuka'], (int) $isian['lama_pembuka']] : null,
                (int) $isian['jumlah_jam'],
                (int) $isian['lama_pelajaran'],
                $istirahat,
                $adaPenutup ? (int) $isian['lama_penutup'] : null,
            );

            if (count($baris) > PolaJamService::SLOT_MAKS) {
                $validator->errors()->add('jumlah_jam', 'Paling banyak '.PolaJamService::SLOT_MAKS.' baris jam; susunan ini '.count($baris).' baris. Kurangi jumlah jam pelajaran atau istirahat.');
            } elseif ($baris[array_key_last($baris)]['selesai'] > self::AKHIR_HARI) {
                $validator->errors()->add('mulai', 'Susunan ini selesai lewat tengah malam. Mulailah lebih pagi atau kurangi jam.');
            }
        });

        $validator->validate();

        return array_map(fn (array $isi): array => [
            'jenis' => $isi['jenis'],
            'mulai' => self::jam($isi['mulai']),
            'selesai' => self::jam($isi['selesai']),
        ], $baris);
    }

    /**
     * The answers that arrange exactly these rows (in any order, times with
     * or without seconds), or null when quick arrange cannot make them: a
     * row is incomplete, rows leave a gap or overlap, lessons differ in
     * length, a row is of kind Lainnya, an opening is not first, a closing
     * is not an apel at the end, or a break is not between two lessons.
     *
     * @param  array<int|string, array<string, mixed>>  $baris
     * @return array{mulai: string, pembuka: string, lama_pembuka: int, jumlah_jam: int, lama_pelajaran: int, istirahat: list<array{sesudah_jam: int, lama: int}>, penutup: string, lama_penutup: int}|null
     */
    public function tebak(array $baris): ?array
    {
        $urut = $this->barisUrut($baris);

        if ($urut === null || $urut === []) {
            return null;
        }

        $isian = $this->bawaan();
        $isian['mulai'] = self::jam($urut[0]['mulai']);
        $isian['istirahat'] = [];
        $sisa = $urut;

        if (in_array($sisa[0]['jenis'], [JenisSlotJam::Upacara->value, JenisSlotJam::Apel->value], true)) {
            $pembuka = array_shift($sisa);
            $isian['pembuka'] = $pembuka['jenis'];
            $isian['lama_pembuka'] = $pembuka['selesai'] - $pembuka['mulai'];
        }

        if ($sisa !== [] && $sisa[array_key_last($sisa)]['jenis'] === JenisSlotJam::Apel->value) {
            $penutup = array_pop($sisa);
            $isian['penutup'] = JenisSlotJam::Apel->value;
            $isian['lama_penutup'] = $penutup['selesai'] - $penutup['mulai'];
        }

        $jumlahJam = 0;
        $lamaPelajaran = null;

        foreach ($sisa as $isi) {
            $lama = $isi['selesai'] - $isi['mulai'];

            if ($isi['jenis'] === JenisSlotJam::Pelajaran->value) {
                $jumlahJam++;
                $lamaPelajaran ??= $lama;
            } elseif ($isi['jenis'] === JenisSlotJam::Istirahat->value) {
                $isian['istirahat'][] = ['sesudah_jam' => $jumlahJam, 'lama' => $lama];
            } else {
                return null;
            }
        }

        if ($lamaPelajaran === null) {
            return null;
        }

        $isian['jumlah_jam'] = $jumlahJam;
        $isian['lama_pelajaran'] = $lamaPelajaran;

        try {
            $susunan = $this->susun($isian);
        } catch (ValidationException) {
            return null;
        }

        $asli = array_map(fn (array $isi): array => ['jenis' => $isi['jenis'], 'mulai' => self::jam($isi['mulai']), 'selesai' => self::jam($isi['selesai'])], $urut);

        return $susunan === $asli ? $isian : null;
    }

    /**
     * Letak baris baru: mulai dari jam selesai paling akhir di antara baris
     * yang lengkap, selama LAMA_PELAJARAN_BAWAAN menit (dipotong di 23.59);
     * mulai MULAI_BAWAAN kalau belum ada baris yang punya jam selesai. Kalau
     * baris terakhir sudah selesai 23.59, tidak ada menit tersisa: jamnya
     * dikosongkan untuk diisi sendiri.
     *
     * @param  array<int|string, array<string, mixed>>  $baris
     * @return array{mulai: ?string, selesai: ?string}
     */
    public function jamBerikutnya(array $baris): array
    {
        $terakhir = null;

        foreach ($baris as $isi) {
            $selesai = self::menit($isi['selesai'] ?? null);

            if ($selesai !== null && ($terakhir === null || $selesai > $terakhir)) {
                $terakhir = $selesai;
            }
        }

        $mulai = $terakhir ?? (int) self::menit(self::MULAI_BAWAAN);

        if ($mulai >= self::AKHIR_HARI) {
            return ['mulai' => null, 'selesai' => null];
        }

        return ['mulai' => self::jam($mulai), 'selesai' => self::jam(min($mulai + self::LAMA_PELAJARAN_BAWAAN, self::AKHIR_HARI))];
    }

    /**
     * Each break between two lessons, one per place, in order of place;
     * null when a break is misplaced (the reason is added to $validator).
     *
     * @param  array<int|string, array{sesudah_jam: int|string, lama: int|string}>  $istirahat
     * @return array<int, int>|null lesson number => length
     */
    private function periksaIstirahat(ValidatorInstance $validator, int $jumlahJam, array $istirahat): ?array
    {
        $hasil = [];
        $salah = false;

        foreach ($istirahat as $kunci => $isi) {
            $sesudah = (int) $isi['sesudah_jam'];
            $pesan = match (true) {
                $jumlahJam < 2 => 'Istirahat butuh paling sedikit dua jam pelajaran. Hapus istirahat ini.',
                $sesudah < 1 || $sesudah > $jumlahJam - 1 => 'Istirahat harus di antara dua jam pelajaran. Pilih jam ke-1 sampai ke-'.($jumlahJam - 1).'.',
                isset($hasil[$sesudah]) => "Sudah ada istirahat sesudah jam ke-{$sesudah}.",
                default => null,
            };

            if ($pesan === null) {
                $hasil[$sesudah] = (int) $isi['lama'];
            } else {
                $validator->errors()->add("istirahat.{$kunci}.sesudah_jam", $pesan);
                $salah = true;
            }
        }

        ksort($hasil);

        return $salah ? null : $hasil;
    }

    /**
     * @param  array{string, int}|null  $pembuka  jenis and length
     * @param  array<int, int>  $istirahat  lesson number => length
     * @return non-empty-list<array{jenis: string, mulai: int, selesai: int}> times in minutes
     */
    private function rakit(int $mulai, ?array $pembuka, int $jumlahJam, int $lamaPelajaran, array $istirahat, ?int $lamaPenutup): array
    {
        $baris = [];
        $tambah = function (string $jenis, int $lama) use (&$baris, &$mulai): void {
            $baris[] = ['jenis' => $jenis, 'mulai' => $mulai, 'selesai' => $mulai + $lama];
            $mulai += $lama;
        };

        if ($pembuka !== null) {
            $tambah($pembuka[0], $pembuka[1]);
        }

        for ($jamKe = 1; $jamKe <= $jumlahJam; $jamKe++) {
            $tambah(JenisSlotJam::Pelajaran->value, $lamaPelajaran);

            if (isset($istirahat[$jamKe])) {
                $tambah(JenisSlotJam::Istirahat->value, $istirahat[$jamKe]);
            }
        }

        if ($lamaPenutup !== null) {
            $tambah(JenisSlotJam::Apel->value, $lamaPenutup);
        }

        return $baris;
    }

    /**
     * The rows in order of start, times in minutes, or null when a row is
     * incomplete, of an unknown kind, does not end after it starts, or
     * does not start where the one before it ends.
     *
     * @param  array<int|string, array<string, mixed>>  $baris
     * @return list<array{jenis: string, mulai: int, selesai: int}>|null
     */
    private function barisUrut(array $baris): ?array
    {
        $urut = [];

        foreach ($baris as $isi) {
            $jenis = JenisSlotJam::tryFrom(is_string($isi['jenis'] ?? null) ? $isi['jenis'] : '');
            $mulai = self::menit($isi['mulai'] ?? null);
            $selesai = self::menit($isi['selesai'] ?? null);

            if ($jenis === null || $mulai === null || $selesai === null || $selesai <= $mulai) {
                return null;
            }

            $urut[] = ['jenis' => $jenis->value, 'mulai' => $mulai, 'selesai' => $selesai];
        }

        usort($urut, fn (array $a, array $b): int => $a['mulai'] <=> $b['mulai']);

        foreach ($urut as $indeks => $isi) {
            if ($indeks > 0 && $isi['mulai'] !== $urut[$indeks - 1]['selesai']) {
                return null;
            }
        }

        return $urut;
    }

    private static function menit(mixed $jam): ?int
    {
        if (! is_string($jam) || preg_match(self::POLA_JAM, $jam, $bagian) !== 1) {
            return null;
        }

        return (int) $bagian[1] * 60 + (int) $bagian[2];
    }

    private static function jam(int $menit): string
    {
        return sprintf('%02d:%02d', intdiv($menit, 60), $menit % 60);
    }
}
