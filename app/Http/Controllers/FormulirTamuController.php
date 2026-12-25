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
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Formulir publik buku tamu (/tamu), tanpa login, dirancang untuk HP. Tidak
 * menampilkan data tamu lain di halaman mana pun. Isi formulir tidak pernah
 * ditulis ke log. Penyimpanan dan aturannya di BukuTamuService; di sini hanya
 * batas kiriman, kolom jebakan bot, dan pengalihan.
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

        $pilihan = $request->session()->getOldInput('jenis', $request->query('sebagai'));

        return $this->halaman('tamu.formulir', [
            'jenisTerpilih' => is_string($pilihan) ? JenisTamu::tryFrom($pilihan) : null,
            'daftarJenis' => JenisTamu::cases(),
        ]);
    }

    public function kirim(Request $request, BukuTamuService $bukuTamu, PembatasKirimanTamu $pembatas): Response|RedirectResponse
    {
        if (! $pembatas->boleh((string) $request->ip())) {
            return $this->halaman('tamu.ditutup', [
                'pesan' => 'Terlalu banyak kiriman dari jaringan ini. Tunggu sekitar 10 menit lalu coba lagi, atau hubungi petugas.',
            ], 429);
        }

        if (filled($request->input(self::KOLOM_JEBAKAN))) {
            return redirect()->route('tamu.terima-kasih');
        }

        try {
            $bukuTamu->catat($request->only(self::KOLOM));
        } catch (ValidationException $exception) {
            return $this->kembali($request)->withErrors($exception->errors());
        } catch (QueryException $exception) {
            // Pesan QueryException memuat isian tamu, jadi hanya kode galatnya yang dilaporkan.
            report(new RuntimeException('Buku tamu: gagal menyimpan kiriman (SQLSTATE '.$exception->getCode().').'));

            return $this->kembali($request)->withErrors(['formulir' => 'Maaf, isian belum tersimpan. Silakan coba kirim sekali lagi.']);
        }

        return redirect()->route('tamu.terima-kasih');
    }

    public function terimaKasih(): Response
    {
        return $this->halaman('tamu.terima-kasih');
    }

    /**
     * Isian lama yang boleh disimpan di sesi: hanya kolom formulir, hanya
     * teks, dan paling panjang PANJANG_ISIAN_LAMA huruf, supaya kiriman
     * rekayasa tidak merusak halaman atau membengkakkan tabel sesi (dan
     * lewat galatnya, log). Dipakai juga untuk sesi kedaluwarsa
     * (bootstrap/app.php).
     *
     * @return array<string, string>
     */
    public static function isianLama(Request $request): array
    {
        return array_filter(
            $request->only(self::KOLOM),
            fn (mixed $nilai): bool => is_string($nilai) && mb_strlen($nilai) <= self::PANJANG_ISIAN_LAMA,
        );
    }

    private function kembali(Request $request): RedirectResponse
    {
        return redirect()->route('tamu')->withInput(self::isianLama($request));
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
