<?php

namespace App\Http\Controllers;

use App\Domains\Foundation\Enums\StatusVerifikasi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Policies\DokumenResmiPolicy;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Halaman verifikasi publik dokumen resmi, tujuan QR (GET /verifikasi/{kode}).
 * Tanpa login; menampilkan status (Sah, Dicabut, Tidak ditemukan) dan kolom
 * aman jenis dokumen dari DokumenResmiService::verifikasi, tidak pernah data
 * pribadi maupun alasan pencabutan. Tombol "Buka dokumen" hanya muncul bila
 * pengunjung sedang masuk, aktif, dan berhak melihat dokumen itu
 * (DokumenResmiPolicy::view dipanggil langsung agar gate super admin Shield
 * tidak melewatinya, seperti di DokumenPdfController). Dibatasi throttle
 * verifikasi; respons tidak boleh disimpan cache karena statusnya bisa
 * berubah.
 */
class VerifikasiDokumenController extends Controller
{
    public function __invoke(Request $request, string $kode, DokumenResmiService $service, DokumenResmiPolicy $policy): Response
    {
        $hasil = $service->verifikasi($kode);
        $pengguna = $request->user();
        $urlBuka = null;

        if ($hasil->dokumen !== null && $pengguna instanceof User && $pengguna->status_aktif && $policy->view($pengguna, $hasil->dokumen)) {
            $urlBuka = route('dokumen.pdf', $hasil->dokumen);
        }

        return response()->view('verifikasi.dokumen', [
            'hasil' => $hasil,
            'namaSekolah' => app(PengaturanSekolah::class)->nama_sekolah,
            'urlBuka' => $urlBuka,
        ], $hasil->status === StatusVerifikasi::TidakDitemukan ? 404 : 200)
            ->header('Cache-Control', 'no-store, private');
    }
}
