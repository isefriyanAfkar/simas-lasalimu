<?php

namespace App\Http\Controllers;

use App\Domains\BukuTamu\Enums\JenisTamu;
use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\BukuTamu\Services\PembatasKirimanTamu;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Formulir publik buku tamu (/tamu), tanpa login, dirancang untuk HP. Tidak
 * menampilkan data tamu lain di halaman mana pun. Isi formulir tidak pernah
 * ditulis ke log. Penyimpanan dan aturannya di BukuTamuService; di sini hanya
 * batas kiriman, kolom jebakan bot, dan jawabannya.
 *
 * Kiriman yang ditolak (validasi, token kedaluwarsa, batas kiriman, galat
 * simpan) dijawab langsung dengan formulir berisi pesan dan isian tamu, bukan
 * pengalihan dengan data flash: permintaan lain di sesi yang sama (misalnya
 * tab admin) bisa memakai habis data flash sebelum halaman formulir dimuat.
 */
class FormulirTamuController extends Controller
{
    /**
     * Kolom yang tidak terlihat manusia; bot yang mengisinya diabaikan.
     */
    public const string KOLOM_JEBAKAN = 'situs_web';

    /**
     * Dua kali batas kolom terpanjang, supaya isian yang sedikit kelebihan
     * tetap bisa diperbaiki tamu.
     */
    private const int PANJANG_ISIAN_LAMA = 2000;

    private const array KOLOM = ['jenis', 'nama', 'asal', 'nama_siswa', 'kelas', 'keperluan', 'nomor_hp', 'saran', 'jumlah_orang', 'nama_anggota'];

    public function tampil(Request $request, BukuTamuService $bukuTamu): Response
    {
        if (! $bukuTamu->formulirDibuka()) {
            return $this->halaman('tamu.ditutup', ['pesan' => BukuTamuService::PESAN_DITUTUP]);
        }

        return $this->formulir(['jenis' => $request->query('sebagai')]);
    }

    public function kirim(Request $request, BukuTamuService $bukuTamu, PembatasKirimanTamu $pembatas): Response|RedirectResponse
    {
        if (! $pembatas->boleh((string) $request->ip())) {
            return $this->tolak($request, ['formulir' => ['Terlalu banyak kiriman dari jaringan ini. Isian Anda belum tersimpan. Tunggu sekitar 10 menit lalu tekan Kirim lagi, atau hubungi petugas.']], 429);
        }

        if (filled($request->input(self::KOLOM_JEBAKAN))) {
            return redirect()->route('tamu.terima-kasih');
        }

        try {
            $bukuTamu->catat($request->only(self::KOLOM));
        } catch (ValidationException $exception) {
            return $this->tolak($request, $exception->errors(), 422);
        } catch (QueryException $exception) {
            // Pesan QueryException memuat isian tamu, jadi hanya kode galatnya yang dilaporkan.
            report(new RuntimeException('Buku tamu: gagal menyimpan kiriman (SQLSTATE '.$exception->getCode().').'));

            return $this->tolak($request, ['formulir' => ['Maaf, isian belum tersimpan. Silakan coba kirim sekali lagi.']], 503);
        }

        return redirect()->route('tamu.terima-kasih');
    }

    public function terimaKasih(): Response
    {
        return $this->halaman('tamu.terima-kasih');
    }

    /**
     * Token sesi kedaluwarsa atau tidak cocok (419), dipanggil dari
     * bootstrap/app.php. Formulir yang dikirim balik memakai token sesi yang
     * sekarang, sehingga kirim ulang berhasil.
     */
    public function tolakTokenKedaluwarsa(Request $request): Response
    {
        return $this->tolak($request, ['formulir' => ['Halaman sudah terlalu lama terbuka. Isian Anda belum tersimpan. Silakan periksa lalu tekan Kirim sekali lagi.']], 419);
    }

    /**
     * Isian yang ditampilkan kembali hanya kolom formulir, hanya teks, dan
     * paling panjang PANJANG_ISIAN_LAMA huruf, supaya kiriman rekayasa tidak
     * membengkakkan halaman.
     *
     * @param  array<string, array<int, string>>  $galat
     */
    private function tolak(Request $request, array $galat, int $status): Response
    {
        if (! app(BukuTamuService::class)->formulirDibuka()) {
            return $this->halaman('tamu.ditutup', ['pesan' => BukuTamuService::PESAN_DITUTUP], 403);
        }

        $isian = array_filter(
            $request->only(self::KOLOM),
            fn (mixed $nilai): bool => is_string($nilai) && mb_strlen($nilai) <= self::PANJANG_ISIAN_LAMA,
        );

        return $this->formulir($isian, $galat, $status);
    }

    /**
     * @param  array<string, mixed>  $isian
     * @param  array<string, array<int, string>>  $galat
     */
    private function formulir(array $isian = [], array $galat = [], int $status = 200): Response
    {
        $jenis = $isian['jenis'] ?? null;

        return $this->halaman('tamu.formulir', [
            'isian' => $isian,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($galat)),
            'jenisTerpilih' => is_string($jenis) ? JenisTamu::tryFrom($jenis) : null,
            'daftarJenis' => JenisTamu::cases(),
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function halaman(string $tampilan, array $data = [], int $status = 200): Response
    {
        return response()->view($tampilan, $data + ['namaSekolah' => app(PengaturanSekolah::class)->nama_sekolah], $status)
            ->header('Cache-Control', 'no-store, private');
    }
}
