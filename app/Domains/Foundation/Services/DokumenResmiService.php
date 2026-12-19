<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Enums\AksiDokumen;
use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Enums\StatusPersetujuan;
use App\Domains\Foundation\Enums\StatusVerifikasi;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\PersetujuanDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Satu-satunya penulis dokumen_resmi dan persetujuan_dokumen.
 *
 * Mesin status: Draf, lalu Menunggu (ajukan), lalu Disetujui (setujui) atau
 * Ditolak (tolak, catatan wajib); Disetujui bisa Dicabut (cabut, alasan
 * wajib). Ditolak dan Dicabut akhir: penyusun membuat dokumen baru. Mengubah
 * isian dokumen yang sudah Disetujui menggugurkan persetujuannya dan
 * mengembalikan dokumen ke Menunggu; perubahan data sumber di luar isian
 * tidak menggugurkan apa pun.
 *
 * Hak: penyusun (susun, ubahIsian, ajukan) ditentukan jenisnya
 * (JenisDokumen::bolehMenyusun). Yang menyetujui, menolak, dan mencabut
 * hanya PTK yang SAAT ITU menjadi kepala sekolah di PengaturanSekolah dan
 * masih aktif (CalonKepalaSekolah::aktif); akun lain ditolak dengan
 * AuthorizationException, tidak bergantung pada layar. Konfirmasi kata
 * sandi dijaga lapisan halaman, bukan Service ini.
 *
 * Persetujuan: pratinjau (isi saat ini ditambah penanda tangan yang sedang
 * menjabat) dihitung sidiknya; setujui menolak bila sidik yang dibuka
 * kepala sekolah berbeda. Salinan beku berbentuk JSON kanonik
 * (SalinanKanonik): versi_salinan, jenis, isi, penanda_tangan (nama, nip,
 * jabatan), dan disetujui_pada dari WaktuSekolah::sekarang (tidak bisa
 * diisi); hanya teks dan angka, tanpa logo. Sidiknya sha256 dari JSON itu;
 * cetak final harus lewat salinanTerverifikasi. Setiap persetujuan
 * mendapat kode verifikasi baru (KodeVerifikasi). Di produksi, setujui
 * ditolak bila alamat dasar QR (AlamatVerifikasi) bukan https atau mengarah
 * ke localhost atau 127.0.0.1.
 *
 * Pembacaan untuk halaman kepala sekolah (akunKepalaSekolah,
 * jumlahMenunggu, queryUntukKepalaSekolah, ringkasan) tidak menulis apa
 * pun; ringkasan hanya memuat kolom aman dari JenisDokumen::kolomPublik.
 *
 * Paling banyak satu dokumen aktif (draf, menunggu, disetujui) per jenis
 * dan sumber, dan satu persetujuan sah per dokumen, dijaga di bawah
 * DB::transaction dan lockForUpdate. Log aktivitas ('dokumen-resmi')
 * dicatat eksplisit di transaksi yang sama dan hanya memuat id dokumen,
 * jenis, dan status baru; tanpa isian, catatan, alasan, atau nama.
 */
class DokumenResmiService
{
    public const string LOG_NAME = 'dokumen-resmi';

    public const string JABATAN_PENANDA_TANGAN = 'Kepala Sekolah';

    public const int VERSI_SALINAN = 1;

    public function __construct(
        private DaftarJenisDokumen $daftarJenis,
        private CalonKepalaSekolah $calonKepalaSekolah,
        private SalinanKanonik $kanonik,
        private KodeVerifikasi $kodeVerifikasi,
        private AlamatVerifikasi $alamatVerifikasi,
        private WaktuSekolah $waktuSekolah,
        private SidikDibuka $sidikDibuka,
    ) {}

    /**
     * Menyusun dokumen baru berstatus Draf untuk $sumberId.
     *
     * @param  array<string, mixed>  $isian
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function susun(User $pelaku, string $jenis, int $sumberId, array $isian): DokumenResmi
    {
        $penanganJenis = $this->daftarJenis->ambil($jenis);
        $this->pastikanBolehMenyusun($penanganJenis, $pelaku, $sumberId);
        $isianRapi = $penanganJenis->validasiIsian($sumberId, $isian);
        $this->kanonik->keJson($isianRapi);

        return DB::transaction(function () use ($pelaku, $penanganJenis, $sumberId, $isianRapi): DokumenResmi {
            $sudahAda = DokumenResmi::query()
                ->where('jenis', $penanganJenis->kunci())
                ->where('sumber_id', $sumberId)
                ->whereIn('status', array_map(fn (StatusDokumen $status): string => $status->value, StatusDokumen::yangAktif()))
                ->lockForUpdate()
                ->exists();

            if ($sudahAda) {
                throw ValidationException::withMessages(['sumber' => 'Sumber ini sudah punya dokumen yang masih berjalan (draf, menunggu persetujuan, atau disetujui). Selesaikan atau cabut dokumen itu lebih dulu.']);
            }

            $dokumen = DokumenResmi::query()->create([
                'jenis' => $penanganJenis->kunci(),
                'sumber_id' => $sumberId,
                'status' => StatusDokumen::Draf,
                'isian' => $isianRapi,
                'penyusun_id' => $pelaku->getKey(),
            ]);

            $this->catat($pelaku, $dokumen, AksiDokumen::Disusun);

            return $dokumen;
        });
    }

    /**
     * Mengubah isian. Pada dokumen Disetujui, persetujuan sah gugur dan
     * dokumen kembali Menunggu.
     *
     * @param  array<string, mixed>  $isian
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function ubahIsian(User $pelaku, DokumenResmi $dokumen, array $isian): DokumenResmi
    {
        $penanganJenis = $this->daftarJenis->ambil($dokumen->jenis);
        $this->pastikanBolehMenyusun($penanganJenis, $pelaku, (int) $dokumen->sumber_id);
        $isianRapi = $penanganJenis->validasiIsian((int) $dokumen->sumber_id, $isian);
        $this->kanonik->keJson($isianRapi);

        return DB::transaction(function () use ($pelaku, $dokumen, $isianRapi): DokumenResmi {
            $dokumen = $this->kunci($dokumen);

            if (! $dokumen->status->aktif()) {
                throw ValidationException::withMessages(['status' => 'Dokumen yang sudah ditolak atau dicabut bersifat akhir; isiannya tidak bisa diubah. Susun dokumen baru.']);
            }

            if ($dokumen->status === StatusDokumen::Disetujui) {
                $this->gugurkanPersetujuanSah($dokumen);
                $dokumen->status = StatusDokumen::Menunggu;
                $dokumen->diajukan_pada = $this->waktuSekolah->sekarang();
            }

            $dokumen->isian = $isianRapi;
            $dokumen->save();

            $this->catat($pelaku, $dokumen, AksiDokumen::IsianDiubah);

            return $dokumen;
        });
    }

    /**
     * Draf menjadi Menunggu persetujuan, bila isian sah dan isi saat ini
     * bisa disusun.
     *
     * Untuk jenis bernomor (JenisDokumenBernomor): siapkanNomor dipanggil di
     * luar transaksi, sebelum transaksi dibuka, sehingga ajukan tidak boleh
     * dipanggil dari dalam DB::transaction lain; beriNomor dipanggil di
     * dalam transaksi, sesudah dokumen dikunci dan terbukti Draf, sebelum
     * isian divalidasi dan isiSaatIni dihitung, dan ikut batal bila ajukan
     * gagal. Tanggalnya hari ini di sekolah, diambil sekali. Transaksi
     * diulang otomatis saat deadlock (attempts 3).
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function ajukan(User $pelaku, DokumenResmi $dokumen): DokumenResmi
    {
        $penanganJenis = $this->daftarJenis->ambil($dokumen->jenis);
        $this->pastikanBolehMenyusun($penanganJenis, $pelaku, (int) $dokumen->sumber_id);
        $tanggal = CarbonImmutable::parse($this->waktuSekolah->hariIni(), (string) config('app.timezone'));

        if ($penanganJenis instanceof JenisDokumenBernomor) {
            $penanganJenis->siapkanNomor($tanggal);
        }

        return DB::transaction(function () use ($pelaku, $dokumen, $penanganJenis, $tanggal): DokumenResmi {
            $dokumen = $this->kunci($dokumen);

            if ($dokumen->status !== StatusDokumen::Draf) {
                throw ValidationException::withMessages(['status' => "Hanya dokumen berstatus Draf yang bisa diajukan; dokumen ini berstatus {$dokumen->status->label()}."]);
            }

            if ($penanganJenis instanceof JenisDokumenBernomor) {
                $penanganJenis->beriNomor((int) $dokumen->sumber_id, $tanggal);
            }

            $isian = $penanganJenis->validasiIsian((int) $dokumen->sumber_id, $dokumen->isian ?? []);
            $this->kanonik->keJson($penanganJenis->isiSaatIni((int) $dokumen->sumber_id, $isian));

            $dokumen->status = StatusDokumen::Menunggu;
            $dokumen->diajukan_pada = $this->waktuSekolah->sekarang();
            $dokumen->save();

            $this->catat($pelaku, $dokumen, AksiDokumen::Diajukan);

            return $dokumen;
        }, 3);
    }

    /**
     * Menyetujui dokumen Menunggu atas nama kepala sekolah yang menjabat.
     * Yang disetujui hanya isi yang sidiknya dicatat SidikDibuka saat
     * kepala sekolah membuka PDF-nya (rute dokumen.pdf); tanpa sidik itu,
     * atau bila isi sudah berubah sejak dibuka, persetujuan ditolak. Sidik
     * dibaca dari sesi, bukan dari layar, dan dibandingkan di bawah kunci
     * baris dokumen. Sidik dilupakan sesudah persetujuan berhasil.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function setujui(User $pelaku, DokumenResmi $dokumen): PersetujuanDokumen
    {
        $persetujuan = DB::transaction(function () use ($pelaku, $dokumen): PersetujuanDokumen {
            $dokumen = $this->kunci($dokumen);
            $ptkId = $this->pastikanKepalaSekolah($pelaku);
            $this->pastikanStatus($dokumen, StatusDokumen::Menunggu, 'disetujui');
            $this->pastikanAlamatVerifikasiSiapDiProduksi();

            $sidikDibuka = $this->sidikDibuka->ambil($dokumen);

            if ($sidikDibuka === null) {
                throw ValidationException::withMessages(['sidik' => 'Buka PDF dokumen ini dulu sebelum menyetujui.']);
            }

            $pratinjau = $this->susunPratinjau($dokumen, $ptkId);

            if (! hash_equals($pratinjau->sidik, $sidikDibuka)) {
                throw ValidationException::withMessages(['sidik' => 'Isi dokumen berubah sejak dibuka. Buka PDF-nya lagi.']);
            }

            if ($dokumen->persetujuan()->where('status', StatusPersetujuan::Sah->value)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['status' => 'Dokumen ini sudah punya persetujuan yang sah.']);
            }

            $sekarang = $this->waktuSekolah->sekarang();
            $json = $this->kanonik->keJson([...$pratinjau->salinan, 'disetujui_pada' => $sekarang->toIso8601String()]);

            $persetujuan = PersetujuanDokumen::query()->create([
                'dokumen_resmi_id' => $dokumen->getKey(),
                'kode_verifikasi' => $this->kodeVerifikasi->baru(),
                'salinan' => $json,
                'sidik' => $this->kanonik->sidik($json),
                'penanda_tangan_ptk_id' => $ptkId,
                'penanda_tangan_nama' => $pratinjau->salinan['penanda_tangan']['nama'],
                'penanda_tangan_nip' => $pratinjau->salinan['penanda_tangan']['nip'],
                'penanda_tangan_jabatan' => self::JABATAN_PENANDA_TANGAN,
                'disetujui_oleh' => $pelaku->getKey(),
                'disetujui_pada' => $sekarang,
                'status' => StatusPersetujuan::Sah,
            ]);

            $dokumen->status = StatusDokumen::Disetujui;
            $dokumen->save();

            $this->catat($pelaku, $dokumen, AksiDokumen::Disetujui);

            return $persetujuan;
        });

        $this->sidikDibuka->lupakan($dokumen);

        return $persetujuan;
    }

    /**
     * Menolak dokumen Menunggu; $catatan wajib.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function tolak(User $pelaku, DokumenResmi $dokumen, string $catatan): DokumenResmi
    {
        $catatan = trim($catatan);

        return DB::transaction(function () use ($pelaku, $dokumen, $catatan): DokumenResmi {
            $dokumen = $this->kunci($dokumen);
            $this->pastikanKepalaSekolah($pelaku);
            $this->pastikanStatus($dokumen, StatusDokumen::Menunggu, 'ditolak');

            if ($catatan === '') {
                throw ValidationException::withMessages(['catatan' => 'Catatan penolakan wajib diisi.']);
            }

            $dokumen->status = StatusDokumen::Ditolak;
            $dokumen->ditolak_oleh = $pelaku->getKey();
            $dokumen->ditolak_pada = $this->waktuSekolah->sekarang();
            $dokumen->catatan_tolak = $catatan;
            $dokumen->save();

            $this->catat($pelaku, $dokumen, AksiDokumen::Ditolak);

            return $dokumen;
        });
    }

    /**
     * Mencabut dokumen Disetujui beserta persetujuan sahnya; $alasan wajib.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function cabut(User $pelaku, DokumenResmi $dokumen, string $alasan): DokumenResmi
    {
        $alasan = trim($alasan);

        return DB::transaction(function () use ($pelaku, $dokumen, $alasan): DokumenResmi {
            $dokumen = $this->kunci($dokumen);
            $this->pastikanKepalaSekolah($pelaku);
            $this->pastikanStatus($dokumen, StatusDokumen::Disetujui, 'dicabut');

            if ($alasan === '') {
                throw ValidationException::withMessages(['alasan' => 'Alasan pencabutan wajib diisi.']);
            }

            $dokumen->persetujuan()
                ->where('status', StatusPersetujuan::Sah->value)
                ->lockForUpdate()
                ->get()
                ->each(fn (PersetujuanDokumen $persetujuan) => $persetujuan->update([
                    'status' => StatusPersetujuan::Dicabut,
                    'dicabut_oleh' => $pelaku->getKey(),
                    'dicabut_pada' => $this->waktuSekolah->sekarang(),
                    'alasan_cabut' => $alasan,
                ]));

            $dokumen->status = StatusDokumen::Dicabut;
            $dokumen->save();

            $this->catat($pelaku, $dokumen, AksiDokumen::Dicabut);

            return $dokumen;
        });
    }

    /**
     * Isi dokumen saat ini beserta sidiknya, dengan penanda tangan kepala
     * sekolah yang sedang menjabat. Bahan pratinjau DRAF dan sidik yang
     * dipegang kepala sekolah saat menyetujui.
     *
     * @throws ValidationException bila isi belum bisa disusun atau kepala sekolah belum diatur
     */
    public function pratinjau(DokumenResmi $dokumen): PratinjauDokumen
    {
        $ptkId = app(PengaturanSekolah::class)->kepala_sekolah_ptk_id;

        if ($ptkId === null || ! $this->calonKepalaSekolah->aktif($ptkId)) {
            throw ValidationException::withMessages(['kepala_sekolah' => 'Kepala sekolah belum diatur di Pengaturan Sekolah, atau PTK-nya tidak aktif.']);
        }

        return $this->susunPratinjau($dokumen, $ptkId);
    }

    /**
     * Apakah akun ini kepala sekolah yang sedang menjabat (PTK-nya yang
     * ada di PengaturanSekolah) dan masih aktif.
     */
    public function akunKepalaSekolah(User $akun): bool
    {
        return $this->idPtkKepalaSekolah($akun) !== null;
    }

    /**
     * Mencatat di sesi sidik pratinjau yang baru disajikan kepada pembuka
     * PDF, hanya bila pembukanya kepala sekolah yang berhak menyetujui,
     * dokumennya Menunggu, dan ada sidik (dokumen Disetujui tidak punya).
     * Sidik itu satu-satunya yang diterima setujui(). Mengembalikan true
     * bila sidik dicatat.
     */
    public function catatSidikDibuka(User $pembuka, DokumenResmi $dokumen, ?string $sidik): bool
    {
        if ($sidik === null || $dokumen->status !== StatusDokumen::Menunggu || ! $this->akunKepalaSekolah($pembuka)) {
            return false;
        }

        $this->sidikDibuka->catat($dokumen, $sidik);

        return true;
    }

    /**
     * Jumlah dokumen yang menunggu persetujuan, untuk lencana menu
     * kepala sekolah.
     */
    public function jumlahMenunggu(): int
    {
        return DokumenResmi::query()->where('status', StatusDokumen::Menunggu->value)->count();
    }

    /**
     * Dokumen yang perlu ditangani kepala sekolah: menunggu persetujuan
     * dan yang sudah disetujui (bisa dicabut). Untuk tabel layar.
     *
     * @return Builder<DokumenResmi>
     */
    public function queryUntukKepalaSekolah(): Builder
    {
        return DokumenResmi::query()->whereIn('status', [StatusDokumen::Menunggu->value, StatusDokumen::Disetujui->value]);
    }

    /**
     * Ringkasan aman sebuah dokumen untuk kartu kepala sekolah. Dokumen
     * Menunggu: kolom dan sidik dari pratinjau; bila isinya belum bisa
     * disusun, galat berisi alasannya. Dokumen Disetujui: kolom dari
     * salinan beku yang terverifikasi.
     */
    public function ringkasan(DokumenResmi $dokumen): RingkasanDokumen
    {
        $penanganJenis = $this->daftarJenis->ambil($dokumen->jenis);

        if ($dokumen->status === StatusDokumen::Disetujui) {
            $persetujuan = $this->persetujuanSah($dokumen);

            if ($persetujuan === null) {
                return new RingkasanDokumen([], null, SalinanTidakSah::PESAN_LAYAR);
            }

            try {
                return new RingkasanDokumen($penanganJenis->kolomPublik($this->salinanTerverifikasi($persetujuan)), null, null);
            } catch (SalinanTidakSah) {
                return new RingkasanDokumen([], null, SalinanTidakSah::PESAN_LAYAR);
            }
        }

        try {
            $pratinjau = $this->pratinjau($dokumen);
        } catch (ValidationException $exception) {
            return new RingkasanDokumen([], null, (string) collect($exception->errors())->flatten()->first());
        }

        return new RingkasanDokumen($penanganJenis->kolomPublik($pratinjau->salinan), $pratinjau->sidik, null);
    }

    /**
     * Dokumen aktif (draf, menunggu, atau disetujui) untuk jenis dan sumber
     * itu, atau null bila tidak ada. Pembacaan untuk layar; tidak menulis.
     */
    public function aktifUntuk(string $jenis, int $sumberId): ?DokumenResmi
    {
        return DokumenResmi::query()
            ->where('jenis', $jenis)
            ->where('sumber_id', $sumberId)
            ->whereIn('status', array_map(fn (StatusDokumen $status): string => $status->value, StatusDokumen::yangAktif()))
            ->latest('id')
            ->first();
    }

    /**
     * Dokumen terbaru untuk jenis dan sumber itu apa pun statusnya
     * (termasuk Ditolak dan Dicabut), atau null bila belum pernah disusun.
     * Pembacaan untuk layar; tidak menulis.
     */
    public function terakhirUntuk(string $jenis, int $sumberId): ?DokumenResmi
    {
        return DokumenResmi::query()
            ->where('jenis', $jenis)
            ->where('sumber_id', $sumberId)
            ->latest('id')
            ->first();
    }

    /**
     * Jawaban untuk halaman verifikasi publik atas $kode (isi QR): Sah
     * untuk persetujuan yang sedang sah; Dicabut untuk persetujuan yang
     * dicabut kepala sekolah atau gugur karena dokumen diganti versi yang
     * lebih baru; Tidak ditemukan untuk kode yang bentuknya salah, tidak
     * ada, atau yang salinannya tidak lolos pemeriksaan sidik. Hanya kolom
     * aman jenis dokumen (kolomPublik) yang dibawa; alasan pencabutan
     * tidak. Membaca saja, tanpa log.
     */
    public function verifikasi(string $kode): HasilVerifikasi
    {
        $tidakDitemukan = new HasilVerifikasi(StatusVerifikasi::TidakDitemukan, 'Kode verifikasi tidak ditemukan. Periksa kembali kode atau pindai ulang QR pada dokumen.', [], null);
        $kode = strtolower(trim($kode));

        if (preg_match('/^[a-z2-7]{'.KodeVerifikasi::PANJANG.'}$/D', $kode) !== 1) {
            return $tidakDitemukan;
        }

        $persetujuan = PersetujuanDokumen::query()->with('dokumen')->where('kode_verifikasi', $kode)->first();
        $dokumen = $persetujuan?->dokumen;

        if ($persetujuan === null || $dokumen === null || ! $this->daftarJenis->ada($dokumen->jenis)) {
            return $tidakDitemukan;
        }

        try {
            $kolom = $this->daftarJenis->ambil($dokumen->jenis)->kolomPublik($this->salinanTerverifikasi($persetujuan));
        } catch (RuntimeException) {
            return new HasilVerifikasi(StatusVerifikasi::TidakDitemukan, 'Dokumen ini tidak dapat diverifikasi. Hubungi sekolah.', [], null);
        }

        return match ($persetujuan->status) {
            StatusPersetujuan::Sah => new HasilVerifikasi(StatusVerifikasi::Sah, null, $kolom, $dokumen),
            StatusPersetujuan::Dicabut => new HasilVerifikasi(StatusVerifikasi::Dicabut, 'Dokumen ini telah dicabut oleh kepala sekolah.', $kolom, $dokumen),
            StatusPersetujuan::Gugur => new HasilVerifikasi(StatusVerifikasi::Dicabut, 'Tidak berlaku — diganti versi yang lebih baru', $kolom, $dokumen),
        };
    }

    /**
     * Persetujuan yang sedang sah milik dokumen itu, atau null bila belum
     * disetujui.
     */
    public function persetujuanSah(DokumenResmi $dokumen): ?PersetujuanDokumen
    {
        return $dokumen->persetujuan()
            ->where('status', StatusPersetujuan::Sah->value)
            ->latest('id')
            ->first();
    }

    /**
     * Salinan tersimpan sebuah persetujuan sebagai larik, setelah sidiknya
     * dihitung ulang. Satu-satunya jalan membaca salinan untuk dicetak.
     *
     * @return array<string, mixed>
     *
     * @throws SalinanTidakSah bila salinan tidak cocok dengan sidiknya
     */
    public function salinanTerverifikasi(PersetujuanDokumen $persetujuan): array
    {
        if (! hash_equals($persetujuan->sidik, $this->kanonik->sidik($persetujuan->salinan))) {
            throw new SalinanTidakSah('Salinan dokumen tidak cocok dengan sidiknya, sehingga tidak dapat dicetak. Hubungi admin.');
        }

        /** @var array<string, mixed> */
        return json_decode($persetujuan->salinan, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @throws ValidationException
     */
    private function susunPratinjau(DokumenResmi $dokumen, int $ptkId): PratinjauDokumen
    {
        $penanganJenis = $this->daftarJenis->ambil($dokumen->jenis);

        $json = $this->kanonik->keJson([
            'versi_salinan' => self::VERSI_SALINAN,
            'jenis' => $penanganJenis->kunci(),
            'isi' => $penanganJenis->isiSaatIni((int) $dokumen->sumber_id, $dokumen->isian ?? []),
            'penanda_tangan' => [
                'nama' => $this->calonKepalaSekolah->namaLengkap($ptkId),
                'nip' => $this->calonKepalaSekolah->nip($ptkId),
                'jabatan' => self::JABATAN_PENANDA_TANGAN,
            ],
        ]);

        /** @var array<string, mixed> $salinan */
        $salinan = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new PratinjauDokumen($salinan, $this->kanonik->sidik($json));
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanBolehMenyusun(JenisDokumen $jenis, User $pelaku, int $sumberId): void
    {
        if (! $jenis->bolehMenyusun($pelaku, $sumberId)) {
            throw new AuthorizationException('Anda tidak berhak menyusun dokumen ini.');
        }
    }

    /**
     * Id PTK pelaku bila ia kepala sekolah yang menjabat dan masih aktif.
     *
     * @throws AuthorizationException
     */
    private function pastikanKepalaSekolah(User $pelaku): int
    {
        return $this->idPtkKepalaSekolah($pelaku)
            ?? throw new AuthorizationException('Hanya kepala sekolah yang sedang menjabat yang dapat menyetujui, menolak, atau mencabut dokumen.');
    }

    /**
     * Id PTK akun ini bila ia kepala sekolah yang menjabat dan masih
     * aktif, selain itu null.
     */
    private function idPtkKepalaSekolah(User $akun): ?int
    {
        $ptkId = $akun->ptk?->getKey();
        $kepalaSekolahId = app(PengaturanSekolah::class)->kepala_sekolah_ptk_id;

        if ($ptkId === null || $kepalaSekolahId === null || (int) $ptkId !== $kepalaSekolahId || ! $this->calonKepalaSekolah->aktif($kepalaSekolahId)) {
            return null;
        }

        return $kepalaSekolahId;
    }

    /**
     * @throws ValidationException
     */
    private function pastikanStatus(DokumenResmi $dokumen, StatusDokumen $diperlukan, string $aksi): void
    {
        if ($dokumen->status !== $diperlukan) {
            $syarat = $diperlukan === StatusDokumen::Menunggu ? 'menunggu persetujuan' : 'disetujui';

            throw ValidationException::withMessages(['status' => "Hanya dokumen yang {$syarat} yang bisa {$aksi}; dokumen ini berstatus {$dokumen->status->label()}."]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function pastikanAlamatVerifikasiSiapDiProduksi(): void
    {
        $masalah = $this->alamatVerifikasi->masalah();

        if (config('app.env') === 'production' && $masalah !== null) {
            throw ValidationException::withMessages(['alamat' => "Dokumen belum bisa disetujui karena alamat aplikasi belum benar untuk server produksi: {$masalah} Minta admin memperbaiki APP_URL lebih dulu."]);
        }
    }

    private function gugurkanPersetujuanSah(DokumenResmi $dokumen): void
    {
        $dokumen->persetujuan()
            ->where('status', StatusPersetujuan::Sah->value)
            ->lockForUpdate()
            ->get()
            ->each(fn (PersetujuanDokumen $persetujuan) => $persetujuan->update([
                'status' => StatusPersetujuan::Gugur,
                'gugur_pada' => $this->waktuSekolah->sekarang(),
            ]));
    }

    private function kunci(DokumenResmi $dokumen): DokumenResmi
    {
        return DokumenResmi::query()->lockForUpdate()->findOrFail($dokumen->getKey());
    }

    private function catat(User $pelaku, DokumenResmi $dokumen, AksiDokumen $aksi): void
    {
        activity(self::LOG_NAME)
            ->performedOn($dokumen)
            ->causedBy($pelaku)
            ->event($aksi->value)
            ->withProperties(['id' => $dokumen->getKey(), 'jenis' => $dokumen->jenis, 'status' => $dokumen->status->value])
            ->log($aksi->label());
    }
}
