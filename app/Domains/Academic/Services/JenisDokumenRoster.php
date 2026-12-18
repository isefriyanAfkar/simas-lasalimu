<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\JenisDokumen;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Jenis dokumen resmi "roster semester" ('roster-semester'): satu dokumen
 * per VERSI roster (seluruh sekolah), sumber_id = versi_roster.id. Didaftarkan
 * di DaftarJenisDokumen lewat AppServiceProvider.
 *
 * - Hanya versi yang sudah Terbit yang bisa disusun dan diajukan; versi
 *   Draf ditolak dengan pesan. Versi Terbit tidak pernah berubah.
 * - Hak menyusun: izin yang SAMA dengan Terbitkan roster, yaitu
 *   Update:VersiRoster (VersiRosterPolicy::update; diberikan kepada
 *   operator, dan super admin lewat Gate::before). Hak melihat: izin
 *   View:VersiRoster (operator, super admin) atau PTK yang menjadi kepala
 *   sekolah di Pengaturan Sekolah.
 * - Isian: kertas (KertasCetak) wajib; kertas yang tidak muat menurut
 *   PdfRoster::alasanTidakMuat ditolak dengan alasannya.
 * - Salinan (isiSaatIni): kertas, semester, tahun ajaran, tanggal mulai
 *   berlaku, dan IsiCetakRoster::keArray (pohon skalar tanpa logo, tanpa
 *   tanggal dan tanda tangan penanda tangan). Logo diambil dari Pengaturan
 *   Sekolah saat menggambar; nama penanda tangan dan tanggal tanda tangan
 *   (= tanggal persetujuan) dari bagian penanda_tangan dan disetujui_pada
 *   salinan.
 * - Pratinjau ($draf = true): nama kepala sekolah yang menjabat saat itu,
 *   tanda "DRAF — belum disetujui", dan kotak QR tanpa gambar, walaupun
 *   $qrPng diberikan. Gambar QR hanya untuk dokumen yang sudah disetujui;
 *   ukuran kotak QR (16 x 16 mm) tidak berubah.
 *
 * Kelas ini tidak menyimpan dependensi (semua dibaca lewat app() saat
 * dipakai), karena didaftarkan saat register() dan test mengganti PdfRoster
 * atau DokumenRoster di container.
 */
class JenisDokumenRoster implements JenisDokumen
{
    public const string KUNCI = 'roster-semester';

    public function kunci(): string
    {
        return self::KUNCI;
    }

    public function label(): string
    {
        return 'Roster pelajaran semester';
    }

    public function bolehMenyusun(User $pelaku, int $sumberId): bool
    {
        return $pelaku->can('Update:VersiRoster');
    }

    public function bolehMelihat(User $pelaku, int $sumberId): bool
    {
        if ($pelaku->can('View:VersiRoster')) {
            return true;
        }

        $ptkId = $pelaku->ptk?->getKey();
        $kepalaSekolahId = app(PengaturanSekolah::class)->kepala_sekolah_ptk_id;

        return $ptkId !== null && $kepalaSekolahId !== null && (int) $ptkId === $kepalaSekolahId;
    }

    public function validasiIsian(int $sumberId, array $isian): array
    {
        $kertas = $this->kertasDari($isian);
        $this->pastikanMuat($this->isiDari($this->versiTerbit($sumberId)), $kertas);

        return ['kertas' => $kertas->value];
    }

    public function isiSaatIni(int $sumberId, array $isian): array
    {
        $kertas = $this->kertasDari($isian);
        $versi = $this->versiTerbit($sumberId);
        $isiCetak = $this->isiDari($versi);
        $this->pastikanMuat($isiCetak, $kertas);

        return [
            'kertas' => $kertas->value,
            'semester' => $versi->semester->jenis->label(),
            'tahun_ajaran' => $versi->semester->tahunAjaran->nama,
            'berlaku_mulai' => (string) $versi->berlaku_mulai?->toDateString(),
            'roster' => $isiCetak->keArray(),
        ];
    }

    public function pdf(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): string
    {
        return $this->hasilPdf($salinanAtauPratinjau, $qrPng, $draf)->isi;
    }

    /**
     * Isi cetak dari salinan (atau pratinjau): penanda tangan dari bagian
     * penanda_tangan, tanggal tanda tangan dari disetujui_pada, logo dari
     * Pengaturan Sekolah saat ini, dan QR hanya bila bukan draf.
     *
     * @param  array<string, mixed>  $salinanAtauPratinjau
     */
    public function isiCetak(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): IsiCetakRoster
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinanAtauPratinjau['isi'];
        /** @var array{nama: string, nip: ?string, jabatan: string} $penandaTangan */
        $penandaTangan = $salinanAtauPratinjau['penanda_tangan'];
        $disetujuiPada = $salinanAtauPratinjau['disetujui_pada'] ?? null;

        if (! $draf && ! is_string($disetujuiPada)) {
            throw new InvalidArgumentException('Salinan yang belum disetujui hanya bisa dicetak sebagai pratinjau DRAF.');
        }

        $tanggal = is_string($disetujuiPada)
            ? CarbonImmutable::parse($disetujuiPada)
            : CarbonImmutable::parse(app(WaktuSekolah::class)->hariIni());
        $logo = app(DokumenRoster::class)->logo();

        /** @var array<string, mixed> $roster */
        $roster = $isi['roster'];

        return IsiCetakRoster::dariArray(
            $roster,
            [
                'nama' => $penandaTangan['nama'],
                'nip' => $penandaTangan['nip'],
                'jabatan' => $penandaTangan['jabatan'],
                'tanggal' => $tanggal->locale('id')->translatedFormat('j F Y'),
            ],
            $logo['kiri'],
            $logo['kanan'],
            $draf ? null : $qrPng,
            $draf,
        );
    }

    /**
     * @param  array<string, mixed>  $salinanAtauPratinjau
     */
    public function hasilPdf(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): HasilPdf
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinanAtauPratinjau['isi'];

        return app(PdfRoster::class)->buat(
            $this->isiCetak($salinanAtauPratinjau, $qrPng, $draf),
            KertasCetak::from((string) $isi['kertas']),
        );
    }

    public function kolomPublik(array $salinan): array
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinan['isi'];
        /** @var array{nama: string, jabatan: string} $penandaTangan */
        $penandaTangan = $salinan['penanda_tangan'];

        return [
            'Jenis dokumen' => $this->label(),
            'Semester' => (string) $isi['semester'],
            'Tahun ajaran' => (string) $isi['tahun_ajaran'],
            'Berlaku mulai' => $this->tanggalIndonesia((string) $isi['berlaku_mulai']),
            'Tanggal disetujui' => $this->tanggalIndonesia((string) ($salinan['disetujui_pada'] ?? '')),
            'Penanda tangan' => "{$penandaTangan['nama']} ({$penandaTangan['jabatan']})",
        ];
    }

    public function namaFile(array $salinan, bool $draf): string
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinan['isi'];
        $semester = Str::slug($isi['semester'].' '.str_replace('/', ' ', (string) $isi['tahun_ajaran']));

        return "roster-{$semester}-mulai-{$isi['berlaku_mulai']}".($draf ? '-draf' : '').'.pdf';
    }

    private function tanggalIndonesia(string $tanggal): string
    {
        return $tanggal === '' ? '' : CarbonImmutable::parse($tanggal)->locale('id')->translatedFormat('j F Y');
    }

    /**
     * @param  array<string, mixed>  $isian
     *
     * @throws ValidationException
     */
    private function kertasDari(array $isian): KertasCetak
    {
        $nilai = trim((string) ($isian['kertas'] ?? ''));

        if ($nilai === '') {
            throw ValidationException::withMessages(['kertas' => 'Kertas wajib dipilih.']);
        }

        return KertasCetak::tryFrom($nilai)
            ?? throw ValidationException::withMessages(['kertas' => 'Kertas tidak dikenal.']);
    }

    /**
     * @throws ValidationException
     */
    private function versiTerbit(int $sumberId): VersiRoster
    {
        $versi = app(RosterService::class)->cariVersi($sumberId)
            ?? throw ValidationException::withMessages(['sumber' => 'Roster tidak ditemukan.']);

        if ($versi->draf()) {
            throw ValidationException::withMessages(['sumber' => 'Hanya roster yang sudah terbit yang bisa diajukan persetujuan. Terbitkan draf ini lebih dulu.']);
        }

        return $versi;
    }

    /**
     * @throws ValidationException
     */
    private function isiDari(VersiRoster $versi): IsiCetakRoster
    {
        try {
            return app(DokumenRoster::class)->untuk($versi);
        } catch (PelanggaranAturanAkademik $pelanggaran) {
            throw ValidationException::withMessages(['sumber' => $pelanggaran->getMessage()]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function pastikanMuat(IsiCetakRoster $isi, KertasCetak $kertas): void
    {
        $alasan = app(PdfRoster::class)->alasanTidakMuat($isi);

        if (isset($alasan[$kertas->value])) {
            throw ValidationException::withMessages(['kertas' => $alasan[$kertas->value]]);
        }
    }
}
