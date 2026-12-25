<?php

namespace App\Http\Controllers;

use App\Domains\BukuTamu\Services\CetakBukuTamu;
use App\Domains\BukuTamu\Services\HakBukuTamu;
use App\Domains\Foundation\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * PDF rekap bulanan buku tamu (GET /buku-tamu/rekap/{Y-m}/pdf) untuk
 * operator dan kepala sekolah. Hak diperiksa sebelum apa pun digambar.
 * Bulan tidak sah atau sesudah bulan berjalan dijawab 422. PDF tidak
 * disimpan.
 */
class RekapBukuTamuPdfController extends Controller
{
    public function __invoke(Request $request, string $bulan, HakBukuTamu $hak, CetakBukuTamu $cetak): Response
    {
        /** @var User $pengguna */
        $pengguna = $request->user();

        abort_unless($hak->bolehMelihat($pengguna), 403);

        [$tahun, $nomor] = array_map('intval', explode('-', $bulan));

        try {
            $berkas = $cetak->pdfRekap($pengguna, $tahun, $nomor);
        } catch (InvalidArgumentException $exception) {
            abort(422, $exception->getMessage());
        }

        return response($berkas, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, sprintf('rekap-buku-tamu-%04d-%02d.pdf', $tahun, $nomor)),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
