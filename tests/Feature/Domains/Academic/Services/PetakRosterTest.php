<?php

namespace Tests\Feature\Domains\Academic\Services;

use App\Domains\Academic\Services\PetakRoster;
use Tests\TestCase;

/**
 * PetakRoster menyusun petak satu hari roster cetak tegak dari isi per
 * kolom rombel: kelompok mapel pilihan ditempatkan di kolom rombel
 * tingkatnya, dan sel Kegiatan yang sama digabung menjadi blok persegi.
 * Kolom 0–2 kelas X (tingkat 0), kolom 3–5 kelas XI (tingkat 1).
 */
class PetakRosterTest extends TestCase
{
    private const array TINGKAT_KOLOM = [0, 0, 0, 1, 1, 1];

    public function test_pelajaran_tampil_per_kolom_dan_pemisah_tetap_satu_baris(): void
    {
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            ['jenis' => 'pemisah', 'label' => 'Upacara', 'pukul' => '07.00–08.00'],
            $this->jam('I', [$this->sel(['D20']), $this->sel(['H17', 'H18']), $this->sel(), $this->sel(['A25']), $this->sel(['Q1']), $this->sel(['A8'])]),
        ]);

        $this->assertSame([
            ['jenis' => 'pemisah', 'label' => 'Upacara', 'pukul' => '07.00–08.00'],
            ['jenis' => 'jam', 'jam' => 'I', 'pukul' => '07.00–07.45', 'sel' => [
                $this->petak(0, 0, ['D20']),
                $this->petak(1, 0, ['H17', 'H18']),
                $this->petak(2, 0),
                $this->petak(3, 1, ['A25']),
                $this->petak(4, 1, ['Q1']),
                $this->petak(5, 1, ['A8']),
            ]],
        ], $hasil);
    }

    /**
     * Kelompok (urut nama, seperti diterima) mengisi kolom rombel tingkatnya
     * yang siswanya sedang di kelompok, dari kiri ke kanan.
     */
    public function test_kelompok_mengisi_kolom_rombel_moving_class_tingkatnya_dari_kiri(): void
    {
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            $this->jam('I', [$this->sel(['D20']), $this->sel(['C19']), $this->sel(['D21']), $this->sel(mc: true), $this->sel(mc: true), $this->sel(mc: true)], [1 => ['BIO 2 (25)', 'FIS (14)', 'JER 1 (2)']]),
        ]);

        $this->assertSame([
            $this->petak(0, 0, ['D20']),
            $this->petak(1, 0, ['C19']),
            $this->petak(2, 0, ['D21']),
            $this->petak(3, 1, kelompok: ['BIO 2 (25)'], mc: true),
            $this->petak(4, 1, kelompok: ['FIS (14)'], mc: true),
            $this->petak(5, 1, kelompok: ['JER 1 (2)'], mc: true),
        ], $hasil[0]['sel'] ?? null);
    }

    /**
     * Kelompok lebih banyak dari kolomnya dibagi bergiliran: satu sel
     * memuat lebih dari satu kelompok. Rombel yang siswanya tidak di
     * kelompok tidak ikut menampung.
     */
    public function test_kelompok_lebih_banyak_dari_kolom_dibagi_bergiliran(): void
    {
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            $this->jam('I', [$this->sel(), $this->sel(), $this->sel(), $this->sel(mc: true), $this->sel(mc: true), $this->sel(['D20'])], [1 => ['K1 (1)', 'K2 (2)', 'K3 (3)', 'K4 (4)', 'K5 (5)']]),
        ]);

        $this->assertSame([
            $this->petak(3, 1, kelompok: ['K1 (1)', 'K3 (3)', 'K5 (5)'], mc: true),
            $this->petak(4, 1, kelompok: ['K2 (2)', 'K4 (4)'], mc: true),
            $this->petak(5, 1, ['D20']),
        ], array_slice($hasil[0]['sel'] ?? [], 3));
    }

    /**
     * Tanpa rombel yang siswanya di kelompok (misalnya kelompok tanpa
     * anggota), kelompok ditempatkan di semua kolom tingkat itu; rombel
     * yang punya pelajaran sendiri menampilkan keduanya.
     */
    public function test_tanpa_kolom_moving_class_kelompok_memakai_semua_kolom_tingkatnya(): void
    {
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            $this->jam('I', [$this->sel(), $this->sel(), $this->sel(), $this->sel(['B5']), $this->sel(), $this->sel()], [1 => ['K1 (1)', 'K2 (2)']]),
        ]);

        $this->assertSame([
            $this->petak(3, 1, ['B5'], ['K1 (1)']),
            $this->petak(4, 1, kelompok: ['K2 (2)']),
            $this->petak(5, 1),
        ], array_slice($hasil[0]['sel'] ?? [], 3));
    }

    /**
     * Kelompok tidak ditempatkan di kolom Kegiatan, supaya blok Kegiatan
     * tetap utuh dan kodenya tercetak.
     */
    public function test_kelompok_tidak_ditempatkan_di_kolom_kegiatan(): void
    {
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            $this->jam('I', [$this->sel(), $this->sel(), $this->sel(), $this->sel(kegiatan: 'P5'), $this->sel(), $this->sel(['B5'])], [1 => ['K1 (1)', 'K2 (2)']]),
        ]);

        $this->assertSame([
            $this->petak(3, 1, kegiatan: 'P5'),
            $this->petak(4, 1, kelompok: ['K1 (1)']),
            $this->petak(5, 1, ['B5'], ['K2 (2)']),
        ], array_slice($hasil[0]['sel'] ?? [], 3));
    }

    /**
     * Kalau semua kolom tingkat itu Kegiatan, kelompok tetap ditempatkan;
     * selnya membawa kode Kegiatan dan kelompok, dan tidak digabung.
     */
    public function test_kelompok_di_tingkat_yang_semua_kolomnya_kegiatan_tetap_tampil_bersama_kodenya(): void
    {
        $p5 = $this->sel(kegiatan: 'P5');
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            $this->jam('I', [$this->sel(), $this->sel(), $this->sel(), $p5, $p5, $p5], [1 => ['K1 (1)']]),
        ]);

        $this->assertSame([
            $this->petak(3, 1, kelompok: ['K1 (1)'], kegiatan: 'P5'),
            $this->petak(4, 1, kegiatan: 'P5', lebar: 2),
        ], array_slice($hasil[0]['sel'] ?? [], 3));
    }

    /**
     * Kolom moving class yang tidak kebagian kelompok tetap ditandai mc.
     */
    public function test_kolom_moving_class_tanpa_kelompok_tetap_ditandai(): void
    {
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            $this->jam('I', [$this->sel(), $this->sel(), $this->sel(), $this->sel(mc: true), $this->sel(mc: true), $this->sel(mc: true)], [1 => ['K1 (1)', 'K2 (2)']]),
        ]);

        $this->assertSame($this->petak(5, 1, mc: true), $hasil[0]['sel'][5] ?? null);
    }

    /**
     * Kegiatan yang sama di kolom bersebelahan satu tingkat dan di jam
     * berurutan menjadi satu blok; blok tidak melintasi tingkat dan tidak
     * melintasi baris pemisah.
     */
    public function test_kegiatan_sama_digabung_per_tingkat_tanpa_melintasi_pemisah(): void
    {
        $p5 = $this->sel(kegiatan: 'V');
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            $this->jam('I', [$p5, $p5, $p5, $p5, $p5, $this->sel(['D20'])]),
            $this->jam('II', [$p5, $p5, $p5, $this->sel(['B5']), $this->sel(['C9']), $this->sel(['D20'])]),
            ['jenis' => 'pemisah', 'label' => 'Istirahat', 'pukul' => '10.15–10.30'],
            $this->jam('III', [$p5, $p5, $p5, $this->sel(['B5']), $this->sel(['C9']), $this->sel(['E11'])]),
            $this->jam('IV', [$p5, $p5, $p5, $this->sel(['J3']), $this->sel(['C9']), $this->sel(['E11'])]),
        ]);

        $this->assertSame([
            $this->petak(0, 0, kegiatan: 'V', lebar: 3, tinggi: 2),
            $this->petak(3, 1, kegiatan: 'V', lebar: 2),
            $this->petak(5, 1, ['D20']),
        ], $hasil[0]['sel'] ?? null);
        $this->assertSame([$this->petak(3, 1, ['B5']), $this->petak(4, 1, ['C9']), $this->petak(5, 1, ['D20'])], $hasil[1]['sel'] ?? null);
        $this->assertSame($this->petak(0, 0, kegiatan: 'V', lebar: 3, tinggi: 2), $hasil[3]['sel'][0] ?? null);
        $this->assertSame([$this->petak(3, 1, ['J3']), $this->petak(4, 1, ['C9']), $this->petak(5, 1, ['E11'])], $hasil[4]['sel'] ?? null);
    }

    /**
     * Gabungan menurun hanya untuk rentang kolom yang persis sama: bentuk L
     * menjadi dua persegi. Kegiatan berbeda tidak digabung.
     */
    public function test_bentuk_l_menjadi_dua_persegi_dan_kegiatan_berbeda_tidak_digabung(): void
    {
        $hasil = app(PetakRoster::class)->hari(self::TINGKAT_KOLOM, [
            $this->jam('I', [$this->sel(kegiatan: 'V'), $this->sel(kegiatan: 'V'), $this->sel(kegiatan: 'V'), $this->sel(kegiatan: 'V'), $this->sel(kegiatan: 'W'), $this->sel()]),
            $this->jam('II', [$this->sel(kegiatan: 'V'), $this->sel(['B5']), $this->sel(['C9']), $this->sel(kegiatan: 'V'), $this->sel(kegiatan: 'W'), $this->sel()]),
        ]);

        $this->assertSame([
            $this->petak(0, 0, kegiatan: 'V', lebar: 3),
            $this->petak(3, 1, kegiatan: 'V', tinggi: 2),
            $this->petak(4, 1, kegiatan: 'W', tinggi: 2),
            $this->petak(5, 1),
        ], $hasil[0]['sel'] ?? null);
        $this->assertSame([
            $this->petak(0, 0, kegiatan: 'V'),
            $this->petak(1, 0, ['B5']),
            $this->petak(2, 0, ['C9']),
            $this->petak(5, 1),
        ], $hasil[1]['sel'] ?? null);
    }

    public function test_kode_huruf_berurutan_seperti_kolom_lembar_kerja(): void
    {
        $this->assertSame(
            ['A', 'B', 'Z', 'AA', 'AZ', 'BA', 'ZZ', 'AAA'],
            array_map(PetakRoster::huruf(...), [1, 2, 26, 27, 52, 53, 702, 703]),
        );
    }

    /**
     * @param  list<string>  $pelajaran
     * @return array{pelajaran: list<string>, kegiatan: ?string, mc: bool}
     */
    private function sel(array $pelajaran = [], ?string $kegiatan = null, bool $mc = false): array
    {
        return ['pelajaran' => $pelajaran, 'kegiatan' => $kegiatan, 'mc' => $mc];
    }

    /**
     * @param  list<array{pelajaran: list<string>, kegiatan: ?string, mc: bool}>  $sel
     * @param  array<int, list<string>>  $kelompok
     * @return array{jenis: 'jam', jam: string, pukul: string, sel: list<array{pelajaran: list<string>, kegiatan: ?string, mc: bool}>, kelompok: array<int, list<string>>}
     */
    private function jam(string $jam, array $sel, array $kelompok = []): array
    {
        return ['jenis' => 'jam', 'jam' => $jam, 'pukul' => '07.00–07.45', 'sel' => $sel, 'kelompok' => $kelompok];
    }

    /**
     * @param  list<string>  $pelajaran
     * @param  list<string>  $kelompok
     * @return array{kolom: int, lebar: int, tinggi: int, tingkat: int, pelajaran: list<string>, kelompok: list<string>, mc: bool, kegiatan: ?string}
     */
    private function petak(int $kolom, int $tingkat, array $pelajaran = [], array $kelompok = [], bool $mc = false, ?string $kegiatan = null, int $lebar = 1, int $tinggi = 1): array
    {
        return ['kolom' => $kolom, 'lebar' => $lebar, 'tinggi' => $tinggi, 'tingkat' => $tingkat, 'pelajaran' => $pelajaran, 'kelompok' => $kelompok, 'mc' => $mc, 'kegiatan' => $kegiatan];
    }
}
