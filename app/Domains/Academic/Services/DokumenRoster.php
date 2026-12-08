<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Isi cetak satu versi roster, tanpa HTML (IsiCetakRoster), untuk
 * PdfRoster.
 *
 * - Kop dari Pengaturan Sekolah: logo instansi di kiri, logo sekolah di
 *   kanan (path di disk public, hanya kalau filenya ada), baris kop, nama
 *   sekolah, dan alamat dengan NPSN.
 * - Hari dan jam dari JamPelajaran::mingguanPada pada
 *   RosterService::tanggalAcuanVersi; slot bukan pelajaran (upacara,
 *   istirahat) menjadi baris pemisah.
 * - Kolom dari RosterService::kolomKisi: rombel per tingkat, lalu kolom
 *   Pilihan kalau tingkat itu punya kelompok mapel pilihan.
 * - Sel: "MTK 3" (kode mapel dan nomor guru, yaitu ptk.kode) atau
 *   "PJOK 1·7" (nama kelompok dan nomor guru); sel rombel kosong yang
 *   siswanya sedang di kelompok ditandai moving class.
 * - Legenda: mapel dan guru yang dipakai versi itu, urut kode.
 * - Cetak tegak (satu tabel seminggu): kolom rombel per tingkat tanpa
 *   kolom Pilihan, jam ke- dalam angka Romawi, pemisah dengan label dan
 *   pukul terpisah. Khusus cetakan, setiap mapel dalam versi diberi kode
 *   huruf (A, B, ..., Z, AA) menurut urutan mapel yang diatur sekolah,
 *   yang tanpa urutan di belakang urut nama; sel pelajaran "D3", kelompok
 *   "PJOK 1 (7)" di kolom rombel yang siswanya ikut kelompok, Kegiatan
 *   hanya kode hurufnya. Penempatan kelompok dan gabungan Kegiatan oleh
 *   PetakRoster.
 * - Tanda tangan: kepala sekolah dari Pengaturan Sekolah (dicek aktif lewat
 *   CalonKepalaSekolah), tanggal hari ini menurut WaktuSekolah.
 *
 * Cetak ditolak (PelanggaranAturanAkademik) kalau ada guru di versi itu
 * yang belum punya kode, kepala sekolah belum diatur atau sudah tidak
 * aktif, atau tempat tanda tangan masih kosong.
 */
class DokumenRoster
{
    public function __construct(
        private JadwalPelajaran $jadwalPelajaran,
        private JamPelajaran $jamPelajaran,
        private RosterService $rosterService,
        private CalonKepalaSekolah $calonKepalaSekolah,
        private WaktuSekolah $waktuSekolah,
        private PengaturanSekolah $pengaturan,
        private PetakRoster $petakRoster,
    ) {}

    public function untuk(VersiRoster $versi): IsiCetakRoster
    {
        $versi->loadMissing('semester.tahunAjaran');
        $roster = $this->jadwalPelajaran->versi($versi);
        [$mapel, $guru] = $this->legenda($roster);
        [$hurufMapel, $kodeMapel] = $this->kodeHuruf($roster);
        $tandaTangan = $this->tandaTangan();
        $kolomKisi = $this->rosterService->kolomKisi($versi->semester);
        $tingkatKolom = [];

        foreach ($kolomKisi as $nomorTingkat => $satuTingkat) {
            foreach ($satuTingkat['rombel'] as $rombel) {
                $tingkatKolom[] = $nomorTingkat;
            }
        }

        $hari = [];
        $minggu = [];

        foreach ($this->jamPelajaran->mingguanPada($this->rosterService->tanggalAcuanVersi($versi)) as $nilaiHari => $hariPelajaran) {
            $baris = [];
            $barisTegak = [];

            foreach ($hariPelajaran->slot as $slot) {
                $waktu = str_replace(':', '.', $slot->mulai).'–'.str_replace(':', '.', $slot->selesai);

                if ($slot->jamKe === null) {
                    $baris[] = ['jenis' => 'pemisah', 'teks' => "{$slot->jenis->label()} {$waktu}"];
                    $barisTegak[] = ['jenis' => 'pemisah', 'label' => $slot->jenis->label(), 'pukul' => $waktu];

                    continue;
                }

                $baris[] = ['jenis' => 'jam', 'jam' => (string) $slot->jamKe, 'waktu' => $waktu, 'sel' => $this->sel($roster, Hari::from($nilaiHari), $slot->jamKe, $kolomKisi)];
                $barisTegak[] = ['jenis' => 'jam', 'jam' => self::romawi($slot->jamKe), 'pukul' => $waktu, ...$this->selTegak($roster, Hari::from($nilaiHari), $slot->jamKe, $kolomKisi, $hurufMapel)];
            }

            $hari[] = ['nama' => Hari::from($nilaiHari)->label(), 'baris' => $baris];
            $minggu[] = ['nama' => Hari::from($nilaiHari)->label(), 'baris' => $this->petakRoster->hari($tingkatKolom, $barisTegak)];
        }

        $semester = $versi->semester;

        return new IsiCetakRoster(
            kop: $this->kop(),
            judul: 'ROSTER PELAJARAN SEMESTER '.mb_strtoupper($semester->jenis->label()).' TAHUN AJARAN '.$semester->tahunAjaran->nama,
            subjudul: $versi->draf() || $versi->berlaku_mulai === null
                ? 'DRAF · belum diterbitkan'
                : 'Berlaku mulai '.$versi->berlaku_mulai->locale('id')->translatedFormat('j F Y'),
            kolom: array_map(fn (array $satu): array => [
                'tingkat' => 'Kelas '.$satu['tingkat']->label(),
                'kolom' => [
                    ...array_map(fn (Rombel $rombel): string => $rombel->nama, $satu['rombel']),
                    ...($satu['pilihan'] ? ['Pilihan '.$satu['tingkat']->label()] : []),
                ],
            ], $kolomKisi),
            hari: $hari,
            mapel: $mapel,
            guru: $guru,
            tandaTangan: $tandaTangan,
            tingkat: array_map(fn (array $satu): array => [
                'nama' => $satu['tingkat']->label(),
                'rombel' => array_map(fn (Rombel $rombel): string => $rombel->nama, $satu['rombel']),
            ], $kolomKisi),
            minggu: $minggu,
            kodeMapel: $kodeMapel,
            keterangan: $this->keterangan($minggu),
        );
    }

    /**
     * Isi satu jam untuk cetak tegak, urut kolom rombel: pelajaran "D3"
     * (kode huruf dan nomor guru), Kegiatan hanya kode hurufnya kalau sel
     * itu berisi satu mapel Kegiatan saja, mc kalau siswa rombel itu sedang
     * di kelompok; lalu kelompok per nomor tingkat, "PJOK 1 (7)".
     *
     * @param  list<array{tingkat: Tingkat, rombel: list<Rombel>, pilihan: bool}>  $kolomKisi
     * @param  array<int, string>  $hurufMapel  id mapel => kode huruf
     * @return array{sel: list<array{pelajaran: list<string>, kegiatan: ?string, mc: bool}>, kelompok: array<int, list<string>>}
     */
    private function selTegak(RosterMingguan $roster, Hari $hari, int $jamKe, array $kolomKisi, array $hurufMapel): array
    {
        $sel = [];
        $kelompok = [];

        foreach ($kolomKisi as $nomorTingkat => $satuTingkat) {
            foreach ($satuTingkat['rombel'] as $rombel) {
                $entri = $roster->rombelDi($hari, $jamKe, (int) $rombel->getKey());
                $mapel = array_values(array_filter(array_map(fn (EntriRoster $satu): ?MataPelajaran => $satu->penugasanMengajar?->mataPelajaran, $entri)));
                $kegiatan = $mapel !== []
                    && array_filter($mapel, fn (MataPelajaran $satu): bool => $satu->jenis !== JenisMapel::Kegiatan) === []
                    && count(array_unique(array_map(fn (MataPelajaran $satu): int => (int) $satu->getKey(), $mapel))) === 1;

                $sel[] = [
                    'pelajaran' => $kegiatan ? [] : array_map(
                        fn (EntriRoster $satu): string => ($hurufMapel[(int) $satu->penugasanMengajar?->mata_pelajaran_id] ?? '').$satu->penugasanMengajar?->ptk->kode,
                        $entri,
                    ),
                    'kegiatan' => $kegiatan ? ($hurufMapel[(int) $mapel[0]->getKey()] ?? null) : null,
                    'mc' => $roster->movingClass($hari, $jamKe, (int) $rombel->getKey()) !== [],
                ];
            }

            $daftar = array_map(
                fn (EntriRoster $satu): string => "{$satu->kelompokMapelPilihan?->nama} ({$satu->kelompokMapelPilihan?->ptk->kode})",
                $roster->kelompokDi($hari, $jamKe, $satuTingkat['tingkat']),
            );

            if ($daftar !== []) {
                $kelompok[$nomorTingkat] = $daftar;
            }
        }

        return ['sel' => $sel, 'kelompok' => $kelompok];
    }

    /**
     * Kode huruf cetak setiap mapel dalam versi itu (pelajaran rombel dan
     * kelompok): A, B, ..., Z, AA, menurut urutan mapel yang diatur
     * sekolah; mapel tanpa urutan di belakang, urut nama. Stabil dalam satu
     * versi selama urutan mapel tidak diubah.
     *
     * @return array{0: array<int, string>, 1: array<string, string>} id mapel => huruf, dan huruf => nama
     */
    private function kodeHuruf(RosterMingguan $roster): array
    {
        $mapel = [];

        foreach ($roster->semua() as $entri) {
            $satu = ($entri->penugasanMengajar ?? $entri->kelompokMapelPilihan)?->mataPelajaran;

            if ($satu !== null) {
                $mapel[(int) $satu->getKey()] = $satu;
            }
        }

        usort($mapel, fn (MataPelajaran $a, MataPelajaran $b): int => [$a->urutan === null, $a->urutan ?? 0, mb_strtolower($a->nama)] <=> [$b->urutan === null, $b->urutan ?? 0, mb_strtolower($b->nama)]);

        $huruf = [];
        $kode = [];

        foreach ($mapel as $nomor => $satu) {
            $huruf[(int) $satu->getKey()] = PetakRoster::huruf($nomor + 1);
            $kode[PetakRoster::huruf($nomor + 1)] = $satu->nama;
        }

        return [$huruf, $kode];
    }

    /**
     * Jenis petak berwarna yang ada, per nomor tingkat: kelompok (sel
     * kelompok atau moving class) lebih dulu, lalu kegiatan.
     *
     * @param  list<array{nama: string, baris: list<array<string, mixed>>}>  $minggu
     * @return list<array{jenis: 'kelompok'|'kegiatan', tingkat: int}>
     */
    private function keterangan(array $minggu): array
    {
        $ada = ['kelompok' => [], 'kegiatan' => []];

        foreach ($minggu as $hari) {
            foreach ($hari['baris'] as $baris) {
                /** @var list<array{tingkat: int, kelompok: list<string>, mc: bool, kegiatan: ?string}> $sel */
                $sel = $baris['sel'] ?? [];

                foreach ($sel as $satu) {
                    if ($satu['kelompok'] !== [] || $satu['mc']) {
                        $ada['kelompok'][$satu['tingkat']] = true;
                    }

                    if ($satu['kegiatan'] !== null) {
                        $ada['kegiatan'][$satu['tingkat']] = true;
                    }
                }
            }
        }

        $keterangan = [];

        foreach ($ada as $jenis => $tingkat) {
            ksort($tingkat);

            foreach (array_keys($tingkat) as $nomor) {
                $keterangan[] = ['jenis' => $jenis, 'tingkat' => $nomor];
            }
        }

        return $keterangan;
    }

    /**
     * Nomor jam ke- dalam angka Romawi, seperti roster kertas sekolah.
     */
    private static function romawi(int $angka): string
    {
        $hasil = '';

        foreach (['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $lambang => $nilai) {
            while ($angka >= $nilai) {
                $hasil .= $lambang;
                $angka -= $nilai;
            }
        }

        return $hasil;
    }

    /**
     * Nama file unduhan: "roster-ganjil-2026-2027-mulai-2026-11-30.pdf",
     * atau "roster-ganjil-2026-2027-draf.pdf" untuk draf.
     */
    public function namaFile(VersiRoster $versi): string
    {
        $versi->loadMissing('semester.tahunAjaran');
        $semester = Str::slug($versi->semester->jenis->value.' '.str_replace('/', ' ', $versi->semester->tahunAjaran->nama));

        return "roster-{$semester}-".($versi->draf() || $versi->berlaku_mulai === null ? 'draf' : 'mulai-'.$versi->berlaku_mulai->toDateString()).'.pdf';
    }

    /**
     * Sel satu jam, urut kolom seperti kolomKisi.
     *
     * @param  list<array{tingkat: Tingkat, rombel: list<Rombel>, pilihan: bool}>  $kolomKisi
     * @return list<array{isi: list<string>, mc: bool}>
     */
    private function sel(RosterMingguan $roster, Hari $hari, int $jamKe, array $kolomKisi): array
    {
        $sel = [];

        foreach ($kolomKisi as $satuTingkat) {
            foreach ($satuTingkat['rombel'] as $rombel) {
                $isi = array_map(
                    fn (EntriRoster $entri): string => "{$entri->penugasanMengajar?->mataPelajaran->kode} {$entri->penugasanMengajar?->ptk->kode}",
                    $roster->rombelDi($hari, $jamKe, (int) $rombel->getKey()),
                );
                $sel[] = ['isi' => $isi, 'mc' => $isi === [] && $roster->movingClass($hari, $jamKe, (int) $rombel->getKey()) !== []];
            }

            if ($satuTingkat['pilihan']) {
                $sel[] = ['isi' => array_map(
                    fn (EntriRoster $entri): string => "{$entri->kelompokMapelPilihan?->nama}·{$entri->kelompokMapelPilihan?->ptk->kode}",
                    $roster->kelompokDi($hari, $jamKe, $satuTingkat['tingkat']),
                ), 'mc' => false];
            }
        }

        return $sel;
    }

    /**
     * Mapel dan guru yang dipakai versi itu, urut kode. Guru tanpa kode
     * menolak cetak.
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function legenda(RosterMingguan $roster): array
    {
        $mapel = [];
        $guru = [];
        $tanpaKode = [];

        foreach ($roster->semua() as $entri) {
            $sumber = $entri->penugasanMengajar ?? $entri->kelompokMapelPilihan;

            if ($sumber === null) {
                continue;
            }

            $mapel[$sumber->mataPelajaran->kode] = $sumber->mataPelajaran->nama;
            $kode = trim((string) $sumber->ptk->kode);

            if ($kode === '') {
                $tanpaKode[(int) $sumber->ptk->getKey()] = $sumber->ptk->nama_lengkap;
            } else {
                $guru[$kode] = $sumber->ptk->nama_lengkap;
            }
        }

        if ($tanpaKode !== []) {
            usort($tanpaKode, strnatcasecmp(...));

            throw PelanggaranAturanAkademik::guruBelumPunyaKode($tanpaKode);
        }

        uksort($mapel, strnatcasecmp(...));
        uksort($guru, strnatcasecmp(...));

        return [$mapel, $guru];
    }

    /**
     * @return array{logo_kiri: ?string, logo_kanan: ?string, baris: list<string>, nama_sekolah: string, keterangan: string}
     */
    private function kop(): array
    {
        $npsn = trim((string) $this->pengaturan->npsn);

        return [
            'logo_kiri' => $this->pathLogo($this->pengaturan->logo_instansi),
            'logo_kanan' => $this->pathLogo($this->pengaturan->logo),
            'baris' => array_values($this->pengaturan->kop_instansi),
            'nama_sekolah' => (string) $this->pengaturan->nama_sekolah,
            'keterangan' => implode(' · ', array_filter([trim((string) $this->pengaturan->alamat), $npsn === '' ? '' : "NPSN {$npsn}"], fn (string $bagian): bool => $bagian !== '')),
        ];
    }

    private function pathLogo(?string $path): ?string
    {
        if ($path === null || $path === '' || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return Storage::disk('public')->path($path);
    }

    /**
     * @return array{tempat: string, tanggal: string, jabatan: string, nama: string, nip: ?string}
     */
    private function tandaTangan(): array
    {
        $id = $this->pengaturan->kepala_sekolah_ptk_id;

        if ($id === null) {
            throw PelanggaranAturanAkademik::kepalaSekolahBelumDiatur();
        }

        $kepala = Ptk::query()->with('user')->find($id);

        if ($kepala === null || ! $this->calonKepalaSekolah->aktif($id)) {
            throw PelanggaranAturanAkademik::kepalaSekolahTidakAktif();
        }

        $tempat = trim((string) $this->pengaturan->tempat_tanda_tangan);

        if ($tempat === '') {
            throw PelanggaranAturanAkademik::tempatTandaTanganBelumDiatur();
        }

        return [
            'tempat' => $tempat,
            'tanggal' => CarbonImmutable::parse($this->waktuSekolah->hariIni())->locale('id')->translatedFormat('j F Y'),
            'jabatan' => 'Kepala Sekolah',
            'nama' => $kepala->nama_lengkap,
            'nip' => $kepala->nip === null || trim($kepala->nip) === '' ? null : $kepala->nip,
        ];
    }
}
