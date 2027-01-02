<?php

namespace App\Domains\HalamanDepan\Services;

use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;

/**
 * Menyusun isi halaman depan publik. Hanya membaca.
 *
 * Setiap sumber dibaca terpisah: pengaturan yang belum ada atau database yang
 * gagal dianggap kosong dan galatnya dilaporkan, sehingga halaman tetap
 * terbuka dengan header, "Masuk SIMAS", dan layanan.
 *
 * Bagian tanpa isi tidak dimuat, dan menu serta kartu akses cepat hanya
 * menuju bagian yang ada. Tidak ada data siswa di sini.
 */
class IsiHalamanDepan
{
    public function __construct(private BukuTamuService $bukuTamu) {}

    /**
     * @return array{namaSekolah: string, logo: ?string, urlMasuk: string, urlMasukGuru: string, bukuTamuDibuka: bool, kontak: ?array{baris: list<array{label: string, teks: string, tautan: ?string}>, peta: ?string}, menu: array<string, string>, aksesCepat: list<array{judul: string, teks: string, tautan: string}>, deskripsi: string, gambarBagikan: ?string, bolehDiindeks: bool}
     */
    public function untukPublik(): array
    {
        $sekolah = $this->sekolah();
        $isian = $this->isianHalaman();
        $bukuTamuDibuka = rescue(fn (): bool => $this->bukuTamu->formulirDibuka(), false);
        $kontak = $this->kontak($sekolah, $isian);
        $urlMasuk = (string) Filament::getPanel('admin')->getLoginUrl();

        $menu = ['Layanan' => '#layanan'];
        $aksesCepat = [];

        if ($kontak !== null) {
            $menu['Kontak'] = '#kontak';
            $aksesCepat[] = ['judul' => 'Kontak sekolah', 'teks' => 'Alamat dan cara menghubungi sekolah', 'tautan' => '#kontak'];
        }

        if ($bukuTamuDibuka) {
            $aksesCepat[] = ['judul' => 'Isi Buku Tamu', 'teks' => 'Terbuka untuk umum, langsung dari HP', 'tautan' => route('tamu')];
        }

        $aksesCepat[] = ['judul' => 'Masuk SIMAS', 'teks' => 'Untuk guru dan petugas', 'tautan' => $urlMasuk];

        return [
            'namaSekolah' => $sekolah['nama'],
            'logo' => $sekolah['logo'],
            'urlMasuk' => $urlMasuk,
            'urlMasukGuru' => (string) Filament::getPanel('guru')->getLoginUrl(),
            'bukuTamuDibuka' => $bukuTamuDibuka,
            'kontak' => $kontak,
            'menu' => $menu,
            'aksesCepat' => $aksesCepat,
            'deskripsi' => $isian['slide1_teks'] ?? "Situs resmi {$sekolah['nama']}",
            'gambarBagikan' => null,
            'bolehDiindeks' => (bool) config('simas.izinkan_mesin_pencari'),
        ];
    }

    /**
     * @return array{nama: string, alamat: ?string, telepon: ?string, email: ?string, logo: ?string}
     */
    private function sekolah(): array
    {
        $kosong = ['nama' => (string) config('app.name'), 'alamat' => null, 'telepon' => null, 'email' => null, 'logo' => null];

        return rescue(function () use ($kosong): array {
            $pengaturan = app(PengaturanSekolah::class);
            $disk = Storage::disk(PengaturanSekolahService::LOGO_DISK);
            $logo = $pengaturan->logo;

            return [
                'nama' => filled($pengaturan->nama_sekolah) ? $pengaturan->nama_sekolah : $kosong['nama'],
                'alamat' => $pengaturan->alamat ?: null,
                'telepon' => $pengaturan->telepon ?: null,
                'email' => $pengaturan->email ?: null,
                // Berkas yang hilang dianggap tidak ada, supaya tidak tampil gambar rusak.
                'logo' => filled($logo) && $disk->exists($logo) ? $disk->url($logo) : null,
            ];
        }, $kosong);
    }

    /**
     * @return array<string, mixed> kosong bila pengaturan belum bisa dibaca
     */
    private function isianHalaman(): array
    {
        return rescue(fn (): array => app(PengaturanHalamanDepan::class)->toArray(), []);
    }

    /**
     * @param  array{nama: string, alamat: ?string, telepon: ?string, email: ?string, logo: ?string}  $sekolah
     * @param  array<string, mixed>  $isian
     * @return ?array{baris: list<array{label: string, teks: string, tautan: ?string}>, peta: ?string}
     */
    private function kontak(array $sekolah, array $isian): ?array
    {
        $baris = [];
        $tambah = function (string $label, ?string $teks, ?string $tautan = null) use (&$baris): void {
            if ($teks !== null) {
                $baris[] = ['label' => $label, 'teks' => $teks, 'tautan' => $tautan];
            }
        };

        $nomorTelepon = (string) preg_replace('/[^0-9+]/', '', (string) $sekolah['telepon']);
        $whatsapp = $isian['whatsapp'] ?? null;
        $email = $sekolah['email'];

        $tambah('Alamat', $sekolah['alamat']);
        $tambah('Telepon', $sekolah['telepon'], $nomorTelepon === '' ? null : "tel:{$nomorTelepon}");
        $tambah('WhatsApp', $whatsapp === null ? null : '0'.substr($whatsapp, 2), "https://wa.me/{$whatsapp}");
        $tambah('Email', $email, "mailto:{$email}");
        $tambah('Jam layanan', $isian['jam_layanan'] ?? null);

        $peta = $isian['tautan_peta'] ?? null;

        return $baris === [] && $peta === null ? null : ['baris' => $baris, 'peta' => $peta];
    }
}
