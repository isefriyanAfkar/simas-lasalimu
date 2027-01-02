<?php

namespace App\Domains\Foundation\Services;

use finfo;
use GdImage;

/**
 * Satu-satunya pemroses foto unggahan (bukti mengajar, foto halaman depan,
 * kelak juga foto siswa hasil migrasi). Menerima isi berkas JPG, PNG, atau WebP dan
 * menghasilkan JPEG baru lewat GD:
 *
 * - ditolak (FotoTidakSah, pesan aman ditampilkan) kalau lebih dari
 *   MAKS_BYTE, bukan JPG/PNG/WebP menurut isinya (bukan nama berkas),
 *   lebih dari MAKS_PIKSEL (diperiksa dari kepala berkas sebelum dibuka,
 *   supaya memori server tidak habis), atau tidak bisa dibuka;
 * - JPEG diputar dan dicerminkan menurut Orientation EXIF (1 sampai 8),
 *   sehingga foto dari HP tampil tegak; ini butuh ekstensi exif PHP, dan
 *   tanpa ekstensi itu foto JPEG ditolak dengan pesan untuk admin, tidak
 *   diam-diam dibiarkan miring;
 * - dikecilkan sampai sisi terpanjangnya SISI_TERPANJANG px, tidak pernah
 *   diperbesar; latar transparan (PNG, WebP) menjadi putih;
 * - disimpan ulang sebagai JPEG KUALITAS. GD tidak membawa EXIF, tetapi
 *   menulis komentar "CREATOR: gd-jpeg"; karena itu semua segmen APP1–APP15
 *   dan komentar dibuang dari hasilnya, sehingga yang tersisa hanya JFIF
 *   (APP0) dan data gambar. Tidak ada GPS, merek kamera, waktu, atau
 *   komentar yang ikut.
 *
 * Tidak menyimpan apa pun; pemakainya yang menyimpan hasilnya di folder
 * miliknya. Memorinya sekitar 4 MB per megapiksel foto asli, ditambah hasil
 * dan isi berkasnya; pemakai yang berjalan bersama beban lain boleh menolak
 * resolusi yang lebih kecil daripada MAKS_PIKSEL.
 */
class PemrosesFoto
{
    public const int SISI_TERPANJANG = 1280;

    public const int KUALITAS = 80;

    public const int MAKS_BYTE = 15 * 1024 * 1024;

    public const int MAKS_PIKSEL = 40_000_000;

    /**
     * Pesan untuk foto yang lebih dari MAKS_BYTE, sama di mana pun
     * penolakannya terjadi (sebelum unggah, di unggahan sementara Livewire,
     * atau di sini).
     */
    public const string PESAN_TERLALU_BESAR = 'Foto terlalu besar. Batasnya 15 MB.';

    /**
     * @var list<string>
     */
    private const array JENIS = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * @throws FotoTidakSah
     */
    public function proses(string $isi): string
    {
        if (strlen($isi) > self::MAKS_BYTE) {
            throw new FotoTidakSah(self::PESAN_TERLALU_BESAR);
        }

        $jenis = (new finfo(FILEINFO_MIME_TYPE))->buffer($isi);

        if (! in_array($jenis, self::JENIS, true)) {
            throw new FotoTidakSah('Foto harus berupa JPG, PNG, atau WebP.');
        }

        $ukuran = @getimagesizefromstring($isi);

        if ($ukuran !== false && $ukuran[0] * $ukuran[1] > self::MAKS_PIKSEL) {
            throw new FotoTidakSah('Resolusi foto terlalu besar. Paling besar 40 megapiksel.');
        }

        $orientasi = $jenis === 'image/jpeg' ? $this->orientasi($isi) : 1;
        $gambar = $ukuran === false ? false : @imagecreatefromstring($isi);

        if (! $gambar instanceof GdImage) {
            throw new FotoTidakSah('Foto tidak bisa dibaca. Ambil atau pilih foto lagi.');
        }

        // Kecilkan dulu: memutar membuat salinan kedua seukuran gambar.
        $gambar = $this->putar($this->kecilkan($gambar), $orientasi);

        ob_start();
        imagejpeg($gambar, null, self::KUALITAS);

        return $this->buangMetadata((string) ob_get_clean());
    }

    /**
     * Orientation EXIF sebuah JPEG (1 sampai 8), 1 kalau tidak ada.
     */
    private function orientasi(string $jpeg): int
    {
        if (! function_exists('exif_read_data')) {
            throw new FotoTidakSah('Server belum bisa membaca arah foto (ekstensi PHP exif belum aktif). Hubungi admin.');
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($jpeg));
        $orientasi = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientasi >= 1 && $orientasi <= 8 ? $orientasi : 1;
    }

    /**
     * Memutar dan mencerminkan gambar supaya tampil seperti yang dimaksud
     * Orientation EXIF. imagerotate memutar berlawanan arah jarum jam.
     */
    private function putar(GdImage $gambar, int $orientasi): GdImage
    {
        if (in_array($orientasi, [2, 4, 5, 7], true)) {
            imageflip($gambar, $orientasi === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        $sudut = match ($orientasi) {
            3 => 180,
            6, 7 => 270,
            5, 8 => 90,
            default => 0,
        };

        if ($sudut === 0) {
            return $gambar;
        }

        $hasil = imagerotate($gambar, $sudut, 0);

        return $hasil instanceof GdImage ? $hasil : $gambar;
    }

    /**
     * Gambar baru berlatar putih dengan sisi terpanjang paling banyak
     * SISI_TERPANJANG px.
     */
    private function kecilkan(GdImage $gambar): GdImage
    {
        $lebar = imagesx($gambar);
        $tinggi = imagesy($gambar);
        $skala = min(1.0, self::SISI_TERPANJANG / max($lebar, $tinggi));
        $lebarBaru = max(1, (int) round($lebar * $skala));
        $tinggiBaru = max(1, (int) round($tinggi * $skala));

        $hasil = imagecreatetruecolor($lebarBaru, $tinggiBaru);
        imagefill($hasil, 0, 0, (int) imagecolorallocate($hasil, 255, 255, 255));
        imagecopyresampled($hasil, $gambar, 0, 0, 0, 0, $lebarBaru, $tinggiBaru, $lebar, $tinggi);

        return $hasil;
    }

    /**
     * Membuang segmen APP1–APP15 dan komentar dari JPEG, menyisakan SOI,
     * JFIF (APP0), tabel, kepala gambar, dan seluruh data sejak SOS.
     */
    private function buangMetadata(string $jpeg): string
    {
        $hasil = substr($jpeg, 0, 2);
        $posisi = 2;
        $panjang = strlen($jpeg);

        while ($posisi + 4 <= $panjang && $jpeg[$posisi] === "\xFF") {
            $penanda = ord($jpeg[$posisi + 1]);

            if ($penanda === 0xDA) {
                break;
            }

            $ukuranSegmen = 2 + unpack('n', substr($jpeg, $posisi + 2, 2))[1];

            if (! (($penanda >= 0xE1 && $penanda <= 0xEF) || $penanda === 0xFE)) {
                $hasil .= substr($jpeg, $posisi, $ukuranSegmen);
            }

            $posisi += $ukuranSegmen;
        }

        return $hasil.substr($jpeg, $posisi);
    }
}
