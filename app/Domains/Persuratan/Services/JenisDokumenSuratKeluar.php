<?php

namespace App\Domains\Persuratan\Services;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\JenisDokumen;
use App\Domains\Foundation\Services\JenisDokumenBernomor;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Persuratan\Enums\AksiPersuratan;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Models\SuratKeluar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Jenis dokumen resmi "surat keluar umum" ('surat-keluar-umum'): satu
 * dokumen per baris surat_keluar, sumber_id = id baris SuratKeluar.
 * Didaftarkan di DaftarJenisDokumen lewat AppServiceProvider. Penulisan
 * baris surat_keluar hanya di SuratKeluarService dan di beriNomor kelas ini.
 *
 * - Isian (pohon skalar): kode_surat_id (kode aktif; tidak bisa diganti
 *   sesudah surat bernomor), hal (paling banyak 255), alamat_penerima
 *   (beberapa baris, paling banyak 500), isi (teks biasa berparagraf, paling
 *   banyak 10000, BUKAN HTML: tidak diproses di sini dan wajib di-escape saat
 *   dirender), lampiran (opsional, paling banyak 255), dan sifat (biasa,
 *   penting, atau segera).
 * - Hak menyusun: hanya Petugas Persuratan aktif, untuk baris yang ada dan
 *   tidak final. Penjaga K5/K6: baris final bila dokumennya Disetujui,
 *   Ditolak, atau Dicabut. Alur umum Foundation mengizinkan susun dokumen
 *   baru untuk sumber yang dokumen terakhirnya Ditolak atau Dicabut, dan
 *   mengubah isian dokumen Disetujui (persetujuan gugur, kembali Menunggu);
 *   penjaga ini menutup kedua jalan itu khusus jenis ini tanpa mengubah
 *   Foundation, karena nomor lama tidak boleh dipakai untuk isi baru.
 *   Koreksi sesudah disetujui: kepala sekolah mencabut, lalu petugas memakai
 *   SuratKeluarService::salinKeDraf (draf baru, nomor baru).
 * - Hak melihat: Petugas Persuratan dan kepala sekolah yang menjabat. Operator
 *   dan super admin tidak, kecuali ia sendiri petugas.
 * - Nomor ({kode}/{urut 3 digit}/{bulan Romawi}/{tahun}) diberikan saat ajukan
 *   lewat JenisDokumenBernomor. Urutan kunci: dokumen_resmi (oleh ajukan),
 *   kode_surat (bersama), surat_keluar (primary key), penghitung_nomor_surat
 *   (primary key). isiSaatIni hanya membaca nomor tersimpan.
 * - PDF surat keluar belum ada (C6); pdf() melempar LogicException dan tidak
 *   ada layar yang mencapainya sebelum layar surat keluar (C7).
 * - Kolom publik: jenis, nomor, tanggal surat, dan penanda tangan; tanpa hal,
 *   alamat penerima, isi, atau lampiran.
 *
 * Kelas ini tidak menyimpan dependensi (semua dibaca lewat app() saat
 * dipakai), karena didaftarkan saat register().
 */
class JenisDokumenSuratKeluar implements JenisDokumen, JenisDokumenBernomor
{
    public const string KUNCI = 'surat-keluar-umum';

    public const string JENIS_PENGHITUNG = 'keluar';

    public const int BATAS_HAL = 255;

    public const int BATAS_ALAMAT = 500;

    public const int BATAS_ISI = 10000;

    public const int BATAS_LAMPIRAN = 255;

    /**
     * @var array<int, string>
     */
    private const array BULAN_ROMAWI = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'];

    public function kunci(): string
    {
        return self::KUNCI;
    }

    public function label(): string
    {
        return 'Surat keluar';
    }

    public function bolehMenyusun(User $pelaku, int $sumberId): bool
    {
        if (! app(PetugasPersuratan::class)->akunAdalahPetugas($pelaku)) {
            return false;
        }

        $baris = SuratKeluar::query()->with('dokumen')->find($sumberId);

        return $baris !== null && ! $this->final($baris);
    }

    public function bolehMelihat(User $pelaku, int $sumberId): bool
    {
        return app(PetugasPersuratan::class)->akunAdalahPetugas($pelaku)
            || app(DokumenResmiService::class)->akunKepalaSekolah($pelaku);
    }

    public function validasiIsian(int $sumberId, array $isian): array
    {
        $baris = $sumberId > 0 ? SuratKeluar::query()->find($sumberId) : null;
        $kodeId = $isian['kode_surat_id'] ?? null;

        $rapi = [
            'kode_surat_id' => is_int($kodeId) || (is_string($kodeId) && ctype_digit(trim($kodeId))) ? (int) $kodeId : $kodeId,
            'hal' => $this->rapikanBaris($isian['hal'] ?? null),
            'alamat_penerima' => $this->rapikanAlamat($isian['alamat_penerima'] ?? null),
            'isi' => $this->rapikanIsi($isian['isi'] ?? null),
            'lampiran' => $this->rapikanBaris($isian['lampiran'] ?? null),
            'sifat' => is_string($isian['sifat'] ?? null) ? trim($isian['sifat']) : ($isian['sifat'] ?? null),
        ];
        $rapi['lampiran'] = $rapi['lampiran'] === '' ? null : $rapi['lampiran'];

        /** @var array{kode_surat_id: int, hal: string, alamat_penerima: string, isi: string, lampiran: ?string, sifat: string} $valid */
        $valid = Validator::make($rapi, [
            'kode_surat_id' => ['bail', 'required', 'integer', 'min:1', 'exists:kode_surat,id'],
            'hal' => ['bail', 'required', 'string', 'max:'.self::BATAS_HAL],
            'alamat_penerima' => ['bail', 'required', 'string', 'max:'.self::BATAS_ALAMAT],
            'isi' => ['bail', 'required', 'string', 'max:'.self::BATAS_ISI],
            'lampiran' => ['nullable', 'string', 'max:'.self::BATAS_LAMPIRAN],
            'sifat' => ['bail', 'required', 'string', 'in:'.implode(',', array_keys(SifatSurat::pilihanSuratKeluar()))],
        ], [
            'kode_surat_id.required' => 'Kode surat wajib dipilih.',
            'kode_surat_id.integer' => 'Kode surat tidak dikenal.',
            'kode_surat_id.min' => 'Kode surat tidak dikenal.',
            'kode_surat_id.exists' => 'Kode surat tidak dikenal.',
            'hal.required' => 'Hal surat wajib diisi.',
            'hal.max' => 'Hal surat terlalu panjang (paling banyak '.self::BATAS_HAL.' karakter).',
            'alamat_penerima.required' => 'Alamat penerima wajib diisi.',
            'alamat_penerima.max' => 'Alamat penerima terlalu panjang (paling banyak '.self::BATAS_ALAMAT.' karakter).',
            'isi.required' => 'Isi surat wajib diisi.',
            'isi.max' => 'Isi surat terlalu panjang (paling banyak '.self::BATAS_ISI.' karakter).',
            'lampiran.max' => 'Lampiran terlalu panjang (paling banyak '.self::BATAS_LAMPIRAN.' karakter).',
            'sifat.required' => 'Sifat surat wajib dipilih.',
            'sifat.in' => 'Sifat surat harus biasa, penting, atau segera.',
        ])->validate();

        $valid['kode_surat_id'] = (int) $valid['kode_surat_id'];
        $this->periksaKode($baris, $valid['kode_surat_id']);

        return [
            'kode_surat_id' => $valid['kode_surat_id'],
            'hal' => $valid['hal'],
            'alamat_penerima' => $valid['alamat_penerima'],
            'isi' => $valid['isi'],
            'lampiran' => $valid['lampiran'] ?? null,
            'sifat' => $valid['sifat'],
        ];
    }

    public function isiSaatIni(int $sumberId, array $isian): array
    {
        $rapi = $this->validasiIsian($sumberId, $isian);
        $baris = SuratKeluar::query()->find($sumberId)
            ?? throw ValidationException::withMessages(['surat' => 'Surat keluar tidak ditemukan.']);
        $kode = KodeSurat::query()->findOrFail($rapi['kode_surat_id']);
        $pengaturan = app(PengaturanSekolah::class);
        $tempat = trim((string) $pengaturan->tempat_tanda_tangan);

        if ($tempat === '') {
            throw ValidationException::withMessages(['pengaturan' => 'Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah.']);
        }

        $npsn = trim((string) $pengaturan->npsn);

        return [
            'nomor' => $baris->nomor,
            'tanggal_nomor' => $baris->tanggal_nomor?->toDateString(),
            'kode' => $kode->kode,
            'hal' => $rapi['hal'],
            'alamat_penerima' => $rapi['alamat_penerima'],
            'isi' => $rapi['isi'],
            'lampiran' => $rapi['lampiran'],
            'sifat' => $rapi['sifat'],
            'kop' => [
                'baris' => array_values($pengaturan->kop_instansi),
                'nama_sekolah' => (string) $pengaturan->nama_sekolah,
                'keterangan' => implode(' · ', array_filter([trim((string) $pengaturan->alamat), $npsn === '' ? '' : "NPSN {$npsn}"], fn (string $bagian): bool => $bagian !== '')),
            ],
            'tempat_tanda_tangan' => $tempat,
        ];
    }

    /**
     * @throws LogicException selama PDF surat keluar belum dibuat (C6)
     */
    public function pdf(array $salinanAtauPratinjau, ?string $qrPng, bool $draf): string
    {
        throw new LogicException('PDF surat keluar belum tersedia.');
    }

    public function kolomPublik(array $salinan): array
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinan['isi'];
        /** @var array{nama: string, jabatan: string} $penandaTangan */
        $penandaTangan = $salinan['penanda_tangan'];
        $tanggal = (string) ($isi['tanggal_nomor'] ?? '');

        return [
            'Jenis dokumen' => $this->label(),
            'Nomor surat' => (string) ($isi['nomor'] ?? ''),
            'Tanggal surat' => $tanggal === '' ? '' : CarbonImmutable::parse($tanggal)->locale('id')->translatedFormat('j F Y'),
            'Penanda tangan' => "{$penandaTangan['nama']} ({$penandaTangan['jabatan']})",
        ];
    }

    /**
     * Nama file: "surat-keluar-{nomor, garis miring menjadi tanda hubung}.pdf";
     * pratinjau diberi akhiran -draf, dan surat yang belum bernomor menjadi
     * "surat-keluar-draf.pdf".
     */
    public function namaFile(array $salinan, bool $draf): string
    {
        /** @var array<string, mixed> $isi */
        $isi = $salinan['isi'];
        $nomor = trim((string) ($isi['nomor'] ?? ''));

        if ($nomor === '') {
            return 'surat-keluar-draf.pdf';
        }

        return 'surat-keluar-'.Str::of($nomor)->replaceMatches('/[^A-Za-z0-9.]+/', '-')->trim('-').($draf ? '-draf' : '').'.pdf';
    }

    public function siapkanNomor(CarbonImmutable $tanggal): void
    {
        app(PenghitungNomorSurat::class)->pastikanBaris(self::JENIS_PENGHITUNG, $tanggal->year);
    }

    /**
     * Memberi nomor pada baris yang belum bernomor; baris yang sudah
     * bernomor tidak pernah diberi nomor lagi (idempoten). Kode surat harus
     * masih aktif. Dipanggil di dalam transaksi ajukan; menulis
     * surat_keluar (tahun, urut, nomor, tanggal_nomor) dan log aktivitas
     * tanpa hal, alamat, atau isi.
     *
     * @throws ValidationException bila kode surat sudah tidak aktif
     */
    public function beriNomor(int $sumberId, CarbonImmutable $tanggal): void
    {
        $awal = SuratKeluar::query()->find($sumberId)
            ?? throw ValidationException::withMessages(['surat' => 'Surat keluar tidak ditemukan.']);

        if ($awal->nomor !== null) {
            return;
        }

        $kode = KodeSurat::query()->sharedLock()->find($awal->kode_surat_id);

        if ($kode === null || ! $kode->aktif) {
            throw ValidationException::withMessages(['kode_surat_id' => $this->pesanKodeNonaktif($kode?->kode)]);
        }

        $baris = SuratKeluar::query()->lockForUpdate()->findOrFail($sumberId);

        if ($baris->nomor !== null) {
            return;
        }

        $urut = app(PenghitungNomorSurat::class)->berikutnya(self::JENIS_PENGHITUNG, $tanggal->year);
        $nomor = sprintf('%s/%03d/%s/%d', $kode->kode, $urut, self::BULAN_ROMAWI[$tanggal->month], $tanggal->year);

        $baris->update([
            'tahun' => $tanggal->year,
            'urut' => $urut,
            'nomor' => $nomor,
            'tanggal_nomor' => $tanggal->toDateString(),
        ]);

        activity(KodeSuratService::LOG_NAME)
            ->performedOn($baris)
            ->event(AksiPersuratan::SuratKeluarDinomori->value)
            ->withProperties(['id' => $baris->getKey(), 'nomor' => $nomor])
            ->log(AksiPersuratan::SuratKeluarDinomori->label());
    }

    public function pesanKodeNonaktif(?string $kode): string
    {
        return $kode === null
            ? 'Kode surat tidak dikenal.'
            : "Kode surat {$kode} sudah tidak aktif. Pilih kode surat yang aktif.";
    }

    /**
     * Baris final bila dokumennya Disetujui, Ditolak, atau Dicabut (K5, K6).
     */
    private function final(SuratKeluar $baris): bool
    {
        $status = $baris->dokumen?->status;

        return $status === StatusDokumen::Disetujui
            || $status === StatusDokumen::Ditolak
            || $status === StatusDokumen::Dicabut;
    }

    /**
     * Kode tidak boleh diganti sesudah surat bernomor; kode surat baru atau
     * yang diganti harus aktif (kecuali surat bernomor dengan kode yang sama).
     *
     * @throws ValidationException
     */
    private function periksaKode(?SuratKeluar $baris, int $kodeId): void
    {
        $bernomor = $baris !== null && $baris->nomor !== null;

        if ($bernomor && $baris->kode_surat_id !== $kodeId) {
            throw ValidationException::withMessages(['kode_surat_id' => 'Kode surat tidak bisa diubah karena surat sudah bernomor.']);
        }

        if ($bernomor) {
            return;
        }

        $kode = KodeSurat::query()->find($kodeId);

        if ($kode === null || ! $kode->aktif) {
            throw ValidationException::withMessages(['kode_surat_id' => $this->pesanKodeNonaktif($kode?->kode)]);
        }
    }

    private function bersihkan(mixed $nilai): string
    {
        $teks = is_string($nilai) ? $nilai : '';
        $teks = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $teks);

        return str_replace(["\r\n", "\r"], "\n", $teks);
    }

    private function rapikanBaris(mixed $nilai): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $this->bersihkan($nilai)));
    }

    private function rapikanAlamat(mixed $nilai): string
    {
        $baris = array_map($this->rapikanBaris(...), explode("\n", $this->bersihkan($nilai)));

        return implode("\n", array_filter($baris, fn (string $isi): bool => $isi !== ''));
    }

    private function rapikanIsi(mixed $nilai): string
    {
        $teks = (string) preg_replace('/[ \t\p{Z}]+$/mu', '', $this->bersihkan($nilai));

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $teks));
    }
}
