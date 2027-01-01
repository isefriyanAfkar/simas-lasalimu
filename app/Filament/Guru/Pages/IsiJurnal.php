<?php

namespace App\Filament\Guru\Pages;

use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\PenandaKehadiran;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PemrosesFoto;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Support\KhususGuru;
use Carbon\CarbonImmutable;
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
 * Mode tukar (dibuka dari Mengajar di luar jadwal dengan tukar, dari,
 * sampai, dan asli di alamatnya): blok dibentuk PertemuanGuru::blokTukar,
 * status selalu terlaksana, dan penyimpanan lewat
 * JurnalMengajarService::tukar.
 *
 * Jurnal yang dibuka operator (dibuka dari Hari ini dengan pada=tanggal di
 * alamatnya) diisi untuk tanggal itu. Jam tidak terisi dibuka sebagai
 * terlaksana, dan alpa atau bolos tampil sebagai tidak hadir
 * (StatusKehadiranKelas::untukGuru).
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
    use KhususGuru;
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
     * Mode tukar (dari Mengajar di luar jadwal): kunci sasaran, jam ke- hari
     * ini, dan jam asli ("tanggal|kunci blok"). Kosong untuk blok terjadwal.
     */
    #[Url]
    public string $tukar = '';

    #[Url]
    public int $dari = 0;

    #[Url]
    public int $sampai = 0;

    #[Url]
    public string $asli = '';

    /**
     * Tanggal yang sudah lewat untuk jurnal yang kuncinya dibuka operator
     * (dari bagian Jurnal yang dibuka di Hari ini); kosong untuk hari ini.
     * Disalin ke $tanggal saat halaman dibuka; Service yang memutuskan
     * apakah jurnal itu masih bisa diubah.
     */
    #[Url]
    public string $pada = '';

    /**
     * Tanggal sekolah saat halaman dibuka, atau tanggal $pada untuk jurnal
     * yang dibuka. Penyimpanan sesudah batasnya tetap mengirim tanggal ini,
     * sehingga Service yang menolaknya.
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
     * Peserta yang saat halaman dibuka bertanda izin atau sakit, dikirim
     * bersama isian supaya simpan dari halaman yang izinnya sudah dibatalkan
     * ditolak.
     *
     * @var list<int>
     */
    #[Locked]
    public array $berizin = [];

    /**
     * Versi jurnal saat halaman dibuka (JurnalMengajarService::versi), dikirim
     * bersama isian supaya simpan dari halaman basi ditolak.
     */
    #[Locked]
    public ?string $versi = null;

    /**
     * Versi yang disimpan bersama draf di HP: $versi, ditambah id peserta
     * yang izin atau sakitnya hari itu dibatalkan, supaya draf dari sebelum
     * pembatalan tidak dipulihkan.
     */
    #[Locked]
    public string $versiDraf = '';

    /**
     * Isi tampilan blok yang dibaca sekali saat halaman dibuka; kosong kalau
     * kunci di alamat bukan blok guru ini. Request berikutnya tidak membaca
     * jadwal lagi, dan tautan foto tersimpan tetap sama. alasanSistem berisi
     * label alasan yang ditetapkan penutupan (pulang lebih awal) dan tidak
     * bisa dipilih guru, sehingga tampil sebagai teks, bukan pilihan.
     *
     * @var array{}|array{label: string, jam: string, pukul: string, terlaksanaMulai: string, fotoTersimpan: string|null, peserta: list<array{id: int, nama: string, penanda: string|null, skorsing: bool}>, asli: string|null, alasanSistem: string|null}
     */
    #[Locked]
    public array $tampilan = [];

    public function mount(): void
    {
        $this->tanggal = $this->tukar === '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->pada) === 1
            ? $this->pada
            : app(WaktuSekolah::class)->hariIni();
        $blok = $this->blokPertemuan();

        if ($blok === null) {
            return;
        }

        $jurnal = $blok->jurnal;
        $this->versi = JurnalMengajarService::versi($jurnal);

        if ($jurnal !== null) {
            $this->status = in_array($jurnal->status, [StatusPertemuan::Terlaksana, StatusPertemuan::TidakTerlaksana], true) ? $jurnal->status->value : StatusPertemuan::Terlaksana->value;
            $this->alasan = $jurnal->alasan === AlasanTidakTerlaksana::PulangLebihAwal ? null : $jurnal->alasan?->value;
            $this->keteranganAlasan = (string) $jurnal->keterangan_alasan;
            $this->materi = (string) $jurnal->materi;
        }

        $peserta = [];

        foreach (app(PertemuanGuru::class)->peserta($blok) as $satu) {
            $id = (int) $satu->siswa->getKey();
            $this->kehadiran[$id] = $satu->status->untukGuru()->value;

            if (in_array($satu->penanda, [PenandaKehadiran::Izin, PenandaKehadiran::Sakit], true)) {
                $this->berizin[] = $id;
            }

            $peserta[] = ['id' => $id, 'nama' => (string) $satu->siswa->user->name, 'penanda' => $satu->penanda?->keterangan(), 'skorsing' => $satu->status === StatusKehadiranKelas::Skorsing];
        }

        $dibatalkan = app(JurnalMengajarService::class)->izinDibatalkan($blok->tanggal, array_column($peserta, 'id'));
        $this->versiDraf = $this->versi.($dibatalkan === [] ? '' : '|batal:'.implode(',', $dibatalkan));

        $this->tampilan = [
            'label' => $blok->label(),
            'jam' => $blok->jam(),
            'pukul' => $blok->pukul(),
            'terlaksanaMulai' => JurnalMengajarService::terlaksanaMulai($blok)->format('H.i'),
            'fotoTersimpan' => $jurnal?->foto_bukti === null ? null : Tautan::temporarySignedRoute('jurnal.foto', now()->addMinutes(30), ['pertemuanKelas' => $jurnal]),
            'peserta' => $peserta,
            'asli' => $this->tukar === '' ? null : $this->labelAsli(),
            'alasanSistem' => $jurnal?->alasan === AlasanTidakTerlaksana::PulangLebihAwal ? $jurnal->alasan->label() : null,
        ];
    }

    public function simpan(): void
    {
        try {
            if ($this->tukar !== '') {
                [$asliTanggal, $asliBlok] = array_pad(explode('|', $this->asli, 2), 2, '');
                app(JurnalMengajarService::class)->tukar($this->pengguna(), [
                    'tanggal' => $this->tanggal,
                    'sasaran' => $this->tukar,
                    'jam_mulai_ke' => $this->dari,
                    'jam_selesai_ke' => $this->sampai,
                    'asli_tanggal' => $asliTanggal,
                    'asli_blok' => $asliBlok,
                    'materi' => $this->materi,
                    'kehadiran' => $this->kehadiran,
                    'berizin' => $this->berizin,
                ], $this->foto instanceof UploadedFile ? $this->foto : null);
            } else {
                $this->simpanTerjadwal();
            }
        } catch (PelanggaranAturanPresensi $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title('Jurnal tersimpan.')->success()->send();
        $this->redirect(HariIni::getUrl(), navigate: true);
    }

    /**
     * Kartu siswa yang dipindai dengan kamera HP (isi-jurnal/skrip):
     * pemiliknya, kalau peserta blok ini, ditandai hadir di isian (belum
     * disimpan; tersimpan bersama jurnal). Kartu yang ditolak
     * PertemuanGuru::pesertaDariKartu tampil sebagai notifikasi dan isian
     * tidak berubah. Mengembalikan id siswa yang ditandai, atau null.
     */
    public function pindaiKartu(string $kode): ?int
    {
        try {
            $siswa = app(PertemuanGuru::class)->pesertaDariKartu($kode, array_column($this->tampilan['peserta'] ?? [], 'id'));
        } catch (PelanggaranAturanPresensi $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return null;
        }

        if (($this->kehadiran[$siswa['id']] ?? null) === StatusKehadiranKelas::Skorsing->value) {
            Notification::make()->title("{$siswa['nama']} sedang diskors, tidak ditandai hadir.")->warning()->send();

            return null;
        }

        $this->kehadiran[$siswa['id']] = StatusKehadiranKelas::Hadir->value;
        Notification::make()->title("{$siswa['nama']} ditandai hadir.")->success()->send();

        return $siswa['id'];
    }

    /**
     * @throws PelanggaranAturanPresensi
     * @throws ValidationException
     */
    private function simpanTerjadwal(): void
    {
        app(JurnalMengajarService::class)->isi($this->pengguna(), [
            'tanggal' => $this->tanggal,
            'blok' => $this->blok,
            'versi' => $this->versi,
            'status' => $this->status,
            'materi' => $this->materi,
            'alasan' => $this->alasan,
            'keterangan_alasan' => $this->keteranganAlasan,
            'kehadiran' => $this->kehadiran,
            'berizin' => $this->berizin,
        ], $this->foto instanceof UploadedFile ? $this->foto : null);
    }

    /**
     * Jam asli mode tukar untuk kepala halaman ("Senin, 7 Desember 2026 ·
     * Jam ke-3"), dari calon jam asli PertemuanGuru; null kalau bukan calon.
     */
    private function labelAsli(): ?string
    {
        $ptk = $this->pengguna()->ptk;

        foreach ($ptk === null ? [] : app(PertemuanGuru::class)->calonJamAsli($ptk, $this->tukar) as $calon) {
            if (MengajarDiLuarJadwal::kunciAsli($calon) === $this->asli) {
                return CarbonImmutable::parse($calon->tanggal)->locale('id')->translatedFormat('l, j F Y').' · '.$calon->jam();
            }
        }

        return null;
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
        return $this->tukar === '' ? 'Isi jurnal' : 'Mengajar di luar jadwal';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $hadir = count(array_filter($this->kehadiran, fn (string $status): bool => $status === StatusKehadiranKelas::Hadir->value));
        $skorsing = count(array_filter($this->kehadiran, fn (string $status): bool => $status === StatusKehadiranKelas::Skorsing->value));

        return [
            'pilihanStatus' => StatusKehadiranKelas::pilihanGuru(),
            'pilihanAlasan' => AlasanTidakTerlaksana::options(),
            'terlaksana' => $this->status === StatusPertemuan::Terlaksana->value,
            'ringkasanAwal' => $hadir.' hadir · '.(count($this->kehadiran) - $hadir - $skorsing).' tidak'.($skorsing > 0 ? ' · '.$skorsing.' skorsing' : ''),
            'kembali' => HariIni::getUrl(),
            'kunciDraf' => $this->kunciDraf(),
        ];
    }

    /**
     * Kunci localStorage draf isian halaman ini (isi-jurnal/skrip): per
     * pengguna, tanggal, dan blok, atau per sasaran, jam ke-, dan jam asli
     * untuk mode tukar. Dua guru team teaching di satu perangkat tidak
     * berbagi draf.
     */
    private function kunciDraf(): string
    {
        $pertemuan = $this->tukar === '' ? $this->blok : "tukar:{$this->tukar}:{$this->dari}-{$this->sampai}:{$this->asli}";

        return 'jurnal-draf:'.$this->pengguna()->getKey().':'.$this->tanggal.':'.$pertemuan;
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

        if ($this->tukar !== '') {
            return app(PertemuanGuru::class)->blokTukar($ptk, $this->tukar, $this->dari, $this->sampai);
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
