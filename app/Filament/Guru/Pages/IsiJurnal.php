<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PemrosesFoto;
use App\Domains\Foundation\Services\WaktuSekolah;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL as Tautan;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\WithFileUploads;

/**
 * Isi jurnal satu blok di panel guru (dibuka dari Hari ini dengan kunci
 * blok di alamatnya). Semua siswa dianggap hadir; guru mengubah yang tidak.
 * Peserta, penanda, dan status awal dibaca lewat PertemuanGuru sekali saat
 * halaman dibuka ($tampilan, beserta tautan foto tersimpan dan versi
 * jurnal), dan penyimpanan lewat JurnalMengajarService; halaman ini tidak
 * menulis apa pun sendiri. Pilihan kehadiran baru dikirim bersama request
 * berikutnya (tidak per ketukan); ringkasannya dihitung di browser
 * (isi-jurnal/skrip.blade.php).
 *
 * Batas foto 15 MB (PemrosesFoto::MAKS_BYTE) berlaku dengan pesan yang sama
 * di tiga tempat: sebelum berkas dikirim (_startUpload membaca ukuran yang
 * dilaporkan browser), di unggahan sementara Livewire (config
 * livewire.temporary_file_upload.rules, ditolak dengan 422), dan di
 * PemrosesFoto. Unggahan yang gagal tanpa jawaban server (sambungan putus,
 * atau 413 dari PHP) memakai pesan sambungan.
 */
class IsiJurnal extends Page
{
    use WithFileUploads {
        _startUpload as protected mulaiUnggahLivewire;
    }

    public const string PESAN_GAGAL_TERKIRIM = 'Foto gagal terkirim. Periksa sambungan internet, lalu pilih foto lagi.';

    protected string $view = 'filament.guru.pages.isi-jurnal';

    protected static ?string $title = 'Isi jurnal';

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public string $blok = '';

    /**
     * Tanggal sekolah saat halaman dibuka. Penyimpanan sesudah 23.59 tetap
     * mengirim tanggal ini, sehingga Service yang menolaknya.
     */
    #[Locked]
    public string $tanggal = '';

    public string $status = 'terlaksana';

    public ?string $alasan = null;

    public string $keteranganAlasan = '';

    public string $materi = '';

    /**
     * @var UploadedFile|null
     */
    public $foto = null;

    /**
     * @var array<int|string, string> siswa_id => status
     */
    public array $kehadiran = [];

    /**
     * Versi jurnal saat halaman dibuka (JurnalMengajarService::versi), dikirim
     * bersama isian supaya simpan dari halaman basi ditolak.
     */
    #[Locked]
    public ?string $versi = null;

    /**
     * Isi tampilan blok yang dibaca sekali saat halaman dibuka; kosong kalau
     * kunci di alamat bukan blok guru ini. Request berikutnya tidak membaca
     * jadwal lagi, dan tautan foto tersimpan tetap sama.
     *
     * @var array{}|array{label: string, jam: string, pukul: string, terlaksanaMulai: string, fotoTersimpan: string|null, peserta: list<array{id: int, nama: string, penanda: string|null}>}
     */
    #[Locked]
    public array $tampilan = [];

    public function mount(): void
    {
        $this->tanggal = app(WaktuSekolah::class)->hariIni();
        $blok = $this->blokPertemuan();

        if ($blok === null) {
            return;
        }

        $jurnal = $blok->jurnal;
        $this->versi = JurnalMengajarService::versi($jurnal);

        if ($jurnal !== null) {
            $this->status = $jurnal->status->value;
            $this->alasan = $jurnal->alasan?->value;
            $this->keteranganAlasan = (string) $jurnal->keterangan_alasan;
            $this->materi = (string) $jurnal->materi;
        }

        $peserta = [];

        foreach (app(PertemuanGuru::class)->peserta($blok) as $satu) {
            $id = (int) $satu->siswa->getKey();
            $this->kehadiran[$id] = $satu->status->value;
            $peserta[] = ['id' => $id, 'nama' => (string) $satu->siswa->user->name, 'penanda' => $satu->penanda?->keterangan()];
        }

        $this->tampilan = [
            'label' => $blok->label(),
            'jam' => $blok->jam(),
            'pukul' => $blok->pukul(),
            'terlaksanaMulai' => JurnalMengajarService::terlaksanaMulai($blok)->format('H.i'),
            'fotoTersimpan' => $jurnal?->foto_bukti === null ? null : Tautan::temporarySignedRoute('jurnal.foto', now()->addMinutes(30), ['pertemuanKelas' => $jurnal]),
            'peserta' => $peserta,
        ];
    }

    public function simpan(): void
    {
        try {
            app(JurnalMengajarService::class)->isi($this->pengguna(), [
                'tanggal' => $this->tanggal,
                'blok' => $this->blok,
                'versi' => $this->versi,
                'status' => $this->status,
                'materi' => $this->materi,
                'alasan' => $this->alasan,
                'keterangan_alasan' => $this->keteranganAlasan,
                'kehadiran' => $this->kehadiran,
            ], $this->foto instanceof UploadedFile ? $this->foto : null);
        } catch (PelanggaranAturanPresensi $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title('Jurnal tersimpan.')->success()->send();
        $this->redirect(HariIni::getUrl(), navigate: true);
    }

    /**
     * Menolak foto yang lebih dari 15 MB menurut ukuran dari browser,
     * sebelum berkasnya dikirim.
     *
     * @param  string  $name
     * @param  list<array{name?: string, size?: int, type?: string}>  $fileInfo
     * @param  bool  $isMultiple
     */
    public function _startUpload($name, $fileInfo, $isMultiple): void
    {
        if ($name === 'foto' && (int) ($fileInfo[0]['size'] ?? 0) > PemrosesFoto::MAKS_BYTE) {
            $this->dispatch('upload:errored', name: $name)->self();

            throw ValidationException::withMessages(['foto' => PemrosesFoto::PESAN_TERLALU_BESAR]);
        }

        $this->mulaiUnggahLivewire($name, $fileInfo, $isMultiple);
    }

    /**
     * Unggahan sementara foto yang ditolak server (422: lebih dari batas,
     * atau berkas dibuang PHP karena melebihi upload_max_filesize) memakai
     * pesan ukuran; yang gagal tanpa jawaban memakai pesan sambungan.
     *
     * @param  string  $name
     * @param  string|null  $errorsInJson
     * @param  bool  $isMultiple
     */
    public function _uploadErrored($name, $errorsInJson, $isMultiple): void
    {
        $this->dispatch('upload:errored', name: $name)->self();

        throw ValidationException::withMessages([$name => $errorsInJson === null ? self::PESAN_GAGAL_TERKIRIM : PemrosesFoto::PESAN_TERLALU_BESAR]);
    }

    public function getHeading(): string
    {
        return 'Isi jurnal';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $hadir = count(array_filter($this->kehadiran, fn (string $status): bool => $status === StatusKehadiranKelas::Hadir->value));

        return [
            'pilihanStatus' => StatusKehadiranKelas::pilihanGuru(),
            'pilihanAlasan' => AlasanTidakTerlaksana::options(),
            'terlaksana' => $this->status === StatusPertemuan::Terlaksana->value,
            'ringkasanAwal' => $hadir.' hadir · '.(count($this->kehadiran) - $hadir).' tidak',
            'kembali' => HariIni::getUrl(),
        ];
    }

    /**
     * Blok guru ini pada tanggal halaman yang kuncinya ada di alamat, atau
     * null.
     */
    private function blokPertemuan(): ?BlokPertemuan
    {
        $ptk = $this->pengguna()->ptk;

        if ($ptk === null || $this->tanggal === '') {
            return null;
        }

        foreach (app(PertemuanGuru::class)->pada($ptk, $this->tanggal)->blok as $blok) {
            if ($blok->kunci() === $this->blok) {
                return $blok;
            }
        }

        return null;
    }

    private function pengguna(): User
    {
        /** @var User */
        return Filament::auth()->user();
    }
}
