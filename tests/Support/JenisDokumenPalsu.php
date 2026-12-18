<?php

namespace Tests\Support;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\JenisDokumen;
use Illuminate\Validation\ValidationException;

/**
 * Jenis dokumen untuk test mesin persetujuan (DokumenResmiService) tanpa
 * domain lain. $penyusunId menentukan akun yang boleh menyusun;
 * $dataSumber meniru data sumber yang bisa berubah sesudah dokumen
 * diajukan; $tolakIsi membuat isiSaatIni gagal. pdf() mengembalikan teks
 * yang memuat penanda draf, QR, judul, nama sumber, dan penanda tangan,
 * supaya test rute PDF bisa memeriksa apa yang dipakai.
 */
class JenisDokumenPalsu implements JenisDokumen
{
    public const string KUNCI = 'jenis-uji';

    /**
     * @param  array<string, string>  $dataSumber
     * @param  list<int>  $penontonIds  akun lain (mis. kepala sekolah) yang boleh melihat
     */
    public function __construct(
        public ?int $penyusunId = null,
        public array $dataSumber = ['nama' => 'Budi'],
        public ?string $tolakIsi = null,
        public array $penontonIds = [],
    ) {}

    public function kunci(): string
    {
        return self::KUNCI;
    }

    public function label(): string
    {
        return 'Jenis uji';
    }

    public function bolehMenyusun(User $pelaku, int $sumberId): bool
    {
        return $pelaku->getKey() === $this->penyusunId;
    }

    public function bolehMelihat(User $pelaku, int $sumberId): bool
    {
        return $this->bolehMenyusun($pelaku, $sumberId) || in_array($pelaku->getKey(), $this->penontonIds, true);
    }

    public function validasiIsian(int $sumberId, array $isian): array
    {
        $judul = trim((string) ($isian['judul'] ?? ''));

        if ($judul === '') {
            throw ValidationException::withMessages(['judul' => 'Judul wajib diisi.']);
        }

        return ['judul' => $judul];
    }

    public function isiSaatIni(int $sumberId, array $isian): array
    {
        if ($this->tolakIsi !== null) {
            throw ValidationException::withMessages(['isi' => $this->tolakIsi]);
        }

        return ['judul' => (string) ($isian['judul'] ?? ''), 'sumber_id' => $sumberId, 'nama' => $this->dataSumber['nama']];
    }

    public function pdf(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): string
    {
        return '%PDF-palsu|draf='.(int) $draf.'|qr='.($qrPng ?? 'tanpa').'|judul='.($salinanAtauPratinjau['isi']['judul'] ?? '').'|nama='.($salinanAtauPratinjau['isi']['nama'] ?? '').'|penanda='.($salinanAtauPratinjau['penanda_tangan']['nama'] ?? '');
    }

    public function kolomPublik(array $salinan): array
    {
        return ['Judul' => (string) $salinan['isi']['judul']];
    }

    public function namaFile(array $salinan, bool $draf): string
    {
        return $draf ? 'draf-uji.pdf' : 'uji.pdf';
    }
}
