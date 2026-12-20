<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Penggambar PDF rekap bulanan Perpustakaan (L15). Cetakan sistem biasa,
 * bukan dokumen resmi: tanpa QR, tanpa persetujuan, tanpa salinan beku.
 * Satu templat resources/views/cetak/rekap-perpustakaan.blade.php, A4
 * tegak, kop dari partial bersama cetak/bagian/kop-surat.
 *
 * - Angka hanya dari RekapPerpustakaan::bulan (yang juga memeriksa hak
 *   lihat dan keabsahan bulan), jadi isi cetakan sama dengan layar dan
 *   tanpa nama siswa. Label "tersedia" ikut label jujur dari pembaca itu.
 * - Blok tanda tangan basah dua kolom. Kolom kiri "Mengetahui, Kepala
 *   Sekolah": nama dan NIP kepala sekolah yang menjabat (PTK di
 *   PengaturanSekolah::kepala_sekolah_ptk_id yang masih aktif); bila belum
 *   diatur, baris diisi titik-titik untuk ditulis tangan. Kolom kanan
 *   "Petugas Perpustakaan": nama dan NIP akun yang mencetak bila ia
 *   Petugas Perpustakaan; selain itu (kepala sekolah, operator, super
 *   admin) baris dikosongkan untuk diisi tangan, supaya cetakan tidak
 *   menyebut petugas yang bukan pencetaknya.
 * - Tanggal cetak (hari ini dari WaktuSekolah) dan tempat dari Pengaturan
 *   Sekolah (dilewati bila kosong). PDF tidak disimpan di mana pun.
 */
class CetakRekapPerpustakaan
{
    public function __construct(
        private RekapPerpustakaan $rekap,
        private PetugasPerpustakaan $petugas,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * HTML cetakan rekap satu bulan.
     *
     * @throws AuthorizationException bila pencetak tidak boleh melihat rekap
     * @throws InvalidArgumentException bila bulan tidak sah atau sesudah bulan berjalan
     */
    public function htmlDari(User $pelaku, int $tahun, int $bulan): string
    {
        $rekap = $this->rekap->bulan($pelaku, $tahun, $bulan);
        $pengaturan = app(PengaturanSekolah::class);
        $sekarang = $this->waktuSekolah->sekarang()->locale('id');
        $npsn = trim((string) $pengaturan->npsn);
        $tempat = trim((string) $pengaturan->tempat_tanda_tangan);
        $tanggalCetak = $sekarang->translatedFormat('j F Y');

        return view('cetak.rekap-perpustakaan', [
            'rekap' => $rekap,
            'periode' => CarbonImmutable::parse($rekap['awal'])->locale('id')->translatedFormat('F Y'),
            'acuan' => CarbonImmutable::parse($rekap['tanggal_acuan'])->locale('id')->translatedFormat('j F Y'),
            'tempatTanggal' => $tempat === '' ? $tanggalCetak : "{$tempat}, {$tanggalCetak}",
            'kop' => [
                'baris' => array_values($pengaturan->kop_instansi),
                'nama_sekolah' => (string) $pengaturan->nama_sekolah,
                'keterangan' => implode(' · ', array_filter([trim((string) $pengaturan->alamat), $npsn === '' ? '' : "NPSN {$npsn}"], fn (string $bagian): bool => $bagian !== '')),
                'logo_kiri' => $this->dataUriLogo($pengaturan->logo_instansi),
                'logo_kanan' => $this->dataUriLogo($pengaturan->logo),
            ],
            'kepalaSekolah' => $this->penandaTangan($this->kepalaSekolah($pengaturan)),
            'petugas' => $this->penandaTangan($this->petugas->akunAdalahPetugas($pelaku) ? $pelaku->ptk : null),
        ])->render();
    }

    /**
     * Rekap sebagai PDF A4 tegak. PDF tidak disimpan; pemanggil langsung
     * mengirimkannya.
     *
     * @throws AuthorizationException bila pencetak tidak boleh melihat rekap
     * @throws InvalidArgumentException bila bulan tidak sah atau sesudah bulan berjalan
     */
    public function pdfDari(User $pelaku, int $tahun, int $bulan): string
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
        $dompdf->loadHtml($this->htmlDari($pelaku, $tahun, $bulan));
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * Nama file unduhan, mis. rekap-perpustakaan-2026-11.pdf.
     */
    public function namaFile(int $tahun, int $bulan): string
    {
        return sprintf('rekap-perpustakaan-%04d-%02d.pdf', $tahun, $bulan);
    }

    /**
     * PTK kepala sekolah yang menjabat dan masih aktif, atau null.
     */
    private function kepalaSekolah(PengaturanSekolah $pengaturan): ?Ptk
    {
        $id = $pengaturan->kepala_sekolah_ptk_id;

        if ($id === null) {
            return null;
        }

        $ptk = Ptk::query()->find($id);

        return $ptk !== null && $ptk->status === StatusPtk::Aktif ? $ptk : null;
    }

    /**
     * @return array{nama: ?string, nip: ?string}
     */
    private function penandaTangan(?Ptk $ptk): array
    {
        if ($ptk === null) {
            return ['nama' => null, 'nip' => null];
        }

        $nip = trim((string) $ptk->nip);

        return ['nama' => $ptk->nama_lengkap, 'nip' => $nip === '' ? null : $nip];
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
