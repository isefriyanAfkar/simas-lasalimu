<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Surat PDF untuk satu tindak lanjut tahap, dicetak BK dari halaman Tindak
 * Lanjut. Satu templat (resources/views/cetak/surat-tindak-lanjut.blade.php)
 * memuat semua teks surat; judulnya mengikuti tahap. Service ini hanya
 * mengumpulkan data dan menggambarnya dengan dompdf.
 *
 * - Hanya BK (PetugasKesiswaan::akunAdalahBk) yang boleh mencetak; selain
 *   itu AuthorizationException. Baris dibaca lewat
 *   PoinSiswa::queryTindakLanjut, jadi hanya tindak lanjut tahun ajaran
 *   aktif yang ditemukan.
 * - Status menunggu dan selesai boleh dicetak; gugur ditolak.
 * - Surat hanya memuat identitas siswa, total poin pelanggaran saat ini
 *   (dari ringkasan lewat PoinSiswa), tahap dan tindakannya, serta
 *   tanda tangan. Kode, uraian, dan keterangan pelanggaran, juga hasil dan
 *   catatan BK, tidak pernah dikirim ke templat. Rombel yang tertulis adalah
 *   rombel siswa di tahun ajaran aktif, karena tindak lanjut tidak
 *   menyimpan rombel.
 * - Nomor surat diketik saat mencetak dan tidak disimpan di mana pun;
 *   mencetak bukan perubahan data, jadi tidak dicatat di log aktivitas.
 * - Tanggal, pukul, dan tempat pertemuan wajib untuk tahap panggilan
 *   (50, 70, dan 80) dan diabaikan untuk tahap lain; nama hari diturunkan
 *   dari tanggal. Tanggal baris menunggu tidak boleh sebelum hari ini; untuk
 *   baris selesai tidak boleh sebelum tanggal tahap tercapai.
 * - Kop dan tanda tangan kepala sekolah mengikuti dokumen roster
 *   (DokumenRoster): dibaca dari Pengaturan Sekolah, dan ditolak bila
 *   kepala sekolah atau tempat tanda tangan belum diatur.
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
        private CalonKepalaSekolah $calonKepalaSekolah,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * HTML surat, untuk diperiksa isinya dan digambar menjadi PDF. $isian:
     * nomor_surat (wajib, paling banyak 100 karakter) dan, untuk tahap 50,
     * 70, dan 80, tanggal (Y-m-d), pukul (paling banyak 30), dan tempat
     * (paling banyak 150), semuanya wajib; hari diturunkan dari tanggal.
     *
     * @param  array<string, mixed>  $isian
     * @return array{html: string, nama_file: string}
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function susun(User $pencetak, int $tindakLanjutId, array $isian): array
    {
        if (! $this->petugasKesiswaan->akunAdalahBk($pencetak) || $pencetak->ptk === null) {
            throw new AuthorizationException('Hanya guru BK yang boleh mencetak surat tindak lanjut.');
        }

        $tugas = $this->poinSiswa->queryTindakLanjut($pencetak)->with('siswa.user')->find($tindakLanjutId)
            ?? throw ValidationException::withMessages(['tindak_lanjut' => 'Tindak lanjut tidak ditemukan di tahun ajaran aktif.']);

        if ($tugas->status === StatusTindakLanjut::Gugur) {
            throw ValidationException::withMessages(['tindak_lanjut' => 'Tindak lanjut yang gugur tidak bisa dicetak suratnya.']);
        }

        $nomorSurat = $this->teks($isian['nomor_surat'] ?? null, 'nomor_surat', 'Nomor surat', self::BATAS_NOMOR_SURAT);
        $pertemuan = in_array($tugas->tahap->value, self::TAHAP_PANGGILAN, true) ? $this->pertemuan($isian, $tugas) : null;
        $siswa = $tugas->siswa;
        $ringkasan = $this->poinSiswa->ringkasan($pencetak, $siswa);
        $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($siswa);
        $penandatangan = $this->penandatangan($pencetak->ptk);

        $html = view('cetak.surat-tindak-lanjut', [
            'tahap' => $tugas->tahap,
            'siswa' => [
                'nama' => $siswa->user->name,
                'nis' => $siswa->nis,
                'rombel' => $rombel === null ? '-' : $rombel->nama,
            ],
            'total' => $ringkasan['total_pelanggaran'] ?? 0,
            'nomorSurat' => $nomorSurat,
            'pertemuan' => $pertemuan,
            'kop' => $this->kop(),
            'penandatangan' => $penandatangan,
        ])->render();

        return [
            'html' => $html,
            'nama_file' => 'surat-tindak-lanjut-'.preg_replace('/[^A-Za-z0-9]+/', '-', $siswa->nis)."-tahap-{$tugas->tahap->value}.pdf",
        ];
    }

    /**
     * HTML surat saja.
     *
     * @param  array<string, mixed>  $isian
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function html(User $pencetak, int $tindakLanjutId, array $isian): string
    {
        return $this->susun($pencetak, $tindakLanjutId, $isian)['html'];
    }

    /**
     * Surat sebagai PDF A4 tegak beserta nama berkasnya. PDF tidak disimpan
     * di mana pun; pemanggil langsung mengirimkannya.
     *
     * @param  array<string, mixed>  $isian
     * @return array{isi: string, nama_file: string}
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function buat(User $pencetak, int $tindakLanjutId, array $isian): array
    {
        $surat = $this->susun($pencetak, $tindakLanjutId, $isian);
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
        $dompdf->loadHtml($surat['html']);
        $dompdf->render();

        return ['isi' => (string) $dompdf->output(), 'nama_file' => $surat['nama_file']];
    }

    /**
     * Isian pertemuan. Nama hari tidak diketik: diturunkan dari tanggal
     * (Senin sampai Minggu, bahasa Indonesia). Baris menunggu: tanggal tidak
     * boleh sebelum hari ini. Baris selesai (cetak ulang): tanggal tidak
     * boleh sebelum tanggal tahap tercapai.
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
     * @return array{logo_kiri: ?string, logo_kanan: ?string, baris: list<string>, nama_sekolah: string, keterangan: string}
     */
    private function kop(): array
    {
        $npsn = trim((string) $this->pengaturan->npsn);

        return [
            'logo_kiri' => $this->dataUriLogo($this->pengaturan->logo_instansi),
            'logo_kanan' => $this->dataUriLogo($this->pengaturan->logo),
            'baris' => array_values($this->pengaturan->kop_instansi),
            'nama_sekolah' => (string) $this->pengaturan->nama_sekolah,
            'keterangan' => implode(' · ', array_filter([trim((string) $this->pengaturan->alamat), $npsn === '' ? '' : "NPSN {$npsn}"], fn (string $bagian): bool => $bagian !== '')),
        ];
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

    /**
     * Tempat, tanggal, BK yang mencetak, dan kepala sekolah yang mengetahui.
     *
     * @return array{tempat: string, tanggal: string, bk: array{nama: string, nip: ?string}, kepala: array{jabatan: string, nama: string, nip: ?string}}
     *
     * @throws ValidationException
     */
    private function penandatangan(Ptk $bk): array
    {
        $id = $this->pengaturan->kepala_sekolah_ptk_id;

        if ($id === null) {
            throw ValidationException::withMessages(['pengaturan' => 'Kepala sekolah belum diatur. Pilih kepala sekolah di Pengaturan Sekolah.']);
        }

        $kepala = Ptk::query()->with('user')->find($id);

        if ($kepala === null || ! $this->calonKepalaSekolah->aktif($id)) {
            throw ValidationException::withMessages(['pengaturan' => 'Kepala sekolah yang tersimpan sudah tidak aktif. Pilih kepala sekolah baru di Pengaturan Sekolah.']);
        }

        $tempat = trim((string) $this->pengaturan->tempat_tanda_tangan);

        if ($tempat === '') {
            throw ValidationException::withMessages(['pengaturan' => 'Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah.']);
        }

        return [
            'tempat' => $tempat,
            'tanggal' => CarbonImmutable::parse($this->waktuSekolah->hariIni())->locale('id')->translatedFormat('j F Y'),
            'bk' => ['nama' => $bk->nama_lengkap, 'nip' => $this->nipAtauNull($bk)],
            'kepala' => ['jabatan' => 'Kepala Sekolah', 'nama' => $kepala->nama_lengkap, 'nip' => $this->nipAtauNull($kepala)],
        ];
    }

    private function nipAtauNull(Ptk $ptk): ?string
    {
        return $ptk->nip === null || trim($ptk->nip) === '' ? null : $ptk->nip;
    }
}
