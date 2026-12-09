<?php

namespace App\Http\Controllers;

use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Foundation\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Foto bukti sebuah jurnal mengajar. Route-nya mewajibkan akun yang sudah
 * masuk dan tautan bertanda tangan (dibuat halaman jurnal, berlaku
 * sebentar); penontonnya diperiksa PertemuanKelasPolicy::lihatFoto. Hanya
 * path di dalam folder foto jurnal yang disajikan
 * (JurnalMengajarService::pathFotoUntukDisajikan).
 */
class FotoJurnalController extends Controller
{
    public function __invoke(Request $request, PertemuanKelas $pertemuanKelas, JurnalMengajarService $jurnalMengajar): StreamedResponse
    {
        /** @var User $penonton */
        $penonton = $request->user();

        abort_unless($penonton->can('lihatFoto', $pertemuanKelas), 403);

        $path = $jurnalMengajar->pathFotoUntukDisajikan($pertemuanKelas);

        abort_if($path === null, 404);

        return Storage::disk(JurnalMengajarService::FOTO_DISK)->response($path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
