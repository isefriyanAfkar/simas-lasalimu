<?php

namespace App\Filament\Pages;

use App\Domains\Attendance\Enums\JenisKonfirmasiUid;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPendaftaranUid;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\BarisDaftarUid;
use App\Domains\Attendance\Services\HasilPendaftaranUid;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\KeteranganPemegang;
use App\Domains\Attendance\Services\KodeKartu;
use App\Domains\Attendance\Services\KonfirmasiUid;
use App\Domains\Attendance\Services\PendaftaranUid;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Pendaftaran UID kartu RFID siswa per rombel, dan UID guru/staf, lewat satu
 * kolom bacaan. Pembaca RFID USB dan pemindai QR USB mengetik ke kolom itu
 * lalu Enter (kirimBacaan): bacaan berbentuk kode QR sistem memilih siswa
 * (PendaftaranUid::pilihDariQr), bacaan lain dianggap UID untuk yang sedang
 * dipilih (KartuPresensiService::daftarkanUid). Sesudah UID siswa tersimpan,
 * layar pindah ke siswa berikutnya yang belum punya UID; di akhir daftar
 * tampil pesan selesai. Pesan berhasil hanya berlaku untuk satu langkah:
 * setiap bacaan baru, konfirmasi, batal, pindah ke siswa berikutnya, dan
 * ganti siswa, rombel, atau mode menghapusnya. Kalau UID butuh konfirmasi (pindahkan dari pemilik
 * lama dan atau ganti UID lama), tawarannya tampil dan baru dijalankan lewat
 * konfirmasi dengan KonfirmasiUid dari hasil sebelumnya; penolakan Service
 * (termasuk konfirmasi basi) tampil sebagai galat di kolom bacaan, pemilihan
 * tetap, dan komponen mengirim event browser fokus-bacaan supaya kolom
 * mendapat fokus kembali (pendengarnya skrip browser resources/views/filament/
 * pages/daftar-uid/skrip.blade.php). Kamera (tombol di tab Siswa sesudah
 * rombel dipilih, window.kameraQr) membaca QR stiker siswa lewat pindaiKamera;
 * tanpa izin atau tanpa kamera layar tetap dipakai lewat cari dan kolom
 * bacaan. Layar ini tidak memuat aturan bisnis: semuanya lewat Service.
 *
 * Terbuka bagi yang boleh membuat kartu presensi (operator, Petugas
 * Presensi, super admin lewat Gate::before); dikecualikan dari izin halaman
 * Shield. Foto pemegang yang dipilih lewat tautan bertanda tangan
 * presensi.foto (berlaku dua menit, seperti kios), supaya Petugas Presensi
 * tidak perlu hak melihat data siswa.
 */
class DaftarUid extends Page
{
    protected string $view = 'filament.pages.daftar-uid';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 55;

    protected static ?string $navigationLabel = 'Daftar UID';

    protected static ?string $title = 'Daftar UID';

    protected static ?string $slug = 'daftar-uid';

    /**
     * Mode layar: siswa atau ptk.
     */
    public string $mode = 'siswa';

    /**
     * Id rombel yang dipilih (hanya mode siswa), berupa string dari pilihan.
     */
    public ?string $rombelId = null;

    /**
     * Id siswa atau PTK yang sedang dipilih; hanya diisi oleh server.
     */
    #[Locked]
    public ?int $pemegangId = null;

    /**
     * Isi kolom bacaan (diketik pembaca, lalu Enter).
     */
    public string $bacaan = '';

    /**
     * Kata cari manual (nama atau NIS siswa, nama atau NIP PTK).
     */
    public string $cari = '';

    /**
     * Tawaran konfirmasi yang menunggu. Berisi jenis, jenisLabel, nama,
     * uidBaru, uidLama, pemilikLama, statusPemilikLama, bacaan, pemegangId,
     * kartuPindahId, dan kartuGantiId; hanya diisi oleh server.
     *
     * @var array{jenis: string, jenisLabel: string, nama: string, uidBaru: string, uidLama: string|null, pemilikLama: string|null, statusPemilikLama: string|null, bacaan: string, pemegangId: int, kartuPindahId: int|null, kartuGantiId: int|null}|null
     */
    #[Locked]
    public ?array $tawaran = null;

    /**
     * Benar kalau daftar rombel sudah sampai akhir (tidak ada siswa
     * berikutnya yang belum punya UID).
     */
    #[Locked]
    public bool $selesai = false;

    /**
     * Pesan berhasil terakhir, atau null.
     */
    #[Locked]
    public ?string $pesanBerhasil = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('create', KartuPresensi::class);
    }

    public function updatedMode(): void
    {
        if (! in_array($this->mode, ['siswa', 'ptk'], true)) {
            $this->mode = 'siswa';
        }

        $this->rombelId = null;
        $this->kosongkanPilihan();
        $this->cari = '';
        $this->bacaan = '';
        $this->resetErrorBag();
    }

    public function updatedRombelId(): void
    {
        if (! is_numeric($this->rombelId) || ! array_key_exists((int) $this->rombelId, app(PendaftaranUid::class)->pilihanRombel())) {
            $this->rombelId = null;
        }

        $this->kosongkanPilihan();
        $this->cari = '';
        $this->bacaan = '';
        $this->resetErrorBag();
    }

    /**
     * Dipanggil saat Enter di kolom bacaan.
     */
    public function kirimBacaan(): void
    {
        $this->resetErrorBag();
        $bacaan = trim($this->bacaan);

        if ($bacaan === '') {
            return;
        }

        $this->tawaran = null;
        $this->pesanBerhasil = null;

        try {
            if ($this->kelompok() === KelompokPresensi::Siswa && KodeKartu::bentukQr($bacaan) !== null) {
                $this->pilihDariQr($bacaan);
            } else {
                $this->daftarkan($bacaan, null);
            }
        } catch (ValidationException $exception) {
            $this->tampilkanGalat($exception);
        }
    }

    /**
     * Dipanggil skrip kamera setiap kali kamera membaca sebuah kode. Hanya
     * kode berbentuk QR sistem di tab Siswa yang dipakai: memilih siswa persis
     * seperti QR yang ditempel di kolom bacaan (termasuk penolakan siswa
     * rombel lain). Kode lain (barcode angka, teks bebas, atau UID) ditolak
     * dengan galat di kolom bacaan dan tidak pernah didaftarkan sebagai UID.
     * Stiker QR guru dan staf tidak didukung (PendaftaranUid::pilihDariQr
     * hanya memilih siswa), jadi di tab Guru dan staf kamera ditolak.
     */
    public function pindaiKamera(string $kode): void
    {
        $this->resetErrorBag();
        $this->tawaran = null;
        $this->pesanBerhasil = null;
        $kode = trim($kode);

        try {
            if ($this->kelompok() !== KelompokPresensi::Siswa) {
                $this->addError('bacaan', 'Kamera hanya dipakai untuk memilih siswa. Di tab Guru dan staf, cari namanya lalu tempelkan kartunya.');
            } elseif (KodeKartu::bentukQr($kode) === null) {
                $this->addError('bacaan', 'Kode yang terbaca kamera bukan QR stiker siswa, jadi tidak dipakai. Untuk kartu RFID, tempelkan kartunya di kolom bacaan.');
            } else {
                $this->pilihDariQr($kode);

                return;
            }
        } catch (ValidationException $exception) {
            $this->tampilkanGalat($exception);

            return;
        }

        $this->dispatch('fokus-bacaan');
    }

    /**
     * Menjalankan tawaran yang tampil dengan KonfirmasiUid dari hasil
     * sebelumnya.
     */
    public function konfirmasi(): void
    {
        $tawaran = $this->tawaran;

        if ($tawaran === null || $tawaran['pemegangId'] !== $this->pemegangId) {
            return;
        }

        $this->resetErrorBag();
        $this->tawaran = null;
        $this->pesanBerhasil = null;

        try {
            $this->daftarkan($tawaran['bacaan'], new KonfirmasiUid($tawaran['kartuPindahId'], $tawaran['kartuGantiId']));
        } catch (ValidationException $exception) {
            $this->tampilkanGalat($exception);
        }
    }

    /**
     * Menutup tawaran tanpa mengubah apa pun.
     */
    public function batal(): void
    {
        $this->tawaran = null;
        $this->pesanBerhasil = null;
        $this->bacaan = '';
        $this->resetErrorBag();
        $this->dispatch('fokus-bacaan');
    }

    /**
     * Pindah ke siswa berikutnya yang belum punya UID sesudah yang sedang
     * dipilih (dari awal daftar kalau belum ada yang dipilih).
     */
    public function lanjutKeBerikutnya(): void
    {
        $rombelId = $this->rombelDipilih();

        if ($this->kelompok() !== KelompokPresensi::Siswa || $rombelId === null) {
            return;
        }

        $this->resetErrorBag();
        $this->tawaran = null;
        $this->pesanBerhasil = null;
        $this->majuDari($rombelId, $this->pemegangId ?? 0);
        $this->dispatch('fokus-bacaan');
    }

    /**
     * Memilih siswa (dari daftar rombel atau hasil cari) atau PTK (dari hasil
     * cari). Id dari browser hanya diterima kalau ada di daftar atau hasil
     * cari yang sah.
     */
    public function pilihPemegang(int $id): void
    {
        $this->resetErrorBag();

        if (! array_key_exists($id, $this->pilihanSah())) {
            $this->addError('cari', 'Pilihan ini tidak ada di daftar.');

            return;
        }

        $this->kosongkanPilihan();
        $this->pemegangId = $id;
        $this->cari = '';
        $this->dispatch('fokus-bacaan');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $pendaftaran = app(PendaftaranUid::class);
        $opsiRombel = $pendaftaran->pilihanRombel();
        $rombelId = $this->rombelDipilih();
        $daftar = $this->kelompok() === KelompokPresensi::Siswa && $rombelId !== null ? $pendaftaran->daftarRombel($rombelId) : [];

        return [
            'opsiRombel' => $opsiRombel,
            'namaRombel' => $rombelId === null ? null : ($opsiRombel[$rombelId] ?? null),
            'daftar' => $daftar,
            'belumPunyaUid' => count(array_filter($daftar, fn (BarisDaftarUid $baris): bool => $baris->uidAktif === null)),
            'hasilCari' => $this->hasilCari(),
            'pemegang' => $this->pemegangTampil(),
        ];
    }

    private function kelompok(): KelompokPresensi
    {
        return $this->mode === 'ptk' ? KelompokPresensi::Ptk : KelompokPresensi::Siswa;
    }

    private function rombelDipilih(): ?int
    {
        return is_numeric($this->rombelId) ? (int) $this->rombelId : null;
    }

    private function kosongkanPilihan(): void
    {
        $this->pemegangId = null;
        $this->tawaran = null;
        $this->selesai = false;
        $this->pesanBerhasil = null;
    }

    /**
     * Pilihan yang boleh dipilih lewat pilihPemegang: id => label.
     *
     * @return array<int, string>
     */
    private function pilihanSah(): array
    {
        if ($this->kelompok() === KelompokPresensi::Ptk) {
            return $this->hasilCari();
        }

        $rombelId = $this->rombelDipilih();

        if ($rombelId === null) {
            return [];
        }

        $pilihan = [];

        foreach (app(PendaftaranUid::class)->daftarRombel($rombelId) as $baris) {
            $pilihan[$baris->siswaId] = $baris->nama;
        }

        return $pilihan;
    }

    /**
     * @return array<int, string>
     */
    private function hasilCari(): array
    {
        if (trim($this->cari) === '') {
            return [];
        }

        if ($this->kelompok() === KelompokPresensi::Ptk) {
            return app(KartuPresensiService::class)->cariPemegang(KelompokPresensi::Ptk, $this->cari);
        }

        $rombelId = $this->rombelDipilih();

        return $rombelId === null ? [] : app(KartuPresensiService::class)->cariPemegang(KelompokPresensi::Siswa, $this->cari, rombelId: $rombelId);
    }

    /**
     * Data pemegang yang dipilih untuk ditampilkan besar: nama, keterangan,
     * dan tautan foto (null kalau belum punya foto).
     *
     * @return array{nama: string, keterangan: string, foto: string|null}|null
     */
    private function pemegangTampil(): ?array
    {
        if ($this->pemegangId === null) {
            return null;
        }

        $orang = $this->kelompok() === KelompokPresensi::Ptk
            ? Ptk::query()->with('user')->find($this->pemegangId)
            : Siswa::query()->with('user')->find($this->pemegangId);

        if ($orang === null) {
            return null;
        }

        $keterangan = app(KeteranganPemegang::class);

        return [
            'nama' => $keterangan->nama($orang),
            'keterangan' => $keterangan->keterangan($orang),
            'foto' => $orang->user->foto === null ? null : URL::temporarySignedRoute('presensi.foto', now()->addMinutes(2), ['user' => $orang->user_id]),
        ];
    }

    /**
     * @throws ValidationException
     */
    private function pilihDariQr(string $bacaan): void
    {
        $rombelId = $this->rombelDipilih();

        if ($rombelId === null) {
            $this->addError('bacaan', 'Pilih rombel dulu.');

            return;
        }

        $siswa = app(PendaftaranUid::class)->pilihDariQr($bacaan, $rombelId);

        $this->kosongkanPilihan();
        $this->pemegangId = (int) $siswa->getKey();
        $this->bacaan = '';
        $this->cari = '';
        $this->dispatch('fokus-bacaan');
    }

    /**
     * @throws ValidationException
     */
    private function daftarkan(string $bacaan, ?KonfirmasiUid $konfirmasi): void
    {
        if ($this->pemegangId === null) {
            $this->addError('bacaan', $this->kelompok() === KelompokPresensi::Siswa
                ? 'Pilih siswa dulu (pindai QR stiker atau cari)'
                : 'Pilih guru atau staf dulu (cari nama atau NIP)');

            return;
        }

        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();
        $pemegangId = $this->pemegangId;
        $hasil = app(KartuPresensiService::class)->daftarkanUid($pelaku, $this->kelompok(), $pemegangId, $bacaan, $konfirmasi);

        match ($hasil->status) {
            StatusPendaftaranUid::Tersimpan => $this->setelahTersimpan($hasil, $pemegangId),
            StatusPendaftaranUid::SudahTerdaftar => $this->setelahSudahTerdaftar($hasil),
            StatusPendaftaranUid::ButuhKonfirmasi => $this->tampilkanTawaran($hasil, $bacaan, $pemegangId),
        };
    }

    private function setelahTersimpan(HasilPendaftaranUid $hasil, int $pemegangId): void
    {
        $this->tawaran = null;
        $this->bacaan = '';
        $this->selesai = false;
        $this->pesanBerhasil = "UID {$hasil->uidBaru} tersimpan untuk {$hasil->namaOrang}.";

        $rombelId = $this->rombelDipilih();

        if ($this->kelompok() === KelompokPresensi::Siswa && $rombelId !== null) {
            $this->majuDari($rombelId, $pemegangId);
        } else {
            $this->pemegangId = null;
            $this->cari = '';
        }

        $this->dispatch('fokus-bacaan');
    }

    private function setelahSudahTerdaftar(HasilPendaftaranUid $hasil): void
    {
        $this->tawaran = null;
        $this->bacaan = '';
        $this->pesanBerhasil = "UID {$hasil->uidBaru} sudah terdaftar untuk {$hasil->namaOrang}; tidak ada yang diubah.";
        $this->dispatch('fokus-bacaan');
    }

    private function tampilkanTawaran(HasilPendaftaranUid $hasil, string $bacaan, int $pemegangId): void
    {
        $konfirmasi = $hasil->konfirmasi;
        $jenis = $hasil->jenisKonfirmasi;

        if ($konfirmasi === null || $jenis === null) {
            return;
        }

        $this->tawaran = [
            'jenis' => $jenis->value,
            'jenisLabel' => $jenis->label(),
            'nama' => $hasil->namaOrang,
            'uidBaru' => $hasil->uidBaru,
            'uidLama' => $jenis === JenisKonfirmasiUid::Pindahkan ? null : $hasil->uidLama,
            'pemilikLama' => $hasil->pemilikLama,
            'statusPemilikLama' => $hasil->statusPemilikLama,
            'bacaan' => $bacaan,
            'pemegangId' => $pemegangId,
            'kartuPindahId' => $konfirmasi->kartuPindahId,
            'kartuGantiId' => $konfirmasi->kartuGantiId,
        ];
        $this->bacaan = '';
    }

    /**
     * Memilih siswa berikutnya yang belum punya UID sesudah $setelahSiswaId;
     * tidak ada lagi berarti akhir daftar.
     */
    private function majuDari(int $rombelId, int $setelahSiswaId): void
    {
        $berikutnya = app(PendaftaranUid::class)->siswaBerikutnyaTanpaUid($rombelId, $setelahSiswaId);

        $this->pemegangId = $berikutnya;
        $this->selesai = $berikutnya === null;
        $this->cari = '';
    }

    /**
     * Semua pesan ValidationException (kunci apa pun) tampil di kolom bacaan.
     * Konfirmasi yang basi juga menutup tawaran dan meminta fokus kembali.
     */
    private function tampilkanGalat(ValidationException $exception): void
    {
        $this->tawaran = null;

        foreach ($exception->errors() as $pesan) {
            foreach ($pesan as $isi) {
                $this->addError('bacaan', $isi);
            }
        }

        $this->bacaan = '';
        $this->dispatch('fokus-bacaan');
    }
}
