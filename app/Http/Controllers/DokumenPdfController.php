<?php

namespace App\Http\Controllers;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Policies\DokumenResmiPolicy;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\PdfDokumenResmi;
use App\Domains\Foundation\Services\SalinanTidakSah;
use App\Domains\Foundation\Services\SidikDibuka;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * PDF sebuah dokumen resmi, dibuka di tab baru dari panel guru atau admin.
 * Route-nya mewajibkan akun yang sudah masuk dan aktif; hak melihat
 * ditentukan DokumenResmiPolicy::view (jenis dokumennya), dipanggil
 * langsung agar gate super admin Shield tidak melewatinya. Isi PDF dari
 * PdfDokumenResmi: pratinjau DRAF tanpa QR sebelum disetujui, salinan beku
 * dengan QR sesudahnya. Bila yang membuka kepala sekolah yang berhak
 * menyetujui dan dokumennya Menunggu, sidik pratinjau yang baru digambar
 * dicatat di sesi (SidikDibuka) sebagai satu-satunya sidik yang boleh
 * disetujui. Respons tidak boleh disimpan cache.
 */
class DokumenPdfController extends Controller
{
    public function __invoke(Request $request, DokumenResmi $dokumenResmi, DokumenResmiPolicy $policy, PdfDokumenResmi $pdf, DokumenResmiService $dokumenService, SidikDibuka $sidikDibuka): Response
    {
        /** @var User $pengguna */
        $pengguna = $request->user();

        abort_unless($pengguna->status_aktif && $policy->view($pengguna, $dokumenResmi), 403);

        try {
            $berkas = $pdf->untuk($dokumenResmi);
        } catch (ValidationException $exception) {
            abort(422, (string) collect($exception->errors())->flatten()->first());
        } catch (SalinanTidakSah) {
            abort(409, SalinanTidakSah::PESAN_LAYAR);
        }

        if ($berkas['sidik'] !== null && $dokumenResmi->status === StatusDokumen::Menunggu && $dokumenService->akunKepalaSekolah($pengguna)) {
            $sidikDibuka->catat($dokumenResmi, $berkas['sidik']);
        }

        return response($berkas['isi'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $berkas['nama_file'], $this->namaAscii($berkas['nama_file'])),
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function namaAscii(string $nama): string
    {
        return str_replace(['%', '/', '\\'], '-', (string) preg_replace('/[^\x20-\x7e]/', '', $nama)) ?: 'dokumen.pdf';
    }
}
