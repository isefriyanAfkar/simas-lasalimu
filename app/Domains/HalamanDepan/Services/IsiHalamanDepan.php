<?php

namespace App\Domains\HalamanDepan\Services;

use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Settings\PengaturanHalamanDepan;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\HalamanDepan\Enums\StatusPendaftaran;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Menyusun isi halaman depan publik. Hanya membaca.
 *
 * Setiap sumber dibaca terpisah: pengaturan yang belum ada atau database yang
 * gagal dianggap kosong dan galatnya dilaporkan, sehingga halaman tetap
 * terbuka dengan header, slide pertama, "Masuk SIMAS", dan layanan.
 *
 * Bagian tanpa isi tidak dimuat, dan menu, tombol slide, serta kartu akses
 * cepat hanya menuju bagian yang ada. Tidak ada data siswa di sini, hanya
 * angka statistik.
 *
 * @phpstan-type Foto array{url: string, keterangan: string}
 * @phpstan-type Slide array{judul: string, teks: ?string, foto: ?Foto, ilustrasi: bool, tombol: ?array{teks: string, tautan: string}}
 * @phpstan-type Pendaftaran array{ditutup: bool, status: string, keterangan: ?string, tautan: ?string, foto: ?Foto}
 * @phpstan-type Profil array{teks: ?string, foto: ?string, namaKepalaSekolah: ?string, angka: array<string, int>}
 */
class IsiHalamanDepan
{
    public function __construct(
        private BukuTamuService $bukuTamu,
        private PengaturanHalamanDepanService $pengaturanHalaman,
        private StatistikSekolah $statistik,
    ) {}

    /**
     * @return array{namaSekolah: string, logo: ?string, urlMasuk: string, urlMasukGuru: string, bukuTamuDibuka: bool, kontak: ?array{baris: list<array{label: string, teks: string, tautan: ?string}>, peta: ?string}, menu: array<string, string>, aksesCepat: list<array{judul: string, teks: string, tautan: string}>, daftarSlide: list<Slide>, profil: ?Profil, pendaftaran: ?Pendaftaran, deskripsi: string, gambarBagikan: ?string, bolehDiindeks: bool}
     */
    public function untukPublik(): array
    {
        $sekolah = $this->sekolah();
        $isian = $this->isianHalaman();
        $bukuTamuDibuka = rescue(fn (): bool => $this->bukuTamu->formulirDibuka(), false);
        $kontak = $this->kontak($sekolah, $isian);
        $pendaftaran = $this->pendaftaran($isian);
        $profil = $this->profil();
        $daftarSlide = $this->daftarSlide($sekolah['nama'], $isian, $pendaftaran);
        $urlMasuk = (string) Filament::getPanel('admin')->getLoginUrl();

        $menu = [];
        $aksesCepat = [];

        if ($profil !== null) {
            $menu['Profil'] = '#profil';
        }

        if ($pendaftaran !== null && ! $pendaftaran['ditutup']) {
            $menu['Pendaftaran'] = '#pendaftaran';
            $aksesCepat[] = ['judul' => 'Pendaftaran siswa baru', 'teks' => $pendaftaran['status'], 'tautan' => '#pendaftaran'];
        }

        $menu['Layanan'] = '#layanan';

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
            'daftarSlide' => $daftarSlide,
            'profil' => $profil,
            'pendaftaran' => $pendaftaran,
            'deskripsi' => $this->deskripsi($sekolah['nama'], $isian, $profil),
            'gambarBagikan' => $this->gambarBagikan($daftarSlide, $profil, $sekolah['logo']),
            'bolehDiindeks' => (bool) config('simas.izinkan_mesin_pencari'),
        ];
    }

    /**
     * Slide pertama selalu ada: tanpa judul diisi nama sekolah, tanpa foto
     * memakai ilustrasi, dan tombolnya ditentukan di sini. Slide kedua dan
     * ketiga hanya tampil bila berjudul. Slide pendaftaran ditambahkan di
     * belakang selama pendaftaran belum ditutup.
     *
     * @param  array<string, mixed>  $isian
     * @param  ?Pendaftaran  $pendaftaran
     * @return list<Slide>
     */
    private function daftarSlide(string $namaSekolah, array $isian, ?array $pendaftaran): array
    {
        $dipromosikan = $pendaftaran !== null && ! $pendaftaran['ditutup'];
        $fotoPertama = $this->foto($isian['slide1_foto'] ?? null, $isian['slide1_foto_keterangan'] ?? null);

        $daftar = [[
            'judul' => $isian['slide1_judul'] ?? $namaSekolah,
            'teks' => $isian['slide1_teks'] ?? null,
            'foto' => $fotoPertama,
            'ilustrasi' => $fotoPertama === null,
            'tombol' => $dipromosikan
                ? ['teks' => 'Info pendaftaran', 'tautan' => '#pendaftaran']
                : ['teks' => 'Lihat layanan', 'tautan' => '#layanan'],
        ]];

        foreach (PengaturanHalamanDepanService::SLIDE_BERTOMBOL as $nomor) {
            $judul = $isian["slide{$nomor}_judul"] ?? null;

            if ($judul === null) {
                continue;
            }

            $teksTombol = $isian["slide{$nomor}_tombol_teks"] ?? null;
            $tautan = $isian["slide{$nomor}_tombol_tautan"] ?? null;

            $daftar[] = [
                'judul' => $judul,
                'teks' => $isian["slide{$nomor}_teks"] ?? null,
                'foto' => $this->foto($isian["slide{$nomor}_foto"] ?? null, $isian["slide{$nomor}_foto_keterangan"] ?? null),
                'ilustrasi' => false,
                'tombol' => $teksTombol !== null && $tautan !== null ? ['teks' => $teksTombol, 'tautan' => $tautan] : null,
            ];
        }

        if ($dipromosikan) {
            $daftar[] = [
                'judul' => 'Pendaftaran siswa baru',
                'teks' => $pendaftaran['status'],
                'foto' => $pendaftaran['foto'],
                'ilustrasi' => false,
                'tombol' => ['teks' => 'Lihat pendaftaran', 'tautan' => '#pendaftaran'],
            ];
        }

        return $daftar;
    }

    /**
     * Sesudah ditutup hanya status "Sudah ditutup" yang dimuat; keterangan,
     * tautan, dan foto tidak ikut.
     *
     * @param  array<string, mixed>  $isian
     * @return ?Pendaftaran null bila dimatikan atau tanggalnya belum lengkap
     */
    private function pendaftaran(array $isian): ?array
    {
        return rescue(function () use ($isian): ?array {
            $status = $this->pengaturanHalaman->statusPendaftaran();

            if ($status === StatusPendaftaran::Tersembunyi) {
                return null;
            }

            $ditutup = $status === StatusPendaftaran::Ditutup;

            return [
                'ditutup' => $ditutup,
                'status' => match ($status) {
                    StatusPendaftaran::AkanDibuka => 'Dibuka '.$this->tanggal($isian['pendaftaran_tanggal_mulai']),
                    StatusPendaftaran::Dibuka => 'Dibuka sampai '.$this->tanggal($isian['pendaftaran_tanggal_selesai']),
                    StatusPendaftaran::Ditutup => 'Sudah ditutup',
                },
                'keterangan' => $ditutup ? null : ($isian['pendaftaran_keterangan'] ?? null),
                'tautan' => $ditutup ? null : ($isian['pendaftaran_tautan'] ?? null),
                'foto' => $ditutup ? null : $this->foto($isian['pendaftaran_foto'] ?? null, $isian['pendaftaran_foto_keterangan'] ?? null),
            ];
        }, null);
    }

    /**
     * Sambutan hanya bila teksnya milik kepala sekolah yang sekarang.
     * Statistik tetap dimuat walaupun sambutan tersembunyi.
     *
     * @return ?Profil null bila keduanya kosong
     */
    private function profil(): ?array
    {
        $sambutan = rescue(fn (): array => $this->pengaturanHalaman->sambutan(), []);
        $angka = rescue(fn (): array => $this->statistik->angka(), []);
        $teks = $sambutan['teks'] ?? null;

        if ($teks === null && $angka === []) {
            return null;
        }

        return [
            'teks' => $teks,
            'foto' => $teks === null ? null : ($this->foto($sambutan['foto'] ?? null, null)['url'] ?? null),
            'namaKepalaSekolah' => $teks === null ? null : ($sambutan['nama_kepala_sekolah'] ?? null),
            'angka' => $angka,
        ];
    }

    /**
     * Berkas yang hilang dianggap tidak ada, supaya tidak tampil gambar rusak.
     *
     * @return ?Foto
     */
    private function foto(?string $path, ?string $keterangan): ?array
    {
        $disk = Storage::disk(FotoHalamanDepan::DISK);

        if (blank($path) || ! $disk->exists($path)) {
            return null;
        }

        return ['url' => $disk->url($path), 'keterangan' => (string) $keterangan];
    }

    private function tanggal(string $tanggal): string
    {
        return CarbonImmutable::parse($tanggal)->locale('id')->translatedFormat('j F Y');
    }

    /**
     * @param  array<string, mixed>  $isian
     * @param  ?Profil  $profil
     */
    private function deskripsi(string $namaSekolah, array $isian, ?array $profil): string
    {
        $teks = $isian['slide1_teks'] ?? $profil['teks'] ?? "Situs resmi {$namaSekolah}";

        return Str::limit(Str::squish($teks), 200);
    }

    /**
     * Gambar pratinjau saat alamat dibagikan, dari isian yang sedang tampil.
     *
     * @param  list<Slide>  $daftarSlide
     * @param  ?Profil  $profil
     */
    private function gambarBagikan(array $daftarSlide, ?array $profil, ?string $logo): ?string
    {
        foreach ($daftarSlide as $slide) {
            if ($slide['foto'] !== null) {
                return $slide['foto']['url'];
            }
        }

        return $profil['foto'] ?? $logo;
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
