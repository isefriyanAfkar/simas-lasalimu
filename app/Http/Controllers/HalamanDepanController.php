<?php

namespace App\Http\Controllers;

use App\Domains\HalamanDepan\Services\IsiHalamanDepan;
use Illuminate\Http\Response;

/**
 * Halaman depan publik. Selama mesin pencari belum diizinkan, jawabannya
 * membawa header noindex selain meta di halamannya.
 */
class HalamanDepanController extends Controller
{
    public function __invoke(IsiHalamanDepan $isiHalamanDepan): Response
    {
        $isi = $isiHalamanDepan->untukPublik();
        $respons = response()->view('halaman-depan.index', $isi);

        return $isi['bolehDiindeks'] ? $respons : $respons->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
