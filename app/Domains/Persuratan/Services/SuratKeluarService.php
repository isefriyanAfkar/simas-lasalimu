<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Persuratan\Enums\AksiPersuratan;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Spatie\Activitylog\Models\Activity;

/**
 * Satu-satunya penulis tabel surat_keluar selain
 * JenisDokumenSuratKeluar::beriNomor (yang hanya mengisi nomor). Dokumen
 * resminya (jenis 'surat-keluar-umum') tetap ditulis DokumenResmiService;
 * layar tidak boleh memanggil DokumenResmiService::susun atau ubahIsian
 * untuk jenis ini, karena salinan register akan menyimpang dari isian.
 *
 * - susun: satu transaksi membuat baris register, dokumen Draf, lalu
 *   menyamakan salinan register (kode_surat_id, hal, alamat_penerima, sifat)
 *   dengan isian yang sudah dirapikan. Isian diperiksa lebih dulu, jadi
 *   isian tak sah tidak meninggalkan baris.
 * - ubahIsian: satu transaksi mengubah isian dokumen lalu menyamakan
 *   salinan register. Kode tidak bisa diganti sesudah surat bernomor.
 * - ajukan: memanggil DokumenResmiService::ajukan TANPA transaksi luar,
 *   karena siapkanNomor (penghitung) harus di luar transaksi; nomor
 *   diberikan di dalam transaksi ajukan.
 * - salinKeDraf: untuk surat yang dokumennya Ditolak atau Dicabut (final untuk
 *   jenis ini, begitu pula Disetujui yang isinya terkunci; nomornya tetap di
 *   barisnya dan tidak dipakai ulang). Membuat baris dan dokumen Draf baru
 *   dengan isian yang sama, tanpa nomor. Bila kode surat lama sudah tidak
 *   aktif, salinan ditolak (tidak dibuat tanpa kode) dan penyusun diminta
 *   memilih kode lain lewat surat baru. Koreksi surat Disetujui: dicabut
 *   dulu oleh kepala sekolah, lalu disalin.
 *
 * Hanya Petugas Persuratan aktif yang boleh memanggil semuanya.
 */
class SuratKeluarService
{
    /**
     * Percobaan ulang transaksi tulis saat deadlock. Pola kunci celah pada
     * indeks dokumen_resmi (susun serentak) dan urutan kunci kode_surat
     * (ubahIsian yang mengganti kode) bisa memilih korban deadlock.
     */
    private const int ATTEMPTS = 3;

    public function __construct(
        private DokumenResmiService $dokumenResmi,
        private PetugasPersuratan $petugas,
    ) {}

    /**
     * @param  array<string, mixed>  $isian
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function susun(User $pelaku, array $isian): SuratKeluar
    {
        $this->pastikanPetugas($pelaku);
        $rapi = app(JenisDokumenSuratKeluar::class)->validasiIsian(0, $isian);

        return DB::transaction(function () use ($pelaku, $rapi): SuratKeluar {
            $baris = SuratKeluar::query()->create([
                ...$this->salinanRegister($rapi),
                'dibuat_oleh' => $pelaku->getKey(),
            ]);

            $dokumen = $this->dokumenResmi->susun($pelaku, JenisDokumenSuratKeluar::KUNCI, (int) $baris->getKey(), $rapi);

            $baris->update(['dokumen_resmi_id' => $dokumen->getKey(), ...$this->salinanRegister($dokumen->isian ?? [])]);

            return $baris;
        }, self::ATTEMPTS);
    }

    /**
     * @param  array<string, mixed>  $isian
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function ubahIsian(User $pelaku, SuratKeluar $suratKeluar, array $isian): SuratKeluar
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $suratKeluar, $isian): SuratKeluar {
            $dokumen = $this->kunciDokumenYangMasihBolehDiubah($suratKeluar);
            $dokumen = $this->dokumenResmi->ubahIsian($pelaku, $dokumen, $isian);

            $baris = SuratKeluar::query()->lockForUpdate()->findOrFail($suratKeluar->getKey());
            $baris->update($this->salinanRegister($dokumen->isian ?? []));

            return $baris;
        }, self::ATTEMPTS);
    }

    /**
     * Mengajukan dokumen surat ini; nomor diberikan di dalam transaksi
     * ajukan. Jangan dipanggil dari dalam DB::transaction lain.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function ajukan(User $pelaku, SuratKeluar $suratKeluar): SuratKeluar
    {
        $this->pastikanPetugas($pelaku);
        $this->dokumenResmi->ajukan($pelaku, $this->dokumenDari($suratKeluar));

        return $suratKeluar->refresh();
    }

    /**
     * Salinan surat yang ditolak atau dicabut sebagai draf baru tanpa nomor.
     * Baris lama dikunci (lockForUpdate lewat primary key) lebih dulu, lalu
     * semua pemeriksaan dibaca di bawah kunci itu. Selama salinan sebelumnya
     * masih Draf, salinan kedua ditolak (klik ganda atau dua petugas); sesudah
     * salinan itu diajukan, salinan baru boleh dibuat. Hubungan salinan dan
     * asalnya dibaca dari log aktivitas surat_keluar_disalin (properti dari).
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function salinKeDraf(User $pelaku, SuratKeluar $suratKeluar): SuratKeluar
    {
        $this->pastikanPetugas($pelaku);

        return DB::transaction(function () use ($pelaku, $suratKeluar): SuratKeluar {
            SuratKeluar::query()->lockForUpdate()->findOrFail($suratKeluar->getKey());
            $dokumenLama = $this->dokumenDari($suratKeluar);

            if ($dokumenLama->status !== StatusDokumen::Ditolak && $dokumenLama->status !== StatusDokumen::Dicabut) {
                throw ValidationException::withMessages(['status' => 'Hanya surat yang ditolak atau dicabut yang bisa disalin ke draf baru.']);
            }

            if ($this->adaSalinanYangMasihDraf($suratKeluar)) {
                throw ValidationException::withMessages(['status' => 'Surat ini sudah punya salinan yang masih berstatus draf.']);
            }

            /** @var array<string, mixed> $isian */
            $isian = $dokumenLama->isian ?? [];
            $kode = KodeSurat::query()->find($isian['kode_surat_id'] ?? 0);

            if ($kode === null || ! $kode->aktif) {
                $nama = $kode === null ? 'surat ini' : "Kode surat {$kode->kode}";

                throw ValidationException::withMessages(['kode_surat_id' => "{$nama} sudah tidak aktif. Salinan tidak dibuat; susun surat baru dan pilih kode surat yang aktif."]);
            }

            $baru = $this->susun($pelaku, $isian);

            activity(KodeSuratService::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($baru)
                ->event(AksiPersuratan::SuratKeluarDisalin->value)
                ->withProperties(['id' => $baru->getKey(), 'dari' => $suratKeluar->getKey()])
                ->log(AksiPersuratan::SuratKeluarDisalin->label());

            return $baru;
        }, self::ATTEMPTS);
    }

    /**
     * Apakah salinan dari baris ini (menurut log surat_keluar_disalin) masih
     * berstatus Draf.
     */
    private function adaSalinanYangMasihDraf(SuratKeluar $suratKeluar): bool
    {
        $idSalinan = Activity::query()
            ->where('event', AksiPersuratan::SuratKeluarDisalin->value)
            ->where('properties->dari', $suratKeluar->getKey())
            ->get()
            ->map(fn (Activity $log): mixed => $log->properties['id'] ?? null)
            ->filter()
            ->all();

        if ($idSalinan === []) {
            return false;
        }

        return SuratKeluar::query()
            ->whereIn('id', $idSalinan)
            ->whereHas('dokumen', fn ($dokumen) => $dokumen->where('status', StatusDokumen::Draf->value))
            ->exists();
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Persuratan yang boleh mengelola surat keluar.');
        }
    }

    /**
     * Mengunci baris dokumen (lockForUpdate lewat primary key) sebagai
     * langkah pertama transaksi ubahIsian, lalu memeriksa ulang statusnya
     * dari baris yang terkunci: Disetujui, Ditolak, dan Dicabut final.
     * Tanpa ini, penjaga bolehMenyusun yang membaca tanpa kunci bisa lolos
     * saat kepala sekolah menyetujui di antara pemeriksaan dan penguncian
     * di Foundation, sehingga persetujuan gugur dan isi berubah dengan nomor
     * lama. Urutan kunci tetap dokumen, lalu surat_keluar.
     *
     * @throws AuthorizationException
     */
    private function kunciDokumenYangMasihBolehDiubah(SuratKeluar $suratKeluar): DokumenResmi
    {
        $dokumenId = $suratKeluar->dokumen_resmi_id ?? $this->dokumenDari($suratKeluar)->getKey();
        $dokumen = DokumenResmi::query()->lockForUpdate()->findOrFail($dokumenId);

        if (in_array($dokumen->status, [StatusDokumen::Disetujui, StatusDokumen::Ditolak, StatusDokumen::Dicabut], true)) {
            throw new AuthorizationException('Surat yang sudah disetujui, ditolak, atau dicabut tidak bisa diubah. Untuk koreksi, cabut persetujuan lalu salin ke draf baru.');
        }

        return $dokumen;
    }

    private function dokumenDari(SuratKeluar $suratKeluar): DokumenResmi
    {
        $id = SuratKeluar::query()->whereKey($suratKeluar->getKey())->value('dokumen_resmi_id');

        return DokumenResmi::query()->find($id)
            ?? throw new LogicException('Surat keluar ini belum punya dokumen resmi.');
    }

    /**
     * Kolom register yang menyalin isian dokumen.
     *
     * @param  array<string, mixed>  $isian
     * @return array{kode_surat_id: mixed, hal: mixed, alamat_penerima: mixed, sifat: mixed}
     */
    private function salinanRegister(array $isian): array
    {
        return [
            'kode_surat_id' => $isian['kode_surat_id'] ?? null,
            'hal' => $isian['hal'] ?? null,
            'alamat_penerima' => $isian['alamat_penerima'] ?? null,
            'sifat' => $isian['sifat'] ?? null,
        ];
    }
}
