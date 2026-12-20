<?php

namespace App\Http\Controllers;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Services\CetakRekapPerpustakaan;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * PDF rekap bulanan Perpustakaan (/perpustakaan/rekap/{Y-m}/pdf), dibuka di
 * tab baru dari halaman Rekap Perpustakaan panel guru atau admin. Route
 * mewajibkan akun yang sudah masuk; hak ditentukan lagi di sini lewat
 * PetugasPerpustakaan::bolehMelihatRekap (petugas, kepala sekolah yang
 * menjabat, operator, super admin), dipanggil langsung agar gate super
 * admin tidak melewatinya, sebelum apa pun digambar. Bulan yang tidak sah
 * atau sesudah bulan berjalan dijawab 422. Respons tidak boleh disimpan
 * cache dan PDF tidak disimpan di server.
 */
class RekapPerpustakaanPdfController extends Controller
{
    public function __invoke(Request $request, string $bulan, PetugasPerpustakaan $petugas, CetakRekapPerpustakaan $cetak): Response
    {
        /** @var User $pengguna */
        $pengguna = $request->user();

        abort_unless($petugas->bolehMelihatRekap($pengguna), 403);

        [$tahun, $nomor] = array_map('intval', explode('-', $bulan));

        try {
            $berkas = $cetak->pdfDari($pengguna, $tahun, $nomor);
        } catch (InvalidArgumentException $exception) {
            abort(422, $exception->getMessage());
        }

        return response($berkas, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $cetak->namaFile($tahun, $nomor)),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
