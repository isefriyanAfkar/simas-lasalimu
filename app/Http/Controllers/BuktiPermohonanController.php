<?php

namespace App\Http\Controllers;

use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Services\BuktiPermohonan;
use App\Domains\Foundation\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bukti sebuah permohonan izin atau sakit. Route-nya mewajibkan akun yang
 * sudah masuk; penontonnya diperiksa PermohonanPresensiPolicy::lihatBukti
 * (wali kelas aktif siswa saat ini, operator, super admin). Hanya berkas sah
 * menurut BuktiPermohonan::mime yang disajikan, inline, dengan nama aman dari
 * nomor permohonan dan tanpa cache.
 */
class BuktiPermohonanController extends Controller
{
    private const array EKSTENSI = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __invoke(Request $request, PermohonanPresensi $permohonanPresensi, BuktiPermohonan $bukti): StreamedResponse
    {
        /** @var User $penonton */
        $penonton = $request->user();

        // Super admin lolos policy lewat Gate::before, jadi status akunnya diperiksa di sini.
        abort_unless($penonton->status_aktif && $penonton->can('lihatBukti', $permohonanPresensi), 403);

        $path = $permohonanPresensi->bukti_path;
        $mime = $bukti->mime($path);

        abort_if($path === null || $mime === null, 404);

        return Storage::disk(BuktiPermohonan::DISK)->response($path, "bukti-permohonan-{$permohonanPresensi->getKey()}.".self::EKSTENSI[$mime], [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
