<?php

namespace App\Http\Controllers;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Models\SuratMasuk;
use App\Domains\Persuratan\Services\SuratMasukService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pindaian sebuah surat masuk. Route-nya mewajibkan akun yang sudah masuk;
 * penontonnya diperiksa SuratMasukPolicy::lihatPindaian (siapa yang boleh
 * melihat register). Hanya path di folder pindaian milik SuratMasukService
 * yang disajikan (pathPindaianUntukDisajikan), jenisnya dari isi berkas
 * (mimePindaian), dan tidak pernah lewat URL publik. Berkas ditampilkan
 * inline dengan nama aman yang dibuat dari nomor agenda, tanpa cache.
 */
class PindaianSuratMasukController extends Controller
{
    private const array EKSTENSI = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __invoke(Request $request, SuratMasuk $suratMasuk, SuratMasukService $suratMasukService): StreamedResponse
    {
        /** @var User $penonton */
        $penonton = $request->user();

        abort_unless($penonton->status_aktif && $penonton->can('lihatPindaian', $suratMasuk), 403);

        $path = $suratMasukService->pathPindaianUntukDisajikan($suratMasuk);
        $mime = $path === null ? null : $suratMasukService->mimePindaian($path);

        abort_if($path === null || $mime === null, 404);

        $nama = sprintf('surat-masuk-%d-%03d.%s', $suratMasuk->tahun, $suratMasuk->urut, self::EKSTENSI[$mime]);

        return Storage::disk(SuratMasukService::DISK)->response($path, $nama, [
            'Content-Type' => $mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
