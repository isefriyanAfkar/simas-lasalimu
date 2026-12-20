<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Enums\StatusPinjaman;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat tagihan denda perpustakaan. Tidak punya pintu masuk
 * sendiri: dipanggil PengembalianService di dalam transaksi dan kunci yang
 * sama dengan penutupan pinjaman (urutan kunci buku, kelompok, pinjaman,
 * lalu denda), sehingga tagihan dan penutupan selalu berhasil atau gagal
 * bersama. Pelaku sudah diperiksa sebagai Petugas Perpustakaan di sana.
 *
 * Aturan:
 * - P-40 terlambat hanya untuk pinjaman perorangan siswa, dibuat saat kembali
 *   bila tanggal kembali melewati jatuh tempo. Hari dihitung per hari
 *   kalender dari max(jatuh_tempo + 1, denda_mulai_berlaku) sampai tanggal
 *   kembali inklusif; nominal = hari x tarif, paling besar nominal hilang
 *   yang berlaku saat itu. Tanpa denda_mulai_berlaku tidak ada tagihan
 *   terlambat. Pinjam massal dan pinjaman PTK tidak pernah mendapatnya;
 *   pinjaman hilang juga tidak;
 * - P-41 hilang: tagihan nominal hilang untuk semua jenis pinjaman;
 * - P-42 rusak: tagihan nominal rusak saat kembali berkondisi Rusak, untuk
 *   semua jenis pinjaman; rusak dan terlambat sekaligus menghasilkan dua
 *   tagihan;
 * - P-44 satu tagihan per jenis per pinjaman (indeks unik menjadi penjaga
 *   terakhir);
 * - nominal dan jumlah hari disalin ke baris saat dibuat, jadi perubahan
 *   pengaturan sesudahnya tidak mengubah tagihan lama;
 * - nominal 0 (atau hasil hitung 0) tidak ditagih: tidak ada baris;
 * - setiap tagihan dicatat di log aktivitas "perpustakaan" (denda_dibuat)
 *   dalam transaksi yang sama.
 * - P-43 lunasi dan bebaskan (alasan wajib, paling banyak 500 karakter):
 *   BelumDibayar menjadi Lunas atau Dibebaskan, final, hanya oleh Petugas
 *   Perpustakaan, di bawah kunci baris denda, dicatat di log (denda_dilunasi,
 *   denda_dibebaskan). Tanpa pembukuan kas;
 * - P-45 terlambatBerjalan: denda terlambat pinjaman yang belum kembali
 *   hanya untuk tampilan, tidak disimpan, dengan rumus yang sama dengan
 *   tagihan saat kembali;
 * - punyaTagihan: dipakai PengembalianService untuk menolak batal kembali
 *   (P-16) pada pinjaman yang sudah ditagih.
 */
class DendaService
{
    private const int ATTEMPTS = 3;

    private const int BATAS_ALASAN = 500;

    public function __construct(
        private PetugasPerpustakaan $petugas,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * Melunasi tagihan (P-43): BelumDibayar menjadi Lunas, final. Baris
     * denda dikunci dan statusnya dibaca ulang dari baris terkunci. Tanpa
     * pembukuan kas.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function lunasi(User $pelaku, DendaPerpustakaan $denda): DendaPerpustakaan
    {
        $this->pastikanPetugas($pelaku);

        return $this->selesaikan($pelaku, $denda, StatusDenda::Lunas, null, AksiPerpustakaan::DendaDilunasi);
    }

    /**
     * Membebaskan tagihan (P-43): BelumDibayar menjadi Dibebaskan, final.
     * Alasan wajib (tidak kosong sesudah dipangkas, paling banyak 500
     * karakter).
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function bebaskan(User $pelaku, DendaPerpustakaan $denda, string $alasan): DendaPerpustakaan
    {
        $this->pastikanPetugas($pelaku);

        $alasan = Str::trim($alasan);

        if ($alasan === '') {
            throw ValidationException::withMessages(['alasan' => 'Alasan pembebasan wajib diisi.']);
        }

        if (mb_strlen($alasan) > self::BATAS_ALASAN) {
            throw ValidationException::withMessages(['alasan' => 'Alasan pembebasan paling banyak '.self::BATAS_ALASAN.' karakter.']);
        }

        return $this->selesaikan($pelaku, $denda, StatusDenda::Dibebaskan, $alasan, AksiPerpustakaan::DendaDibebaskan);
    }

    /**
     * Denda terlambat yang masih berjalan (P-45) untuk pinjaman yang belum
     * kembali, hanya untuk tampilan: tidak pernah disimpan. Rumusnya sama
     * dengan tagihan saat kembali (hariTerlambat dan nominalTerlambat),
     * dengan hari ini sebagai batas akhir. Selalu nol untuk pinjaman massal,
     * PTK, yang sudah selesai, dan selama denda_mulai_berlaku kosong.
     *
     * @return array{hari: int, nominal: int}
     */
    public function terlambatBerjalan(Pinjaman $pinjaman): array
    {
        if ($pinjaman->status !== StatusPinjaman::Dipinjam || $pinjaman->jenis !== JenisPinjaman::SiswaPerorangan) {
            return ['hari' => 0, 'nominal' => 0];
        }

        $pengaturan = app(PengaturanPerpustakaan::class);
        $hari = $this->hariTerlambat($pinjaman, $pengaturan->denda_mulai_berlaku, $this->waktuSekolah->hariIni());

        return ['hari' => $hari, 'nominal' => $this->nominalTerlambat($hari, $pengaturan)];
    }

    /**
     * Apakah pinjaman ini sudah punya tagihan denda berstatus apa pun.
     * Dipakai PengembalianService (di bawah kunci pinjaman) untuk menolak
     * batal kembali.
     */
    public function punyaTagihan(Pinjaman $pinjaman): bool
    {
        return DendaPerpustakaan::query()->where('pinjaman_id', $pinjaman->getKey())->exists();
    }

    /**
     * Tagihan sesudah pinjaman dinyatakan Kembali: rusak (bila kondisinya
     * Rusak) dan terlambat (hanya perorangan siswa).
     */
    public function tagihSaatKembali(User $pelaku, Pinjaman $pinjaman): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);

        if ($pinjaman->kondisi_kembali === KondisiKembali::Rusak) {
            $this->buat($pelaku, $pinjaman, JenisDenda::Rusak, null, $pengaturan->denda_rusak);
        }

        if ($pinjaman->jenis !== JenisPinjaman::SiswaPerorangan) {
            return;
        }

        $hari = $this->hariTerlambat($pinjaman, $pengaturan->denda_mulai_berlaku, $pinjaman->tanggal_kembali?->toDateString());

        if ($hari <= 0) {
            return;
        }

        $this->buat($pelaku, $pinjaman, JenisDenda::Terlambat, $hari, $this->nominalTerlambat($hari, $pengaturan));
    }

    /**
     * Tagihan hilang sesudah pinjaman dinyatakan Hilang (semua jenis
     * pinjaman, tanpa tagihan terlambat).
     */
    public function tagihSaatHilang(User $pelaku, Pinjaman $pinjaman): void
    {
        $this->buat($pelaku, $pinjaman, JenisDenda::Hilang, null, app(PengaturanPerpustakaan::class)->denda_hilang);
    }

    /**
     * Satu-satunya rumus hari terlambat, dipakai tagihan saat kembali (batas
     * akhir tanggal kembali) dan perkiraan yang masih berjalan (batas akhir
     * hari ini): hari kalender dari yang lebih akhir di antara sehari
     * sesudah jatuh tempo dan denda_mulai_berlaku, sampai batas akhir
     * inklusif. 0 bila belum terlambat atau denda terlambat belum berlaku.
     */
    private function hariTerlambat(Pinjaman $pinjaman, ?string $mulaiBerlaku, ?string $sampai): int
    {
        if ($mulaiBerlaku === null || $sampai === null) {
            return 0;
        }

        $awal = CarbonImmutable::parse($pinjaman->jatuh_tempo->toDateString())->addDay()->startOfDay();
        $berlaku = CarbonImmutable::parse($mulaiBerlaku)->startOfDay();

        if ($berlaku->greaterThan($awal)) {
            $awal = $berlaku;
        }

        $akhir = CarbonImmutable::parse($sampai)->startOfDay();

        if ($akhir->lessThan($awal)) {
            return 0;
        }

        return (int) $awal->diffInDays($akhir) + 1;
    }

    /**
     * Nominal terlambat: hari x tarif, paling besar nominal hilang yang
     * berlaku saat ini.
     */
    private function nominalTerlambat(int $hari, PengaturanPerpustakaan $pengaturan): int
    {
        return min($hari * $pengaturan->denda_terlambat_per_hari, $pengaturan->denda_hilang);
    }

    /**
     * @throws ValidationException
     */
    private function selesaikan(User $pelaku, DendaPerpustakaan $denda, StatusDenda $status, ?string $alasan, AksiPerpustakaan $aksi): DendaPerpustakaan
    {
        DB::transaction(function () use ($pelaku, $denda, $status, $alasan, $aksi): void {
            $terkunci = DendaPerpustakaan::query()->lockForUpdate()->findOrFail($denda->getKey());

            if ($terkunci->status !== StatusDenda::BelumDibayar) {
                throw ValidationException::withMessages(['denda' => "Tagihan ini sudah berstatus {$terkunci->status->label()} dan tidak bisa diubah lagi."]);
            }

            $sekarang = $this->waktuSekolah->sekarang();
            $terkunci->update([
                'status' => $status,
                'alasan_dibebaskan' => $alasan,
                'diselesaikan_pada' => $sekarang,
                'diselesaikan_oleh' => $pelaku->getKey(),
            ]);

            $atribut = [
                'pinjaman_id' => $terkunci->pinjaman_id,
                'jenis' => $terkunci->jenis->value,
                'nominal' => $terkunci->nominal,
                'status' => $status->value,
            ];

            if ($alasan !== null) {
                $atribut['alasan_dibebaskan'] = $alasan;
            }

            activity(PengembalianService::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event($aksi->value)
                ->withChanges(['attributes' => $atribut])
                ->log($aksi->label());
        }, self::ATTEMPTS);

        return $denda->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPetugas(User $pelaku): void
    {
        if (! $this->petugas->akunAdalahPetugas($pelaku)) {
            throw new AuthorizationException('Hanya Petugas Perpustakaan yang boleh menyelesaikan tagihan denda.');
        }
    }

    private function buat(User $pelaku, Pinjaman $pinjaman, JenisDenda $jenis, ?int $jumlahHari, int $nominal): void
    {
        if ($nominal <= 0) {
            return;
        }

        $denda = DendaPerpustakaan::query()->create([
            'pinjaman_id' => $pinjaman->getKey(),
            'jenis' => $jenis,
            'jumlah_hari' => $jumlahHari,
            'nominal' => $nominal,
            'status' => StatusDenda::BelumDibayar,
            'dibuat_oleh' => $pelaku->getKey(),
        ]);

        activity(PengembalianService::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($denda)
            ->event(AksiPerpustakaan::DendaDibuat->value)
            ->withChanges(['attributes' => [
                'pinjaman_id' => $pinjaman->getKey(),
                'jenis' => $jenis->value,
                'jumlah_hari' => $jumlahHari,
                'nominal' => $nominal,
            ]])
            ->log(AksiPerpustakaan::DendaDibuat->label());
    }
}
