<?php

namespace App\Domains\BukuTamu\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Foundation\Services\WaktuSekolah;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Cetakan buku tamu: rekap bulanan (angka per golongan dan daftar tamu) dan
 * poster QR satu halaman. Cetakan sistem biasa, bukan dokumen resmi. Isian
 * tamu selalu dicetak lewat {{ }} (teks biasa). PDF tidak disimpan.
 */
class CetakBukuTamu
{
    /**
     * Batas daftar tamu di PDF rekap. dompdf kehabisan memori (256M) pada
     * sekitar 1.000 baris pendek atau 500 baris panjang, sehingga angkanya
     * pun tidak bisa dicetak; angka per golongan tidak ikut dibatasi.
     */
    public const int BARIS_DAFTAR_MAKSIMUM = 300;

    public const int HURUF_KEPERLUAN_MAKSIMUM = 150;

    public function __construct(
        private RekapBukuTamu $rekap,
        private KopBukuTamu $kop,
        private GambarQr $gambarQr,
        private HakBukuTamu $hak,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function htmlRekap(User $pelaku, int $tahun, int $bulan): string
    {
        $rekap = $this->rekap->bulan($pelaku, $tahun, $bulan);
        $tidakDimuat = max(0, count($rekap['tamu']) - self::BARIS_DAFTAR_MAKSIMUM);
        $rekap['tamu'] = array_map(
            fn (array $tamu): array => ['keperluan' => Str::limit($tamu['keperluan'], self::HURUF_KEPERLUAN_MAKSIMUM, '…')] + $tamu,
            array_slice($rekap['tamu'], 0, self::BARIS_DAFTAR_MAKSIMUM),
        );

        return view('cetak.rekap-buku-tamu', [
            'rekap' => $rekap,
            'tidakDimuat' => $tidakDimuat,
            'periode' => CarbonImmutable::parse($rekap['awal'])->locale('id')->translatedFormat('F Y'),
            'dicetak' => $this->waktuSekolah->sekarang()->locale('id')->translatedFormat('j F Y'),
            'kop' => $this->kop->kop(),
        ])->render();
    }

    /**
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function pdfRekap(User $pelaku, int $tahun, int $bulan): string
    {
        return $this->pdf($this->htmlRekap($pelaku, $tahun, $bulan));
    }

    /**
     * Alamat formulir yang dicetak di poster: APP_URL, bukan host permintaan.
     */
    public function alamatFormulir(): string
    {
        return rtrim(trim((string) config('app.url')), '/').'/tamu';
    }

    /**
     * @throws AuthorizationException bila bukan operator
     */
    public function htmlPoster(User $pelaku): string
    {
        if (! $this->hak->bolehMengelola($pelaku)) {
            throw new AuthorizationException('Anda tidak boleh mencetak poster buku tamu.');
        }

        $alamat = $this->alamatFormulir();

        return view('cetak.poster-buku-tamu', [
            'kop' => $this->kop->kop(),
            'alamat' => $alamat,
            'qr' => $this->gambarQr->png($alamat),
        ])->render();
    }

    /**
     * @throws AuthorizationException
     */
    public function pdfPoster(User $pelaku): string
    {
        return $this->pdf($this->htmlPoster($pelaku));
    }

    private function pdf(string $html): string
    {
        $folder = storage_path('app/dompdf-font');
        File::ensureDirectoryExists($folder);

        $options = new Options;
        $options->setDefaultFont('Helvetica');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setFontDir($folder);
        $options->setFontCache($folder);

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->loadHtml($html);
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
