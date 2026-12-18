<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * PDF sebuah dokumen resmi untuk dibuka di layar (DokumenPdfController).
 *
 * - Disetujui: dari salinan beku persetujuan yang sah (sidiknya dihitung
 *   ulang lebih dulu), dengan QR berisi alamat verifikasi absolut dari
 *   kode verifikasi persetujuan itu.
 * - Status lain (draf, menunggu, ditolak, dicabut): pratinjau DRAF tanpa
 *   QR, dengan nama kepala sekolah yang menjabat saat itu. QR tidak pernah
 *   dibuat untuk dokumen yang tidak sedang disetujui.
 */
class PdfDokumenResmi
{
    public function __construct(
        private DokumenResmiService $dokumenResmi,
        private DaftarJenisDokumen $daftarJenis,
        private GambarQr $gambarQr,
        private AlamatVerifikasi $alamatVerifikasi,
    ) {}

    /**
     * sidik adalah sidik pratinjau yang digambar pada pemanggilan ini
     * (null untuk salinan beku dokumen Disetujui).
     *
     * @return array{isi: string, nama_file: string, sidik: string|null}
     *
     * @throws ValidationException bila isi dokumen belum bisa disusun atau kepala sekolah belum diatur
     * @throws RuntimeException bila salinan tersimpan tidak cocok dengan sidiknya atau persetujuan sah hilang
     */
    public function untuk(DokumenResmi $dokumen): array
    {
        $jenis = $this->daftarJenis->ambil($dokumen->jenis);

        if ($dokumen->status === StatusDokumen::Disetujui) {
            $persetujuan = $this->dokumenResmi->persetujuanSah($dokumen)
                ?? throw new RuntimeException('Dokumen berstatus disetujui tetapi persetujuan yang sah tidak ditemukan. Hubungi admin.');
            $salinan = $this->dokumenResmi->salinanTerverifikasi($persetujuan);
            $qr = $this->gambarQr->png($this->alamatVerifikasi->urlUntuk($persetujuan->kode_verifikasi));

            return ['isi' => $jenis->pdf($salinan, $qr, false), 'nama_file' => $jenis->namaFile($salinan, false), 'sidik' => null];
        }

        $pratinjau = $this->dokumenResmi->pratinjau($dokumen);

        return ['isi' => $jenis->pdf($pratinjau->salinan, null, true), 'nama_file' => $jenis->namaFile($pratinjau->salinan, true), 'sidik' => $pratinjau->sidik];
    }
}
