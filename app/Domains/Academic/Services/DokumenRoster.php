<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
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
    ) {}

    public function untuk(VersiRoster $versi): IsiCetakRoster
    {
        $versi->loadMissing('semester.tahunAjaran');
        $roster = $this->jadwalPelajaran->versi($versi);
        [$mapel, $guru] = $this->legenda($roster);
        $tandaTangan = $this->tandaTangan();
        $kolomKisi = $this->rosterService->kolomKisi($versi->semester);
        $hari = [];

        foreach ($this->jamPelajaran->mingguanPada($this->rosterService->tanggalAcuanVersi($versi)) as $nilaiHari => $hariPelajaran) {
            $baris = [];

            foreach ($hariPelajaran->slot as $slot) {
                $waktu = str_replace(':', '.', $slot->mulai).'–'.str_replace(':', '.', $slot->selesai);

                $baris[] = $slot->jamKe === null
                    ? ['jenis' => 'pemisah', 'teks' => "{$slot->jenis->label()} {$waktu}"]
                    : ['jenis' => 'jam', 'jam' => (string) $slot->jamKe, 'waktu' => $waktu, 'sel' => $this->sel($roster, Hari::from($nilaiHari), $slot->jamKe, $kolomKisi)];
            }

            $hari[] = ['nama' => Hari::from($nilaiHari)->label(), 'baris' => $baris];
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
        );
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
