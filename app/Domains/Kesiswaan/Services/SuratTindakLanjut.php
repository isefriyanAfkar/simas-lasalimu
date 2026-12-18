<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Penyedia isi dan penggambar surat tindak lanjut untuk jenis dokumen resmi
 * 'surat-tindak-lanjut' (JenisDokumenSuratTindakLanjut). Surat adalah
 * dokumen resmi: disusun BK, diajukan, dan baru boleh dicetak sebagai surat
 * final sesudah disetujui kepala sekolah (DokumenResmiService). Tidak ada
 * jalur cetak langsung yang menghasilkan surat final tanpa persetujuan.
 * Satu templat (resources/views/cetak/surat-tindak-lanjut.blade.php) memuat
 * semua teks surat; judulnya mengikuti tahap.
 *
 * - Isian (masukan penyusun, disimpan di dokumen): nomor_surat (wajib, paling
 *   banyak 100 karakter) dan, untuk tahap 50, 70, dan 80, tanggal (Y-m-d),
 *   pukul, dan tempat pertemuan, ditambah bk_ptk_id, yaitu PTK guru BK
 *   penyusun yang menandatangani (isianDari menambahkannya dari akun
 *   penyusun; harus guru BK). Nomor surat adalah isian dokumen, bukan
 *   kolom nomor_surat milik tindak lanjut; kolom itu hanya dibaca untuk
 *   mengisi nomor secara otomatis di formulir (isianAwal) dan tidak pernah
 *   diubah di sini. Nama hari diturunkan dari tanggal. Tanggal baris
 *   menunggu tidak boleh sebelum hari ini; untuk baris selesai tidak boleh
 *   sebelum tanggal tahap tercapai. Aturan ini diperiksa lagi setiap isi
 *   disusun ulang, termasuk saat kepala sekolah menyetujui, sehingga surat
 *   yang tanggal pertemuannya sudah lewat tidak bisa disetujui.
 * - Baris dibaca lewat PoinSiswa::queryTindakLanjut atas nama guru BK
 *   penyusun, jadi hanya tindak lanjut tahun ajaran aktif yang ditemukan.
 *   Status menunggu dan selesai boleh disusun; gugur ditolak. Tindak lanjut
 *   yang gugur sesudah surat disetujui tidak mencabut persetujuan: surat
 *   final dicetak dari salinan.
 * - Isi surat (isi) adalah pohon skalar yang dibekukan sebagai salinan:
 *   tahap, siswa (nama, NIS, rombel tahun ajaran aktif), total poin
 *   pelanggaran saat ini, nomor surat, pertemuan, kop (teks saja, tanpa
 *   logo), guru BK penanda tangan (nama dan NIP), dan tempat tanda tangan.
 *   Kode, uraian, dan keterangan pelanggaran, juga hasil dan catatan BK,
 *   tidak pernah masuk. Logo diambil dari Pengaturan Sekolah saat
 *   menggambar. Tanggal surat dan kepala sekolah tidak ada di isi: dibaca
 *   dari disetujui_pada dan penanda_tangan salinan; pratinjau memakai
 *   kepala sekolah yang menjabat dan tanggal hari ini.
 * - Pratinjau (draf) bertanda "DRAF — belum disetujui" dan tidak pernah
 *   memuat gambar QR; kotak QR 16 x 16 mm di dekat tanda tangan kepala
 *   sekolah tetap ada, berisi gambar hanya untuk surat yang sudah
 *   disetujui.
 */
class SuratTindakLanjut
{
    public const int BATAS_NOMOR_SURAT = 100;

    public const int BATAS_PUKUL = 30;

    public const int BATAS_TEMPAT = 150;

    /**
     * Tahap yang suratnya memanggil orang tua/wali, jadi butuh isian
     * pertemuan.
     *
     * @var list<int>
     */
    public const array TAHAP_PANGGILAN = [50, 70, 80];

    public function __construct(
        private PoinSiswa $poinSiswa,
        private PetugasKesiswaan $petugasKesiswaan,
        private RombelSiswa $rombelSiswa,
        private PengaturanSekolah $pengaturan,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * Isian awal formulir menyusun surat: nomor surat diisi dari kolom
     * nomor_surat milik tindak lanjut bila sudah terisi, selain itu kosong.
     *
     * @return array{nomor_surat: ?string}
     */
    public function isianAwal(User $pelaku, int $tindakLanjutId): array
    {
        $nomor = $this->poinSiswa->queryTindakLanjut($pelaku)->find($tindakLanjutId)?->nomor_surat;

        return ['nomor_surat' => $nomor === null || trim($nomor) === '' ? null : $nomor];
    }

    /**
     * Isian dokumen dari isi formulir: hanya kolom yang dikenal (nomor
     * surat, tanggal, pukul, tempat) ditambah PTK guru BK penyusun. Kolom
     * lain, termasuk nama hari, dibuang.
     *
     * @param  array<string, mixed>  $formulir
     * @return array<string, mixed>
     */
    public function isianDari(User $pelaku, array $formulir): array
    {
        $isian = array_intersect_key($formulir, array_flip(['nomor_surat', 'tanggal', 'pukul', 'tempat']));
        $ptk = $pelaku->ptk;

        if ($ptk !== null) {
            $isian['bk_ptk_id'] = (int) $ptk->getKey();
        }

        return $isian;
    }

    /**
     * Isian yang sudah diperiksa dan dirapikan, siap disimpan di dokumen.
     *
     * @param  array<string, mixed>  $isian
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function rapikanIsian(int $sumberId, array $isian): array
    {
        return $this->siapkan($sumberId, $isian)['isian'];
    }

    /**
     * Isi surat saat ini sebagai pohon skalar, dibaca dari sumbernya dan
     * digabung dengan isian. Memeriksa ulang semua aturan isian.
     *
     * @param  array<string, mixed>  $isian
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function isi(int $sumberId, array $isian): array
    {
        $siap = $this->siapkan($sumberId, $isian);
        $tugas = $siap['tugas'];
        $bk = $siap['bk'];
        $siswa = $tugas->siswa;
        $ringkasan = $this->poinSiswa->ringkasan($bk->user, $siswa);
        $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($siswa);
        $tempat = trim((string) $this->pengaturan->tempat_tanda_tangan);

        if ($tempat === '') {
            throw ValidationException::withMessages(['pengaturan' => 'Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah.']);
        }

        $npsn = trim((string) $this->pengaturan->npsn);

        return [
            'tahap' => $tugas->tahap->value,
            'siswa' => [
                'nama' => $siswa->user->name,
                'nis' => $siswa->nis,
                'rombel' => $rombel === null ? '-' : $rombel->nama,
            ],
            'total' => $ringkasan['total_pelanggaran'] ?? 0,
            'nomor_surat' => $siap['isian']['nomor_surat'],
            'pertemuan' => $siap['pertemuan'],
            'kop' => [
                'baris' => array_values($this->pengaturan->kop_instansi),
                'nama_sekolah' => (string) $this->pengaturan->nama_sekolah,
                'keterangan' => implode(' · ', array_filter([trim((string) $this->pengaturan->alamat), $npsn === '' ? '' : "NPSN {$npsn}"], fn (string $bagian): bool => $bagian !== '')),
            ],
            'bk' => ['nama' => $bk->nama_lengkap, 'nip' => $this->nipAtauNull($bk)],
            'tempat_tanda_tangan' => $tempat,
        ];
    }

    /**
     * HTML surat dari salinan (atau pratinjau). Tanggal surat dibaca dari
     * disetujui_pada, kepala sekolah dari penanda_tangan, logo dari
     * Pengaturan Sekolah saat ini, dan gambar QR hanya bila bukan draf.
     *
     * @param  array<string, mixed>  $salinanAtauPratinjau
     *
     * @throws InvalidArgumentException bila surat final diminta untuk salinan yang belum disetujui
     */
    public function htmlDari(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): string
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinanAtauPratinjau['isi'];
        /** @var array{nama: string, nip: ?string, jabatan: string} $kepala */
        $kepala = $salinanAtauPratinjau['penanda_tangan'];
        $disetujuiPada = $salinanAtauPratinjau['disetujui_pada'] ?? null;

        if (! $draf && ! is_string($disetujuiPada)) {
            throw new InvalidArgumentException('Surat final hanya bisa dicetak dari salinan yang sudah disetujui; yang belum disetujui hanya pratinjau DRAF.');
        }

        $tanggal = is_string($disetujuiPada) ? CarbonImmutable::parse($disetujuiPada) : CarbonImmutable::parse($this->waktuSekolah->hariIni());
        /** @var array{baris: list<string>, nama_sekolah: string, keterangan: string} $kop */
        $kop = $isi['kop'];
        /** @var array{nama: string, nip: ?string} $bk */
        $bk = $isi['bk'];

        return view('cetak.surat-tindak-lanjut', [
            'tahap' => TahapPoin::from((int) $isi['tahap']),
            'siswa' => $isi['siswa'],
            'total' => $isi['total'],
            'nomorSurat' => $isi['nomor_surat'],
            'pertemuan' => $isi['pertemuan'],
            'kop' => $kop + [
                'logo_kiri' => $this->dataUriLogo($this->pengaturan->logo_instansi),
                'logo_kanan' => $this->dataUriLogo($this->pengaturan->logo),
            ],
            'penandatangan' => [
                'tempat' => $isi['tempat_tanda_tangan'],
                'tanggal' => $tanggal->locale('id')->translatedFormat('j F Y'),
                'bk' => $bk,
                'kepala' => ['jabatan' => $kepala['jabatan'], 'nama' => $kepala['nama'], 'nip' => $kepala['nip']],
            ],
            'draf' => $draf,
            'qr' => $draf ? null : $qrPng,
        ])->render();
    }

    /**
     * Surat sebagai PDF A4 tegak dari salinan (atau pratinjau). PDF tidak
     * disimpan di mana pun; pemanggil langsung mengirimkannya.
     *
     * @param  array<string, mixed>  $salinanAtauPratinjau
     */
    public function pdfDari(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): string
    {
        $folder = storage_path('app/dompdf-font');
        File::ensureDirectoryExists($folder);

        $options = new Options;
        $options->setDefaultFont('Helvetica');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setFontDir($folder);
        $options->setFontCache($folder);

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->loadHtml($this->htmlDari($salinanAtauPratinjau, $qrPng, $draf));
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * Nama file PDF: NIS dan tahap dari isi salinan, berakhiran -draf
     * untuk pratinjau.
     *
     * @param  array<string, mixed>  $salinan
     */
    public function namaFile(array $salinan, bool $draf): string
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinan['isi'];
        /** @var array{nis: string} $siswa */
        $siswa = $isi['siswa'];

        return 'surat-tindak-lanjut-'.Str::of($siswa['nis'])->replaceMatches('/[^A-Za-z0-9]+/', '-')."-tahap-{$isi['tahap']}".($draf ? '-draf' : '').'.pdf';
    }

    /**
     * Memeriksa isian terhadap baris sumbernya.
     *
     * @param  array<string, mixed>  $isian
     * @return array{isian: array<string, mixed>, tugas: TindakLanjutPoin, bk: Ptk, pertemuan: ?array{hari: string, tanggal: string, pukul: string, tempat: string}}
     *
     * @throws ValidationException
     */
    private function siapkan(int $sumberId, array $isian): array
    {
        $nomorSurat = $this->teks($isian['nomor_surat'] ?? null, 'nomor_surat', 'Nomor surat', self::BATAS_NOMOR_SURAT);
        $bk = $this->bkDari($isian);
        $tugas = $this->poinSiswa->queryTindakLanjut($bk->user)->with('siswa.user')->find($sumberId)
            ?? throw ValidationException::withMessages(['tindak_lanjut' => 'Tindak lanjut tidak ditemukan di tahun ajaran aktif.']);

        if ($tugas->status === StatusTindakLanjut::Gugur) {
            throw ValidationException::withMessages(['tindak_lanjut' => 'Tindak lanjut yang gugur tidak bisa disusun suratnya.']);
        }

        $rapi = ['nomor_surat' => $nomorSurat];
        $pertemuan = null;

        if (in_array($tugas->tahap->value, self::TAHAP_PANGGILAN, true)) {
            $pertemuan = $this->pertemuan($isian, $tugas);
            $rapi += ['tanggal' => (string) $isian['tanggal'], 'pukul' => $pertemuan['pukul'], 'tempat' => $pertemuan['tempat']];
        }

        $rapi['bk_ptk_id'] = (int) $bk->getKey();

        return ['isian' => $rapi, 'tugas' => $tugas, 'bk' => $bk, 'pertemuan' => $pertemuan];
    }

    /**
     * PTK guru BK penyusun yang tercatat di isian.
     *
     * @param  array<string, mixed>  $isian
     *
     * @throws ValidationException
     */
    private function bkDari(array $isian): Ptk
    {
        $id = $isian['bk_ptk_id'] ?? null;
        $ptk = is_int($id) && $id > 0 ? Ptk::query()->with('user')->find($id) : null;

        if ($ptk === null || ! $this->petugasKesiswaan->adalahBk($ptk)) {
            throw ValidationException::withMessages(['bk' => 'Guru BK penyusun surat tidak dikenali.']);
        }

        return $ptk;
    }

    /**
     * Isian pertemuan. Nama hari tidak diketik: diturunkan dari tanggal
     * (Senin sampai Minggu, bahasa Indonesia). Baris menunggu: tanggal tidak
     * boleh sebelum hari ini. Baris selesai: tanggal tidak boleh sebelum
     * tanggal tahap tercapai.
     *
     * @param  array<string, mixed>  $isian
     * @return array{hari: string, tanggal: string, pukul: string, tempat: string}
     *
     * @throws ValidationException
     */
    private function pertemuan(array $isian, TindakLanjutPoin $tugas): array
    {
        $tanggal = $isian['tanggal'] ?? null;
        $terurai = is_string($tanggal) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) === 1 ? CarbonImmutable::createFromFormat('Y-m-d', $tanggal) : null;

        if ($terurai === null || $terurai->format('Y-m-d') !== $tanggal) {
            throw ValidationException::withMessages(['tanggal' => 'Tanggal pertemuan wajib diisi dengan tanggal yang valid.']);
        }

        if ($tugas->status === StatusTindakLanjut::Menunggu) {
            if ($tanggal < $this->waktuSekolah->hariIni()) {
                throw ValidationException::withMessages(['tanggal' => 'Tanggal pertemuan tidak boleh sebelum hari ini.']);
            }
        } else {
            $tercapai = $tugas->tercapai_pada->format('Y-m-d');

            if ($tanggal < $tercapai) {
                $tercapaiTeks = CarbonImmutable::parse($tercapai)->locale('id')->translatedFormat('j F Y');

                throw ValidationException::withMessages(['tanggal' => "Tanggal pertemuan tidak boleh sebelum tanggal tahap tercapai ({$tercapaiTeks})."]);
            }
        }

        return [
            'hari' => $terurai->locale('id')->translatedFormat('l'),
            'tanggal' => $terurai->locale('id')->translatedFormat('j F Y'),
            'pukul' => $this->teks($isian['pukul'] ?? null, 'pukul', 'Pukul pertemuan', self::BATAS_PUKUL),
            'tempat' => $this->teks($isian['tempat'] ?? null, 'tempat', 'Tempat pertemuan', self::BATAS_TEMPAT),
        ];
    }

    /**
     * @throws ValidationException
     */
    private function teks(mixed $nilai, string $field, string $nama, int $maksimum): string
    {
        $teks = is_string($nilai) ? trim($nilai) : '';

        if ($teks === '') {
            throw ValidationException::withMessages([$field => "{$nama} wajib diisi."]);
        }

        if (mb_strlen($teks) > $maksimum) {
            throw ValidationException::withMessages([$field => "{$nama} terlalu panjang (paling banyak {$maksimum} karakter)."]);
        }

        return $teks;
    }

    /**
     * Logo di disk public sebagai data URI, atau null kalau tidak ada atau
     * bukan gambar.
     */
    private function dataUriLogo(?string $path): ?string
    {
        if ($path === null || $path === '' || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        $berkas = Storage::disk('public')->path($path);
        $mime = mime_content_type($berkas);

        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return null;
        }

        return "data:{$mime};base64,".base64_encode((string) file_get_contents($berkas));
    }

    private function nipAtauNull(Ptk $ptk): ?string
    {
        return $ptk->nip === null || trim($ptk->nip) === '' ? null : $ptk->nip;
    }
}
