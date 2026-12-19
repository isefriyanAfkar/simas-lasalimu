<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pembaca layar surat keluar (hanya membaca; penulisan lewat
 * SuratKeluarService).
 *
 * - queryKerja: semua surat keluar, hanya untuk Petugas Persuratan (daftar
 *   kerja: draf, menunggu, ditolak, dicabut).
 * - queryRegister: hanya baris yang sudah bernomor, untuk yang boleh
 *   melihat register (PetugasPersuratan::bolehMelihatRegister). Nomor yang
 *   sudah diberikan tidak pernah hilang dari register; Ditolak dan Dicabut
 *   tampil sebagai "tidak terpakai".
 * - statusLabel, keterangan, dan kemampuan per baris (diubah, diajukan,
 *   disalin) mengikuti status dokumen resminya.
 */
class RegisterSuratKeluar
{
    public function __construct(private PetugasPersuratan $petugas) {}

    /**
     * @return Builder<SuratKeluar>
     *
     * @throws AuthorizationException
     */
    public function queryKerja(User $pembaca): Builder
    {
        if (! $this->petugas->akunAdalahPetugas($pembaca)) {
            throw new AuthorizationException('Hanya Petugas Persuratan yang boleh melihat daftar kerja surat keluar.');
        }

        return SuratKeluar::query()->with(['dokumen', 'kodeSurat']);
    }

    /**
     * @return Builder<SuratKeluar>
     *
     * @throws AuthorizationException
     */
    public function queryRegister(User $pembaca): Builder
    {
        if (! $this->petugas->bolehMelihatRegister($pembaca)) {
            throw new AuthorizationException('Anda tidak boleh melihat register surat keluar.');
        }

        return SuratKeluar::query()->whereNotNull('nomor')->with(['dokumen', 'kodeSurat']);
    }

    /**
     * Menyaring menurut status dokumen resmi ($nilai berupa nilai
     * StatusDokumen); nilai kosong atau tak dikenal tidak menyaring.
     *
     * @param  Builder<SuratKeluar>  $query
     * @return Builder<SuratKeluar>
     */
    public function saringStatus(Builder $query, mixed $nilai): Builder
    {
        $status = is_string($nilai) ? StatusDokumen::tryFrom($nilai) : null;

        return $status === null
            ? $query
            : $query->whereHas('dokumen', fn (Builder $dokumen): Builder => $dokumen->where('status', $status->value));
    }

    /**
     * Pilihan filter status: nilai StatusDokumen => label layar.
     *
     * @return array<string, string>
     */
    public function pilihanStatus(): array
    {
        $pilihan = [];

        foreach (StatusDokumen::cases() as $status) {
            $pilihan[$status->value] = $this->labelStatus($status);
        }

        return $pilihan;
    }

    /**
     * Tahun surat yang sudah bernomor, terbaru dulu: tahun => tahun.
     *
     * @return array<int, int>
     */
    public function pilihanTahun(): array
    {
        $tahun = SuratKeluar::query()->whereNotNull('tahun')->distinct()->orderByDesc('tahun')->pluck('tahun')->all();

        return array_combine($tahun, $tahun);
    }

    /**
     * Semua kode surat, termasuk yang sudah tidak aktif, untuk filter
     * register: id => kode.
     *
     * @return array<int, string>
     */
    public function pilihanKode(): array
    {
        return KodeSurat::query()->orderBy('kode')->pluck('kode', 'id')->all();
    }

    public function statusLabel(SuratKeluar $suratKeluar): string
    {
        $status = $suratKeluar->dokumen?->status;

        return $status === null ? 'Belum ada dokumen' : $this->labelStatus($status);
    }

    /**
     * Warna lencana status: draf abu-abu, menunggu kuning, disetujui hijau,
     * ditolak atau dicabut merah muda (tidak terpakai).
     */
    public function warnaStatus(SuratKeluar $suratKeluar): string
    {
        return match ($suratKeluar->dokumen?->status) {
            StatusDokumen::Menunggu => 'warning',
            StatusDokumen::Disetujui => 'success',
            StatusDokumen::Ditolak, StatusDokumen::Dicabut => 'danger',
            default => 'gray',
        };
    }

    /**
     * Catatan kepala sekolah bila surat ditolak.
     */
    public function keterangan(SuratKeluar $suratKeluar): ?string
    {
        $dokumen = $suratKeluar->dokumen;

        return $dokumen?->status === StatusDokumen::Ditolak && $dokumen->catatan_tolak !== null
            ? "Catatan: {$dokumen->catatan_tolak}"
            : null;
    }

    /**
     * Draf yang masih boleh diubah isiannya.
     */
    public function bolehDiubah(SuratKeluar $suratKeluar): bool
    {
        return $suratKeluar->dokumen?->status === StatusDokumen::Draf;
    }

    public function bolehDiajukan(SuratKeluar $suratKeluar): bool
    {
        return $suratKeluar->dokumen?->status === StatusDokumen::Draf;
    }

    /**
     * Ditolak atau Dicabut: bisa disalin ke draf baru (K7).
     */
    public function bolehDisalin(SuratKeluar $suratKeluar): bool
    {
        $status = $suratKeluar->dokumen?->status;

        return $status === StatusDokumen::Ditolak || $status === StatusDokumen::Dicabut;
    }

    /**
     * Isian form surat dari dokumen resminya (bukan dari kolom salinan
     * register, yang hanya sebagian).
     *
     * @return array<string, mixed>
     */
    public function isianForm(SuratKeluar $suratKeluar): array
    {
        /** @var array<string, mixed> $isian */
        $isian = $suratKeluar->dokumen->isian ?? [];

        return [
            'kode_surat_id' => $isian['kode_surat_id'] ?? null,
            'hal' => $isian['hal'] ?? null,
            'alamat_penerima' => $isian['alamat_penerima'] ?? null,
            'isi' => $isian['isi'] ?? null,
            'lampiran' => $isian['lampiran'] ?? null,
            'sifat' => $isian['sifat'] ?? SifatSurat::Biasa->value,
        ];
    }

    private function labelStatus(StatusDokumen $status): string
    {
        return match ($status) {
            StatusDokumen::Ditolak => 'Ditolak (tidak terpakai)',
            StatusDokumen::Dicabut => 'Dicabut (tidak terpakai)',
            default => $status->label(),
        };
    }
}
