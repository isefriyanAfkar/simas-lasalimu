<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Models\SuratMasuk;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pembaca layar surat masuk (hanya membaca; penulisan lewat
 * SuratMasukService). Register dilihat petugas, kepala sekolah yang
 * menjabat, operator, dan super admin (PetugasPersuratan::bolehMelihatRegister);
 * yang menulis hanya petugas (dijaga SuratMasukService).
 *
 * Surat batal tetap tampil di register: nomor agendanya tidak pernah
 * dipakai ulang.
 */
class RegisterSuratMasuk
{
    public const string STATUS_AKTIF = 'aktif';

    public const string STATUS_BATAL = 'batal';

    public function __construct(private PetugasPersuratan $petugas) {}

    /**
     * @return Builder<SuratMasuk>
     *
     * @throws AuthorizationException
     */
    public function queryRegister(User $pembaca): Builder
    {
        if (! $this->petugas->bolehMelihatRegister($pembaca)) {
            throw new AuthorizationException('Anda tidak boleh melihat register surat masuk.');
        }

        return SuratMasuk::query();
    }

    /**
     * Apakah akun ini boleh menulis (mencatat, mengoreksi, membatalkan,
     * mengganti pindaian): hanya Petugas Persuratan.
     */
    public function bolehMenulis(User $pembaca): bool
    {
        return $this->petugas->akunAdalahPetugas($pembaca);
    }

    /**
     * Menyaring menurut status ('aktif' atau 'batal'); nilai kosong atau
     * tak dikenal tidak menyaring.
     *
     * @param  Builder<SuratMasuk>  $query
     * @return Builder<SuratMasuk>
     */
    public function saringStatus(Builder $query, mixed $nilai): Builder
    {
        return match ($nilai) {
            self::STATUS_AKTIF => $query->whereNull('dibatalkan_pada'),
            self::STATUS_BATAL => $query->whereNotNull('dibatalkan_pada'),
            default => $query,
        };
    }

    /**
     * Hanya surat yang belum punya pindaian.
     *
     * @param  Builder<SuratMasuk>  $query
     * @return Builder<SuratMasuk>
     */
    public function saringTanpaPindaian(Builder $query): Builder
    {
        return $query->whereNull('pindaian');
    }

    /**
     * @return array<string, string>
     */
    public function pilihanStatus(): array
    {
        return [self::STATUS_AKTIF => 'Aktif', self::STATUS_BATAL => 'Batal'];
    }

    /**
     * @return array<string, string>
     */
    public function pilihanSifat(): array
    {
        return SifatSurat::pilihanSuratMasuk();
    }

    /**
     * Tahun surat yang sudah tercatat, terbaru dulu: tahun => tahun.
     *
     * @return array<int, int>
     */
    public function pilihanTahun(): array
    {
        $tahun = SuratMasuk::query()->distinct()->orderByDesc('tahun')->pluck('tahun')->all();

        return array_combine($tahun, $tahun);
    }

    /**
     * Nomor agenda untuk tampilan: urut 3 digit per tahun, mis. "007/2026".
     */
    public function nomorAgenda(SuratMasuk $suratMasuk): string
    {
        return sprintf('%03d/%d', $suratMasuk->urut, $suratMasuk->tahun);
    }

    public function statusLabel(SuratMasuk $suratMasuk): string
    {
        return $suratMasuk->sudahBatal() ? 'Batal' : 'Aktif';
    }

    public function warnaStatus(SuratMasuk $suratMasuk): string
    {
        return $suratMasuk->sudahBatal() ? 'danger' : 'success';
    }

    /**
     * Alasan pembatalan bila surat batal.
     */
    public function keterangan(SuratMasuk $suratMasuk): ?string
    {
        return $suratMasuk->sudahBatal() ? "Alasan batal: {$suratMasuk->alasan_batal}" : null;
    }

    /**
     * Surat batal tidak bisa lagi dikoreksi, dibatalkan, atau diganti
     * pindaiannya.
     */
    public function bolehDiubah(SuratMasuk $suratMasuk): bool
    {
        return ! $suratMasuk->sudahBatal();
    }

    public function adaPindaian(SuratMasuk $suratMasuk): bool
    {
        return $suratMasuk->pindaian !== null;
    }

    /**
     * Isian formulir koreksi dari baris tersimpan.
     *
     * @return array<string, mixed>
     */
    public function isianForm(SuratMasuk $suratMasuk): array
    {
        return [
            'tanggal_terima' => $suratMasuk->tanggal_terima->toDateString(),
            'nomor_surat' => $suratMasuk->nomor_surat,
            'tanggal_surat' => $suratMasuk->tanggal_surat->toDateString(),
            'instansi_pengirim' => $suratMasuk->instansi_pengirim,
            'hal' => $suratMasuk->hal,
            'sifat' => $suratMasuk->sifat->value,
            'pengantar_nama' => $suratMasuk->pengantar_nama,
            'pengantar_hp' => $suratMasuk->pengantar_hp,
            'nomor_paket' => $suratMasuk->nomor_paket,
            'penerima_nama' => $suratMasuk->penerima_nama,
        ];
    }
}
