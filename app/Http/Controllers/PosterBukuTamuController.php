<?php

namespace App\Http\Controllers;

use App\Domains\BukuTamu\Services\CetakBukuTamu;
use App\Domains\BukuTamu\Services\HakBukuTamu;
use App\Domains\Foundation\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Poster QR buku tamu (GET /buku-tamu/poster/pdf), satu halaman A4, untuk
 * operator. PDF tidak disimpan.
 */
class PosterBukuTamuController extends Controller
{
    public function __invoke(Request $request, HakBukuTamu $hak, CetakBukuTamu $cetak): Response
    {
        /** @var User $pengguna */
        $pengguna = $request->user();

        abort_unless($hak->bolehMengelola($pengguna), 403);

        return response($cetak->pdfPoster($pengguna), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'poster-buku-tamu.pdf'),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
