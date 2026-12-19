<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Persuratan\Enums\SifatSurat;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Penggambar surat keluar umum untuk jenis dokumen resmi 'surat-keluar-umum'
 * (JenisDokumenSuratKeluar::pdf). Polanya sama dengan SuratTindakLanjut:
 * satu templat resources/views/cetak/surat-keluar.blade.php memuat semua
 * teks tetap surat, kop dari partial cetak/bagian/kop-surat, A4 tegak.
 *
 * - Sumber: salinan beku (surat Disetujui) atau pratinjau (DRAF), keduanya
 *   berbentuk versi_salinan, jenis, isi, penanda_tangan, dan (hanya salinan)
 *   disetujui_pada. Nomor, tanggal surat, sifat, lampiran, hal, alamat
 *   penerima, isi, kop, dan tempat tanda tangan dibaca dari isi; nama, NIP,
 *   dan jabatan kepala sekolah dari penanda_tangan. Logo dibaca dari
 *   Pengaturan Sekolah saat menggambar (tidak ikut salinan).
 * - Isi surat adalah teks biasa: dipecah per paragraf (baris kosong) dan per
 *   baris di sini, lalu di-escape Blade. Tidak ada HTML dari pengguna yang
 *   lolos, dan templat tidak memakai keluaran mentah untuk isian pengguna.
 * - Surat final (tanpa $draf) hanya untuk salinan yang sudah disetujui.
 *   QR hanya tercetak pada surat final; pratinjau tidak pernah memuatnya.
 * - Sebelum diajukan nomor dan tanggal belum ada; templat menampilkan
 *   "(nomor diberikan saat diajukan)" dan "(tanggal diberikan saat diajukan)".
 */
class SuratKeluarCetak
{
    public function __construct(private PengaturanSekolah $pengaturan) {}

    /**
     * HTML surat dari salinan (atau pratinjau).
     *
     * @param  array<string, mixed>  $salinanAtauPratinjau
     *
     * @throws InvalidArgumentException bila surat final diminta untuk salinan yang belum disetujui
     */
    public function htmlDari(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): string
    {
        if (! $draf && ! is_string($salinanAtauPratinjau['disetujui_pada'] ?? null)) {
            throw new InvalidArgumentException('Surat final hanya bisa dicetak dari salinan yang sudah disetujui; yang belum disetujui hanya pratinjau DRAF.');
        }

        /** @var array<string, mixed> $isi */
        $isi = $salinanAtauPratinjau['isi'];
        /** @var array{nama: string, nip: ?string, jabatan: string} $kepala */
        $kepala = $salinanAtauPratinjau['penanda_tangan'];
        /** @var array{baris: list<string>, nama_sekolah: string, keterangan: string} $kop */
        $kop = $isi['kop'];
        $nomor = trim((string) ($isi['nomor'] ?? ''));
        $tanggal = trim((string) ($isi['tanggal_nomor'] ?? ''));
        $lampiran = trim((string) ($isi['lampiran'] ?? ''));

        return view('cetak.surat-keluar', [
            'nomor' => $nomor === '' ? null : $nomor,
            'tanggal' => $tanggal === '' ? null : CarbonImmutable::parse($tanggal)->locale('id')->translatedFormat('j F Y'),
            'tempat' => (string) $isi['tempat_tanda_tangan'],
            'sifat' => SifatSurat::tryFrom((string) $isi['sifat'])?->label() ?? (string) $isi['sifat'],
            'lampiran' => $lampiran === '' ? null : $lampiran,
            'hal' => (string) $isi['hal'],
            'alamat' => $this->baris((string) $isi['alamat_penerima']),
            'paragraf' => $this->paragraf((string) $isi['isi']),
            'kop' => $kop + [
                'logo_kiri' => $this->dataUriLogo($this->pengaturan->logo_instansi),
                'logo_kanan' => $this->dataUriLogo($this->pengaturan->logo),
            ],
            'penandatangan' => ['jabatan' => $kepala['jabatan'], 'nama' => $kepala['nama'], 'nip' => $kepala['nip']],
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
     * Isi surat menjadi paragraf (dipisah satu baris kosong atau lebih),
     * tiap paragraf berupa daftar baris.
     *
     * @return list<list<string>>
     */
    private function paragraf(string $isi): array
    {
        $hasil = [];

        foreach (preg_split('/\n{2,}/', str_replace("\r\n", "\n", trim($isi))) ?: [] as $paragraf) {
            if (trim($paragraf) !== '') {
                $hasil[] = $this->baris($paragraf);
            }
        }

        return $hasil;
    }

    /**
     * @return list<string>
     */
    private function baris(string $teks): array
    {
        return array_map('trim', explode("\n", str_replace("\r\n", "\n", trim($teks))));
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
}
