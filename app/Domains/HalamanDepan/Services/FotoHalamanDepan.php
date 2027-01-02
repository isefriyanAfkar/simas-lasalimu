<?php

namespace App\Domains\HalamanDepan\Services;

use App\Domains\Foundation\Services\FotoTidakSah;
use App\Domains\Foundation\Services\PemrosesFoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Berkas foto halaman depan di disk public. Unggahan selalu diproses ulang
 * oleh PemrosesFoto (tegak, paling panjang 1280 px, tanpa metadata termasuk
 * lokasi) sebelum ditulis; berkas asli tidak pernah masuk folder publik.
 * Resolusi paling besar MAKS_PIKSEL (25 megapiksel), lebih kecil daripada
 * batas PemrosesFoto, karena permintaan panel admin sendiri sudah memakai
 * memori. Hanya berkas langsung di FOLDER yang boleh dihapus.
 */
class FotoHalamanDepan
{
    public const string DISK = 'public';

    public const string FOLDER = 'halaman-depan';

    public const int MAKS_PIKSEL = 25_000_000;

    public function __construct(private PemrosesFoto $pemrosesFoto) {}

    /**
     * @return string path foto baru di DISK
     *
     * @throws FotoTidakSah
     */
    public function simpan(UploadedFile $unggahan): string
    {
        if ($unggahan->getSize() > PemrosesFoto::MAKS_BYTE) {
            throw new FotoTidakSah(PemrosesFoto::PESAN_TERLALU_BESAR);
        }

        $isi = (string) $unggahan->get();
        $ukuran = @getimagesizefromstring($isi);

        if ($ukuran !== false && $ukuran[0] * $ukuran[1] > self::MAKS_PIKSEL) {
            throw new FotoTidakSah('Resolusi foto terlalu besar. Paling besar 25 megapiksel. Perkecil foto itu atau turunkan resolusi kamera.');
        }

        $path = self::FOLDER.'/'.Str::uuid().'.jpg';

        if (! Storage::disk(self::DISK)->put($path, $this->pemrosesFoto->proses($isi))) {
            throw new FotoTidakSah('Foto tidak bisa disimpan di server. Hubungi admin.');
        }

        return $path;
    }

    public function hapus(string $path): void
    {
        if (preg_match('#\A'.self::FOLDER.'/[^/\\\\]+\z#', $path) === 1) {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
