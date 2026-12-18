<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Tautan lama /verifikasi/laporan/{uuid} dari aplikasi SIMAS sebelumnya:
 * halaman statis yang menyatakan dokumen itu tidak dapat diverifikasi lagi.
 * Sengaja tidak membuka database sama sekali (tanpa nama sekolah, tanpa
 * sesi; rute ini lepas dari middleware sesi) dan tidak dibatasi throttle.
 * uuid tidak dibaca.
 */
class VerifikasiLaporanLamaController extends Controller
{
    public const string TEKS = 'Dokumen ini diterbitkan aplikasi SIMAS lama sebelum Juli 2027 dan tidak dapat diverifikasi lagi. Hubungi sekolah.';

    public function __invoke(string $uuid): Response
    {
        return response()->view('verifikasi.laporan-lama', ['teks' => self::TEKS]);
    }
}
