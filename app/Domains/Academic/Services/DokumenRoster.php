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
 *   RosterService::tanggalAcuanVersi; jam ke- dalam angka Romawi, slot
 *   bukan pelajaran (upacara, istirahat) menjadi baris pemisah dengan label
 *   dan pukul terpisah.
 * - Kolom dari RosterService::kolomKisi: rombel per tingkat, tanpa kolom
 *   Pilihan.
 * - Kode cetak mapel: khusus cetakan, setiap mapel di sel pelajaran rombel
 *   selain Kegiatan diberi kode huruf (A, B, ..., Z, AA) menurut urutan
 *   mapel yang diatur sekolah, yang tanpa urutan di belakang urut nama,
 *   melewati huruf yang sudah dipakai kode Kegiatan. Kegiatan memakai kode
 *   mapel SIMAS-nya ("P5") dan di legenda tercantum sesudah huruf
 *   pelajaran.
 * - Sel: pelajaran "D3" (kode huruf dan nomor guru, yaitu ptk.kode),
 *   kelompok "BIO 2 (25)" (RosterMingguan::labelKelompok) di kolom rombel
 *   yang siswanya ikut kelompok,
 *   Kegiatan tanpa nomor guru. Penempatan kelompok dan gabungan Kegiatan
 *   oleh PetakRoster.
 * - Kode guru: guru yang mengajar di versi itu, urut nomor.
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
        $guru = $this->kodeGuru($roster);
        [$hurufMapel, $kodeMapel] = $this->kodeHuruf($roster);
        $tandaTangan = $this->tandaTangan();
        $kolomKisi = $this->rosterService->kolomKisi($versi->semester);
        $tingkatKolom = [];

        foreach ($kolomKisi as $nomorTingkat => $satuTingkat) {
            foreach ($satuTingkat['rombel'] as $rombel) {
                $tingkatKolom[] = $nomorTingkat;
            }
        }

        $minggu = [];

        foreach ($this->jamPelajaran->mingguanPada($this->rosterService->tanggalAcuanVersi($versi)) as $nilaiHari => $hariPelajaran) {
            $baris = [];

            foreach ($hariPelajaran->slot as $slot) {
                $pukul = str_replace(':', '.', $slot->mulai).'–'.str_replace(':', '.', $slot->selesai);

                if ($slot->jamKe === null) {
                    $baris[] = ['jenis' => 'pemisah', 'label' => $slot->jenis->label(), 'pukul' => $pukul];

                    continue;
                }

                $baris[] = ['jenis' => 'jam', 'jam' => self::romawi($slot->jamKe), 'pukul' => $pukul, ...$this->sel($roster, Hari::from($nilaiHari), $slot->jamKe, $kolomKisi, $hurufMapel)];
            }

            $minggu[] = ['nama' => Hari::from($nilaiHari)->label(), 'baris' => $this->petakRoster->hari($tingkatKolom, $baris)];
        }

        $semester = $versi->semester;

        return new IsiCetakRoster(
            kop: $this->kop(),
            judul: 'ROSTER PELAJARAN SEMESTER '.mb_strtoupper($semester->jenis->label()).' TAHUN AJARAN '.$semester->tahunAjaran->nama,
            subjudul: $versi->draf() || $versi->berlaku_mulai === null
                ? 'DRAF · belum diterbitkan'
                : 'Berlaku mulai '.$versi->berlaku_mulai->locale('id')->translatedFormat('j F Y'),
            guru: $guru,
            tandaTangan: $tandaTangan,
            tingkat: array_map(fn (array $satu): array => [
                'nama' => $satu['tingkat']->label(),
                'rombel' => array_map(fn (Rombel $rombel): string => $rombel->nama, $satu['rombel']),
            ], $kolomKisi),
            minggu: $minggu,
            kodeMapel: $kodeMapel,
            keterangan: $this->keterangan($minggu),
            draf: $versi->draf(),
        );
    }

    /**
     * Path file logo instansi (kiri) dan logo sekolah (kanan) dari Pengaturan
     * Sekolah saat ini, atau null bila belum diatur atau filenya tidak ada.
     * Logo tidak pernah masuk salinan dokumen resmi; cetak ulang memakai logo
     * yang berlaku saat menggambar.
     *
     * @return array{kiri: ?string, kanan: ?string}
     */
    public function logo(): array
    {
        return [
            'kiri' => $this->pathLogo($this->pengaturan->logo_instansi),
            'kanan' => $this->pathLogo($this->pengaturan->logo),
        ];
    }

    /**
     * Isi satu jam, urut kolom rombel: pelajaran "D3" (kode huruf dan nomor
     * guru), Kegiatan hanya kode SIMAS-nya kalau sel itu berisi satu mapel
     * Kegiatan saja (kalau berbagi sel: "P5 7"), mc kalau siswa rombel itu
     * sedang di kelompok; lalu kelompok per nomor tingkat, "BIO 2 (25)".
     *
     * @param  list<array{tingkat: Tingkat, rombel: list<Rombel>, pilihan: bool}>  $kolomKisi
     * @param  array<int, string>  $hurufMapel  id mapel => kode huruf
     * @return array{sel: list<array{pelajaran: list<string>, kegiatan: ?string, mc: bool}>, kelompok: array<int, list<string>>}
     */
    private function sel(RosterMingguan $roster, Hari $hari, int $jamKe, array $kolomKisi, array $hurufMapel): array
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
                        fn (EntriRoster $satu): string => ($hurufMapel[(int) $satu->penugasanMengajar?->mata_pelajaran_id] ?? '')
                            .($satu->penugasanMengajar?->mataPelajaran->jenis === JenisMapel::Kegiatan ? ' ' : '')
                            .$satu->penugasanMengajar?->ptk->kode,
                        $entri,
                    ),
                    'kegiatan' => $kegiatan ? ($hurufMapel[(int) $mapel[0]->getKey()] ?? null) : null,
                    'mc' => $roster->movingClass($hari, $jamKe, (int) $rombel->getKey()) !== [],
                ];
            }

            $daftar = [];

            foreach ($roster->kelompokDi($hari, $jamKe, $satuTingkat['tingkat']) as $satu) {
                if ($satu->kelompokMapelPilihan !== null) {
                    $daftar[] = $roster->labelKelompok($satu->kelompokMapelPilihan);
                }
            }

            if ($daftar !== []) {
                $kelompok[$nomorTingkat] = $daftar;
            }
        }

        return ['sel' => $sel, 'kelompok' => $kelompok];
    }

    /**
     * Kode cetak setiap mapel yang tampil di sel pelajaran rombel versi itu
     * (mapel yang hanya diajarkan lewat kelompok tidak, karena sel kelompok
     * memakai nama kelompok): huruf A, B, ..., Z, AA menurut urutan mapel
     * yang diatur sekolah, mapel tanpa urutan di belakang urut nama.
     * Kegiatan tidak mendapat huruf, memakai kode SIMAS-nya, dan di legenda
     * tercantum sesudah huruf pelajaran; huruf yang sama dengan kode
     * Kegiatan dilewati (Kegiatan berkode "A" membuat pelajaran pertama
     * "B"). Stabil dalam satu versi selama urutan mapel tidak diubah.
     *
     * @return array{0: array<int, string>, 1: array<string, string>} id mapel => kode cetak, dan kode cetak => nama
     */
    private function kodeHuruf(RosterMingguan $roster): array
    {
        $mapel = [];

        foreach ($roster->semua() as $entri) {
            $satu = $entri->penugasanMengajar?->mataPelajaran;

            if ($satu !== null) {
                $mapel[(int) $satu->getKey()] = $satu;
            }
        }

        usort($mapel, fn (MataPelajaran $a, MataPelajaran $b): int => [$a->urutan === null, $a->urutan ?? 0, mb_strtolower($a->nama)] <=> [$b->urutan === null, $b->urutan ?? 0, mb_strtolower($b->nama)]);

        $huruf = [];
        $kodeKegiatan = [];

        foreach ($mapel as $satu) {
            if ($satu->jenis === JenisMapel::Kegiatan) {
                $huruf[(int) $satu->getKey()] = $satu->kode;
                $kodeKegiatan[$satu->kode] = $satu->nama;
            }
        }

        $legenda = [];
        $nomor = 0;

        foreach ($mapel as $satu) {
            if ($satu->jenis === JenisMapel::Kegiatan) {
                continue;
            }

            do {
                $kode = PetakRoster::huruf(++$nomor);
            } while (isset($kodeKegiatan[$kode]));

            $huruf[(int) $satu->getKey()] = $kode;
            $legenda[$kode] = $satu->nama;
        }

        return [$huruf, $legenda + $kodeKegiatan];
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
     * Guru yang mengajar di versi itu, nomor guru (ptk.kode) => nama
     * lengkap, urut nomor. Guru tanpa kode menolak cetak.
     *
     * @return array<string, string>
     */
    private function kodeGuru(RosterMingguan $roster): array
    {
        $guru = [];
        $tanpaKode = [];

        foreach ($roster->semua() as $entri) {
            $sumber = $entri->penugasanMengajar ?? $entri->kelompokMapelPilihan;

            if ($sumber === null) {
                continue;
            }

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

        uksort($guru, strnatcasecmp(...));

        return $guru;
    }

    /**
     * @return array{logo_kiri: ?string, logo_kanan: ?string, baris: list<string>, nama_sekolah: string, keterangan: string}
     */
    private function kop(): array
    {
        $npsn = trim((string) $this->pengaturan->npsn);

        $logo = $this->logo();

        return [
            'logo_kiri' => $logo['kiri'],
            'logo_kanan' => $logo['kanan'],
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
