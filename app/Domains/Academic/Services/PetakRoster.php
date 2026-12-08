<?php

namespace App\Domains\Academic\Services;

/**
 * Petak satu hari roster cetak tegak, dari isi per kolom rombel
 * (DokumenRoster). Murni, tanpa query.
 *
 * - Kelompok mapel pilihan sebuah tingkat (urut nama, seperti diterima)
 *   ditempatkan di kolom rombel tingkat itu yang siswanya sedang di
 *   kelompok (mc), dari kiri ke kanan; kalau kelompok lebih banyak dari
 *   kolomnya, dibagi bergiliran sehingga satu sel memuat beberapa
 *   kelompok. Tanpa kolom mc, semua kolom tingkat itu dipakai. Rombel yang
 *   punya pelajaran sendiri menampilkan keduanya. Kolom Kegiatan tidak
 *   dipakai, kecuali semua kolom tingkat itu Kegiatan; sel seperti itu
 *   membawa kode Kegiatan dan kelompok, dan tidak digabung.
 * - Sel Kegiatan (sel yang isinya hanya satu mapel berjenis Kegiatan, tanpa
 *   kelompok) digabung: lebih dulu mendatar, kolom bersebelahan dalam satu
 *   tingkat dengan kode yang sama; lalu menurun, jam berurutan yang rentang
 *   kolomnya persis sama, tanpa melintasi baris pemisah. Bentuk yang bukan
 *   persegi menjadi beberapa persegi. Sel yang tertutup blok tidak
 *   dikeluarkan; sel pertama blok membawa lebar (kolom) dan tingginya
 *   (baris).
 *
 * @phpstan-type SelMasuk array{pelajaran: list<string>, kegiatan: ?string, mc: bool}
 * @phpstan-type BarisMasuk array{jenis: 'pemisah', label: string, pukul: string}|array{jenis: 'jam', jam: string, pukul: string, sel: list<SelMasuk>, kelompok: array<int, list<string>>}
 * @phpstan-type SelPetak array{kolom: int, lebar: int, tinggi: int, tingkat: int, pelajaran: list<string>, kelompok: list<string>, mc: bool, kegiatan: ?string}
 * @phpstan-type BarisPetak array{jenis: 'pemisah', label: string, pukul: string}|array{jenis: 'jam', jam: string, pukul: string, sel: list<SelPetak>}
 */
final class PetakRoster
{
    /**
     * @param  list<int>  $tingkatKolom  nomor tingkat (urut kolom tingkat di cetak) untuk setiap kolom rombel
     * @param  list<BarisMasuk>  $baris  sel urut kolom; kelompok per nomor tingkat
     * @return list<BarisPetak>
     */
    public function hari(array $tingkatKolom, array $baris): array
    {
        /** @var array<int, list<SelPetak>> $petak */
        $petak = [];

        foreach ($baris as $r => $satu) {
            if ($satu['jenis'] === 'jam') {
                $petak[$r] = $this->tempatkanKelompok($tingkatKolom, $satu['sel'], $satu['kelompok']);
            }
        }

        [$blok, $tertutup] = $this->gabungKegiatan($tingkatKolom, $petak);

        foreach ($blok as $r => $perKolom) {
            foreach ($perKolom as $kolom => [$lebar, $tinggi]) {
                $petak[$r][$kolom]['lebar'] = $lebar;
                $petak[$r][$kolom]['tinggi'] = $tinggi;
            }
        }

        $hasil = [];

        foreach ($baris as $r => $satu) {
            if ($satu['jenis'] === 'pemisah') {
                $hasil[] = $satu;

                continue;
            }

            $hasil[] = [
                'jenis' => 'jam',
                'jam' => $satu['jam'],
                'pukul' => $satu['pukul'],
                'sel' => array_values(array_filter($petak[$r], fn (array $sel): bool => ! isset($tertutup[$r][$sel['kolom']]))),
            ];
        }

        return $hasil;
    }

    /**
     * Kode huruf berurutan seperti nama kolom lembar kerja: 1 = A, 26 = Z,
     * 27 = AA.
     */
    public static function huruf(int $nomor): string
    {
        $huruf = '';

        while ($nomor > 0) {
            $sisa = ($nomor - 1) % 26;
            $huruf = chr(65 + $sisa).$huruf;
            $nomor = intdiv($nomor - 1, 26);
        }

        return $huruf;
    }

    /**
     * @param  list<int>  $tingkatKolom
     * @param  list<SelMasuk>  $sel
     * @param  array<int, list<string>>  $kelompok
     * @return list<SelPetak>
     */
    private function tempatkanKelompok(array $tingkatKolom, array $sel, array $kelompok): array
    {
        $petak = [];

        foreach ($sel as $kolom => $satu) {
            $petak[] = [
                'kolom' => $kolom,
                'lebar' => 1,
                'tinggi' => 1,
                'tingkat' => $tingkatKolom[$kolom],
                'pelajaran' => $satu['pelajaran'],
                'kelompok' => [],
                'mc' => $satu['mc'],
                'kegiatan' => $satu['kegiatan'],
            ];
        }

        foreach ($kelompok as $tingkat => $daftar) {
            $kolomTingkat = array_keys(array_filter($tingkatKolom, fn (int $nomor): bool => $nomor === $tingkat));
            $kolomBukanKegiatan = array_values(array_filter($kolomTingkat, fn (int $kolom): bool => $petak[$kolom]['kegiatan'] === null));

            if ($kolomBukanKegiatan !== []) {
                $kolomTingkat = $kolomBukanKegiatan;
            }

            $kolomMc = array_values(array_filter($kolomTingkat, fn (int $kolom): bool => $petak[$kolom]['mc']));
            $tujuan = $kolomMc === [] ? $kolomTingkat : $kolomMc;

            if ($tujuan === []) {
                continue;
            }

            foreach ($daftar as $urutan => $label) {
                $petak[$tujuan[$urutan % count($tujuan)]]['kelompok'][] = $label;
            }
        }

        return $petak;
    }

    /**
     * Blok Kegiatan: lebar dan tinggi per sel pertama blok, dan sel yang
     * tertutup blok.
     *
     * @param  list<int>  $tingkatKolom
     * @param  array<int, list<SelPetak>>  $petak  nomor baris => sel; baris pemisah tidak ada
     * @return array{0: array<int, array<int, array{0: int, 1: int}>>, 1: array<int, array<int, true>>} nomor baris => kolom => [lebar, tinggi], dan nomor baris => kolom tertutup
     */
    private function gabungKegiatan(array $tingkatKolom, array $petak): array
    {
        $blok = [];
        $tertutup = [];

        foreach ($petak as $r => $sel) {
            foreach (array_keys($sel) as $kolom) {
                $kode = $this->kegiatan($petak[$r][$kolom]);

                if ($kode === null || isset($tertutup[$r][$kolom])) {
                    continue;
                }

                $akhir = $this->ujungRentang($tingkatKolom, $petak[$r], $kolom, $kode, $tertutup[$r] ?? []);
                $bawah = $r;

                while (isset($petak[$bawah + 1])
                    && $this->awalRentang($tingkatKolom, $petak[$bawah + 1], $kolom, $kode) === $kolom
                    && $this->ujungRentang($tingkatKolom, $petak[$bawah + 1], $kolom, $kode, $tertutup[$bawah + 1] ?? []) === $akhir) {
                    $bawah++;
                }

                $blok[$r][$kolom] = [$akhir - $kolom + 1, $bawah - $r + 1];

                for ($baris = $r; $baris <= $bawah; $baris++) {
                    for ($k = $kolom; $k <= $akhir; $k++) {
                        if ($baris !== $r || $k !== $kolom) {
                            $tertutup[$baris][$k] = true;
                        }
                    }
                }
            }
        }

        return [$blok, $tertutup];
    }

    /**
     * Kode Kegiatan sel itu kalau sel boleh digabung, null kalau tidak.
     *
     * @param  SelPetak  $sel
     */
    private function kegiatan(array $sel): ?string
    {
        return $sel['kelompok'] === [] ? $sel['kegiatan'] : null;
    }

    /**
     * Kolom terakhir rentang Kegiatan $kode yang mulai di $kolom, dalam
     * satu tingkat; -1 kalau sel $kolom sendiri bukan Kegiatan itu.
     *
     * @param  list<int>  $tingkatKolom
     * @param  list<SelPetak>  $sel
     * @param  array<int, true>  $tertutup
     */
    private function ujungRentang(array $tingkatKolom, array $sel, int $kolom, string $kode, array $tertutup): int
    {
        if ($this->kegiatan($sel[$kolom]) !== $kode || isset($tertutup[$kolom])) {
            return -1;
        }

        $akhir = $kolom;

        while (isset($sel[$akhir + 1])
            && $tingkatKolom[$akhir + 1] === $tingkatKolom[$kolom]
            && $this->kegiatan($sel[$akhir + 1]) === $kode
            && ! isset($tertutup[$akhir + 1])) {
            $akhir++;
        }

        return $akhir;
    }

    /**
     * Kolom pertama rentang Kegiatan $kode yang memuat $kolom, dalam satu
     * tingkat.
     *
     * @param  list<int>  $tingkatKolom
     * @param  list<SelPetak>  $sel
     */
    private function awalRentang(array $tingkatKolom, array $sel, int $kolom, string $kode): int
    {
        $awal = $kolom;

        while ($awal > 0
            && $tingkatKolom[$awal - 1] === $tingkatKolom[$kolom]
            && $this->kegiatan($sel[$awal - 1]) === $kode) {
            $awal--;
        }

        return $awal;
    }
}
