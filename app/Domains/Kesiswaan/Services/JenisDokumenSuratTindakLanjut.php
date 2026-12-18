<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\JenisDokumen;
use Carbon\CarbonImmutable;

/**
 * Jenis dokumen resmi "surat tindak lanjut" ('surat-tindak-lanjut'): satu
 * dokumen per baris tindak lanjut, sumber_id = id baris TindakLanjutPoin.
 * Didaftarkan di DaftarJenisDokumen lewat AppServiceProvider. Isi dan
 * gambar suratnya ada di SuratTindakLanjut; kelas ini hanya memegang
 * kontrak jenis.
 *
 * - Hak menyusun: hanya guru BK (PetugasKesiswaan::akunAdalahBk) untuk
 *   baris yang ditemukan lewat PoinSiswa::queryTindakLanjut, yaitu tahun
 *   ajaran aktif. Baris gugur ditolak saat isian diperiksa.
 * - Hak melihat: guru BK dan kepala sekolah saja. Super admin dan operator
 *   tidak melihat surat karena perannya.
 * - Kolom publik (halaman verifikasi): jenis, nomor surat, tanggal surat
 *   (tanggal persetujuan), dan penanda tangan. Tanpa nama siswa, NIS,
 *   rombel, tahap, atau total poin.
 * - Tindak lanjut yang gugur sesudah surat disetujui tidak mencabut
 *   persetujuan.
 *
 * Kelas ini tidak menyimpan dependensi (semua dibaca lewat app() saat
 * dipakai), karena didaftarkan saat register().
 */
class JenisDokumenSuratTindakLanjut implements JenisDokumen
{
    public const string KUNCI = 'surat-tindak-lanjut';

    public function kunci(): string
    {
        return self::KUNCI;
    }

    public function label(): string
    {
        return 'Surat tindak lanjut tata tertib';
    }

    public function bolehMenyusun(User $pelaku, int $sumberId): bool
    {
        return app(PetugasKesiswaan::class)->akunAdalahBk($pelaku)
            && app(PoinSiswa::class)->queryTindakLanjut($pelaku)->whereKey($sumberId)->exists();
    }

    public function bolehMelihat(User $pelaku, int $sumberId): bool
    {
        $ptk = $pelaku->ptk;

        return $ptk !== null && app(PetugasKesiswaan::class)->bolehMelihatRahasia($ptk);
    }

    public function validasiIsian(int $sumberId, array $isian): array
    {
        return app(SuratTindakLanjut::class)->rapikanIsian($sumberId, $isian);
    }

    public function isiSaatIni(int $sumberId, array $isian): array
    {
        return app(SuratTindakLanjut::class)->isi($sumberId, $isian);
    }

    public function pdf(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): string
    {
        return app(SuratTindakLanjut::class)->pdfDari($salinanAtauPratinjau, $qrPng, $draf);
    }

    public function kolomPublik(array $salinan): array
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinan['isi'];
        /** @var array{nama: string, jabatan: string} $penandaTangan */
        $penandaTangan = $salinan['penanda_tangan'];
        $disetujuiPada = (string) ($salinan['disetujui_pada'] ?? '');

        return [
            'Jenis dokumen' => $this->label(),
            'Nomor surat' => (string) $isi['nomor_surat'],
            'Tanggal surat' => $disetujuiPada === '' ? '' : CarbonImmutable::parse($disetujuiPada)->locale('id')->translatedFormat('j F Y'),
            'Penanda tangan' => "{$penandaTangan['nama']} ({$penandaTangan['jabatan']})",
        ];
    }

    public function namaFile(array $salinan, bool $draf): string
    {
        return app(SuratTindakLanjut::class)->namaFile($salinan, $draf);
    }
}
